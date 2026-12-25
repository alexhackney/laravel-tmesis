<?php

declare(strict_types=1);

namespace AlexHackney\Tmesis\Data\Relays;

use AlexHackney\Tmesis\Exceptions\InvalidConfigurationException;
use AlexHackney\Tmesis\Keys\KeyEpoch;
use AlexHackney\Tmesis\Keys\SessionEpoch;
use AlexHackney\Tmesis\Support\RelayUrl;
use SensitiveParameter;
use SensitiveParameterValue;

/**
 * One managed-relay intent: the PUT body of `/api/v1/managed-relays/{mid}`. The openapi
 * component ManagedApply (tmesis `v0.13.0`, `docs/API.md` 9.9g). The `{mid}` is in the
 * path and is never part of the body.
 *
 * **The destination is a CREDENTIAL:** an RTMPS stream key rides in its path.
 *
 *  - There is no accessor for it. `redactedDestination()` (scheme, host and port) and
 *    `toRedactedArray()` are what may go in a log line, an exception or a recorded call.
 *  - It is held wrapped in `SensitiveParameterValue`, so an `(array)` cast,
 *    `var_export()`, `json_encode()` and Symfony VarDumper's `dump()`/`dd()` see
 *    nothing of it. `var_dump()` and `print_r()` show `__debugInfo`, which redacts.
 *  - `serialize()` THROWS, so the object cannot be queued, cached or put in a session.
 *  - There is no `__toString`, so an interpolation is an error.
 *  - `toArray()` unwraps and is the request body. Nothing but the outbound request may
 *    call it.
 *
 * The node's readback never carries the destination, `kid` or `key_epoch`, and a resume
 * needs all three again, so the caller keeps the intent it applied.
 */
