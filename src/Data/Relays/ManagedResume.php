<?php

declare(strict_types=1);

namespace AlexHackney\Tmesis\Data\Relays;

use AlexHackney\Tmesis\Exceptions\InvalidConfigurationException;
use AlexHackney\Tmesis\Keys\KeyEpoch;
use AlexHackney\Tmesis\Keys\SessionEpoch;
use SensitiveParameter;

/**
 * The POST body of `/api/v1/managed-relays/{mid}/resume`: the original apply intent in
 * full, plus the hold generation the caller read. The openapi component ManagedResume
 * (tmesis `v0.13.0`, `docs/API.md` 9.9g).
 *
 * **The destination is a CREDENTIAL**, held and redacted exactly as ManagedApply does
 * it: no accessor, no `__toString`, `serialize()` throws, and `toArray()` is for the
 * outbound request alone.
 */
final readonly class ManagedResume
{
    private function __construct(
        private ManagedApply $intent,
        private int $holdGeneration,
    ) {}

    /**
     * The arguments of ManagedApply::make(), with the values of the intent that was
     * applied, and the hold generation from the readback.
     *
     * @param  int  $holdGeneration  0 is a value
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
        int $holdGeneration,
    ): self {
        $intent = ManagedApply::make($stream, $sessionId, $epoch, $kid, $keyEpoch, $revision, $predecessor, $destination);

        if ($holdGeneration < 0) {
            throw InvalidConfigurationException::invalid('managed_relay.hold_generation', 'it must not be negative');
        }

        return new self($intent, $holdGeneration);
    }

    /**
     * Scheme, host and port. The only form of the destination that may be logged.
     */
    public function redactedDestination(): string
    {
        return $this->intent->redactedDestination();
    }

    /**
     * The request body, with the destination in full.
     *
     * @return array{stream: string, session_id: string, epoch: int, kid: string, key_epoch: int, revision: int, predecessor: int, destination: string, hold_generation: int}
     */
    public function toArray(): array
    {
        return [...$this->intent->toArray(), 'hold_generation' => $this->holdGeneration];
    }

    /**
     * The request body with the destination cut to scheme, host and port.
     *
     * @return array{stream: string, session_id: string, epoch: int, kid: string, key_epoch: int, revision: int, predecessor: int, destination: string, hold_generation: int}
     */
    public function toRedactedArray(): array
    {
        return [...$this->intent->toRedactedArray(), 'hold_generation' => $this->holdGeneration];
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return $this->toRedactedArray();
    }
}
