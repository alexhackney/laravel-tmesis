<?php

declare(strict_types=1);

namespace AlexHackney\Tmesis\Data\Relays;

use AlexHackney\Tmesis\Keys\SessionEpoch;
use SensitiveParameter;

/**
 * The readback of one managed-relay grant, the body of every `200` on the four
 * managed-relay routes. The openapi component ManagedRelayRecord (tmesis `v0.13.0`,
 * `docs/API.md` 9.9g).
 *
 * The component carries no destination, `kid` or `key_epoch`, and fromArray() removes
 * all three on the way in, so this object cannot hold them even if a node ever sent
 * them.
 *
 * It is the grant's durable record. It does not say whether a leg is sending now.
 */
final readonly class ManagedRelayRecord
{
    public const STATE_ACTIVE = 'active';

    public const STATE_STOP_PENDING = 'stop_pending';

    public const STATE_STOPPED = 'stopped';

    public const STOP_CODE_NONE = '';

    public const STOP_CODE_NEVER_DISPATCHED = 'never_dispatched';

    public const STOP_CODE_AWAITING_EXIT = 'awaiting_exit';

    public const STOP_PROOF_NONE = '';

    public const STOP_PROOF_EXIT_OBSERVED = 'exit_observed';

    public const STOP_PROOF_BOOT_BOUNDARY = 'boot_boundary';

    public const VISIBLE_STATE_NONE = '';

    public const VISIBLE_STATE_CONNECTING = 'connecting';

    public const VISIBLE_STATE_LIVE = 'live';

    public const VISIBLE_STATE_DIAL_FAILED = 'dial_failed';

    public const VISIBLE_STATE_PREDIAL_REFUSED = 'predial_refused';

    public const VISIBLE_STATE_ELIGIBLE = 'eligible';

    public const VISIBLE_STATE_INELIGIBLE = 'ineligible';

    public const VISIBLE_STATE_HELD = 'held';

    public const VISIBLE_STATE_RESUMED = 'resumed';

    public const VISIBLE_STATE_CRASH_PROOF_UNAVAILABLE = 'crash_proof_unavailable';

    public const FAULT_CODE_NONE = '';

    public const FAULT_CODE_DIAL_REFUSED = 'dial_refused';

    public const FAULT_CODE_DIAL_TIMEOUT = 'dial_timeout';

    public const FAULT_CODE_REMOTE_CLOSED = 'remote_closed';

    public const FAULT_CODE_AUTH_REJECTED = 'auth_rejected';

    public const FAULT_CODE_INELIGIBLE_PIPELINE = 'ineligible_pipeline';

    public const FAULT_CODE_CRASH_PROOF_UNAVAILABLE = 'crash_proof_unavailable';

    /**
     * @param  array<string, mixed>  $raw
     */
    private function __construct(private array $raw) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(#[SensitiveParameter] array $data): self
    {
        unset($data['destination'], $data['kid'], $data['key_epoch']);

        return new self($data);
    }

    public function id(): string
    {
        return $this->string('id');
    }

    public function stream(): string
    {
        return $this->string('stream');
    }

    public function sessionId(): string
    {
        return $this->string('session_id');
    }

    /**
     * The SESSION epoch the grant is bound to, as sent. sessionEpoch() is the typed one.
     */
    public function epoch(): int
    {
        return $this->int('epoch');
    }

    /**
     * Not the key epoch and not the fencing epoch. A negative value becomes 0.
     */
    public function sessionEpoch(): SessionEpoch
    {
        return SessionEpoch::fromInt(max(0, $this->epoch()));
    }

    public function revision(): int
    {
        return $this->int('revision');
    }

    public function predecessor(): int
    {
        return $this->int('predecessor');
    }

    /**
     * One of the STATE_* constants.
     */
    public function state(): string
    {
        return $this->string('state');
    }

    /**
     * One of the STOP_CODE_* constants.
     */
    public function stopCode(): string
    {
        return $this->string('stop_code');
    }

    /**
     * One of the STOP_PROOF_* constants.
     */
    public function stopProof(): string
    {
        return $this->string('stop_proof');
    }

    /**
     * The attempt the stop settled; 0 for a grant that was never launched.
     */
    public function stopProofAttempt(): int
    {
        return $this->int('stop_proof_attempt');
    }

    /**
     * True when this boot of the node cannot prove a crash.
     */
    public function crashProofUnavailable(): bool
    {
        return $this->bool('crash_proof_unavailable');
    }

    /**
     * The operator relay hold, which the stream's stop route sets.
     */
    public function held(): bool
    {
        return $this->bool('held');
    }

    /**
     * What a resume sends back as its guard.
     */
    public function holdGeneration(): int
    {
        return $this->int('hold_generation');
    }

    public function dispatchGeneration(): int
    {
        return $this->int('dispatch_generation');
    }

    /**
     * A free pipeline id; empty while there is none.
     */
    public function pipeline(): string
    {
        return $this->string('pipeline');
    }

    /**
     * One of the VISIBLE_STATE_* constants.
     */
    public function visibleState(): string
    {
        return $this->string('visible_state');
    }

    /**
     * One of the FAULT_CODE_* constants.
     */
    public function faultCode(): string
    {
        return $this->string('fault_code');
    }

    public function observedSequence(): int
    {
        return $this->int('observed_sequence');
    }

    /**
     * A retired grant refuses every write and never sends again.
     */
    public function retired(): bool
    {
        return $this->bool('retired');
    }

    /**
     * RFC3339 UTC; null until retirement.
     */
    public function retiredAt(): ?string
    {
        $value = $this->raw['retired_at'] ?? null;

        return is_string($value) ? $value : null;
    }

    public function createdAt(): string
    {
        return $this->string('created_at');
    }

    /**
     * The time of the last fault or change.
     */
    public function updatedAt(): string
    {
        return $this->string('updated_at');
    }

    /**
     * The response as it arrived, unknown fields included, without the three removed
     * ones.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->raw;
    }

    private function string(string $key): string
    {
        $value = $this->raw[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    private function int(string $key): int
    {
        $value = $this->raw[$key] ?? null;

        return is_int($value) ? $value : 0;
    }

    private function bool(string $key): bool
    {
        $value = $this->raw[$key] ?? null;

        return is_bool($value) && $value;
    }
}