final readonly class ManagedApply
{
    private function __construct(
        private string $stream,
        private string $sessionId,
        private SessionEpoch $epoch,
        private string $kid,
        private KeyEpoch $keyEpoch,
        private int $revision,
        private int $predecessor,
        private SensitiveParameterValue $destination,
    ) {}

    /**
     * @param  string  $stream  the capture's stream
     * @param  string  $sessionId  the capture's session
     * @param  SessionEpoch  $epoch  the capture's session epoch, greater than 0
     * @param  string  $kid  the key id of the first signed attachment the capture was bound under
     * @param  KeyEpoch  $keyEpoch  the key epoch of that attachment; 0 is a value
     * @param  int  $revision  the revision this intent asks for, greater than 0
     * @param  int  $predecessor  0 on a fresh create, the current revision on an update
     * @param  string  $destination  an rtmps:// URL with at least two path segments and no
     *                               user information, query string or fragment
     *
     * @throws InvalidConfigurationException with fixed text that echoes no input
     */
    public static function make(
        string $stream,
        string $sessionId,
        SessionEpoch $epoch,
        string $kid,
        KeyEpoch $keyEpoch,
        int $revision,
        int $predecessor,
        #[SensitiveParameter] string $destination,
    ): self {
        foreach (['stream' => $stream, 'session_id' => $sessionId, 'kid' => $kid] as $member => $value) {
            if (blank($value)) {
                throw InvalidConfigurationException::invalid("managed_relay.{$member}", 'it must not be blank');
            }
        }

        foreach (['epoch' => $epoch->value, 'revision' => $revision] as $member => $value) {
            if ($value <= 0) {
                throw InvalidConfigurationException::invalid("managed_relay.{$member}", 'it must be greater than 0');
            }
        }

        if ($predecessor < 0) {
            throw InvalidConfigurationException::invalid('managed_relay.predecessor', 'it must not be negative');
        }

        if (! self::isManagedUrl($destination)) {
            throw InvalidConfigurationException::invalid('managed_relay.destination', 'it must be an rtmps:// URL with a valid host, a port from 1 to 65535 when written, at least two non-empty path segments, and no user information, query string, fragment or control character');
        }

        return new self($stream, $sessionId, $epoch, $kid, $keyEpoch, $revision, $predecessor, new SensitiveParameterValue($destination));
    }

    /**
     * Scheme, host and port. The only form of the destination that may be logged.
     */
    public function redactedDestination(): string
    {
        return RelayUrl::redact($this->reveal());
    }

    /**
     * The request body, with the destination in full.
     *
     * @return array{stream: string, session_id: string, epoch: int, kid: string, key_epoch: int, revision: int, predecessor: int, destination: string}
     */
    public function toArray(): array
    {
        return [
            'stream' => $this->stream,
            'session_id' => $this->sessionId,
            'epoch' => $this->epoch->value,
            'kid' => $this->kid,
            'key_epoch' => $this->keyEpoch->value,
            'revision' => $this->revision,
            'predecessor' => $this->predecessor,
            'destination' => $this->reveal(),
        ];
    }

    /**
     * The request body with the destination cut to scheme, host and port.
     *
     * @return array{stream: string, session_id: string, epoch: int, kid: string, key_epoch: int, revision: int, predecessor: int, destination: string}
     */
    public function toRedactedArray(): array
    {
        return [...$this->toArray(), 'destination' => $this->redactedDestination()];
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return $this->toRedactedArray();
    }

    private function reveal(): string
    {
        $destination = $this->destination->getValue();

        return is_string($destination) ? $destination : '';
    }

    /**
     * The node's managed URL grammar (tmesis `internal/relay/dial.go#validateManagedURL`),
     * read by hand because `parse_url()` takes much that the node refuses. Control bytes,
     * `?` and `#` are refused up front; a space inside the path is taken, as the node
     * takes it, and the host pattern still refuses a space in the host.
     */
    private static function isManagedUrl(#[SensitiveParameter] string $url): bool
    {
        // A control byte anywhere, and a '?' or '#' that starts a query or a fragment.
        // A space inside the path is taken, as the node takes it; the host pattern
        // refuses a space in the host. The body is JSON, so UTF-8.
        if (preg_match('/[\x00-\x1F\x7F?#]/', $url) === 1 || preg_match('//u', $url) !== 1) {
            return false;
        }

        // An '@' before the path is user information.
        if (preg_match('~^rtmps://([^/@]*+)(/.*+)\z~i', $url, $parts) !== 1) {
            return false;
        }

        return self::isManagedAuthority($parts[1]) && self::isManagedPath($parts[2]);
    }

    private static function isManagedAuthority(#[SensitiveParameter] string $authority): bool
    {
        if (str_starts_with($authority, '[')) {
            // Brackets hold a bare IPv6 address, with no zone.
            if (preg_match('/^\[([0-9A-Fa-f:.]++)\](?::([0-9]*+))?\z/', $authority, $parts) !== 1
                || filter_var($parts[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return false;
            }
        } elseif (preg_match('/^((?:[A-Za-z0-9!$&\'()*+,;=<>"._~\-]|[\x80-\xFF]|%[89A-Fa-f][0-9A-Fa-f])++)(?::([0-9]*+))?\z/', $authority, $parts) !== 1) {
            // One colon at most, and a percent escape only for a non-ASCII byte.
            return false;
        }

        if (! isset($parts[2])) {
            return true;
        }

        // A written port, which may not be empty.
        $port = ltrim($parts[2], '0');

        return $port !== '' && strlen($port) <= 5 && (int) $port <= 65535;
    }

    private static function isManagedPath(#[SensitiveParameter] string $path): bool
    {
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $path) === 1) {
            return false;
        }

        // The node splits the path as written, so %2F is not a separator, unless the path
        // holds a byte it would escape itself. Then it splits the decoded path.
        if (preg_match('/^[A-Za-z0-9\-_.~!$&\'()*+,;=:@\[\]%\/]*+\z/', $path) !== 1) {
            $path = rawurldecode($path);
        }

        $segments = explode('/', substr($path, 1));

        return count($segments) >= 2 && ! in_array('', $segments, true);
    }
}
