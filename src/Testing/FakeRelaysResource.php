<?php

declare(strict_types=1);

namespace AlexHackney\Tmesis\Testing;

use AlexHackney\Tmesis\Data\Relays\ManagedApply;
use AlexHackney\Tmesis\Data\Relays\ManagedRelayRecord;
use AlexHackney\Tmesis\Data\Relays\ManagedResume;
use AlexHackney\Tmesis\Data\Relays\RelayInput;
use AlexHackney\Tmesis\Data\Relays\RelayListResponse;
use AlexHackney\Tmesis\Data\Relays\RelayPatch;
use AlexHackney\Tmesis\Data\Relays\RelayRecord;
use AlexHackney\Tmesis\Data\Relays\RelayStopResponse;
use AlexHackney\Tmesis\Resources\Relays;
use SensitiveParameter;

/**
 * Relay reads and writes, answered from FakeTmesis's canned data.
 *
 * A recorded call carries the stream and relay ids and, where a destination was sent,
 * its REDACTION. Never a URL: the call log cannot hold a credential, and a consumer
 * asserting on a recorded createRelay is asserting on scheme, host and port.
 */
class FakeRelaysResource extends Relays
{
    public function __construct(private readonly FakeTmesis $fake, private readonly string $node)
    {
        // Deliberately does not call parent::__construct(): there is no transport.
    }

    public function listRelays(string $streamId): RelayListResponse
    {
        $this->fake->record('listRelays', $this->node, ['streamId' => $streamId]);

        return $this->fake->relayList($streamId);
    }

    public function getRelay(string $streamId, string $relayId): RelayRecord
    {
        $this->fake->record('getRelay', $this->node, ['streamId' => $streamId, 'relayId' => $relayId]);

        return $this->fake->relay($streamId, $relayId);
    }

    public function createRelay(string $streamId, RelayInput $relay): RelayRecord
    {
        // Before the record, and the same guards the real resource runs: the fake
        // refuses exactly what the node refuses.
        self::guardRelayId($relay->id());

        $this->fake->record('createRelay', $this->node, [
            'streamId' => $streamId,
            'relayId' => $relay->id(),
            'url' => $relay->redacted(),
            'enabled' => $relay->enabled(),
        ]);

        return $this->fake->createdRelay($streamId, $relay);
    }

    public function updateRelay(string $streamId, string $relayId, RelayPatch $patch): RelayRecord
    {
        self::guardRelayPatch($patch);

        $this->fake->record('updateRelay', $this->node, [
            'streamId' => $streamId,
            'relayId' => $relayId,
            'url' => $patch->redacted(),
            'enabled' => $patch->enabled(),
        ]);

        return $this->fake->patchedRelay($streamId, $relayId, $patch);
    }

    public function deleteRelay(string $streamId, string $relayId): RelayStopResponse
    {
        $this->fake->record('deleteRelay', $this->node, ['streamId' => $streamId, 'relayId' => $relayId]);

        return $this->fake->deletedRelay($streamId, $relayId);
    }

    public function stopRelays(string $streamId): RelayStopResponse
    {
        $this->fake->record('stopRelays', $this->node, ['streamId' => $streamId]);

        return $this->fake->stoppedRelays($streamId);
    }

    /*
     * The four managed-relay calls answer a canned record and keep no state: a get
     * after an apply does not reflect it.
     */

    public function applyManagedRelay(#[SensitiveParameter] string $mid, ManagedApply $apply): ManagedRelayRecord
    {
        self::guardManagedRelayId($mid);

        $intent = $apply->toRedactedArray();

        $this->fake->record('applyManagedRelay', $this->node, ['mid' => $mid, ...$intent]);

        return self::cannedGrant($mid, [
            'stream' => $intent['stream'],
            'session_id' => $intent['session_id'],
            'epoch' => $intent['epoch'],
            'revision' => $intent['revision'],
            'predecessor' => $intent['predecessor'],
        ]);
    }

    public function getManagedRelay(#[SensitiveParameter] string $mid): ManagedRelayRecord
    {
        self::guardManagedRelayId($mid);

        $this->fake->record('getManagedRelay', $this->node, ['mid' => $mid]);

        return self::cannedGrant($mid);
    }

    public function retireManagedRelay(#[SensitiveParameter] string $mid): ManagedRelayRecord
    {
        self::guardManagedRelayId($mid);

        $this->fake->record('retireManagedRelay', $this->node, ['mid' => $mid]);

        return self::cannedGrant($mid, [
            'state' => ManagedRelayRecord::STATE_STOPPED,
            'stop_code' => ManagedRelayRecord::STOP_CODE_NEVER_DISPATCHED,
            'retired' => true,
            'retired_at' => '2026-01-01T00:00:00Z',
        ]);
    }

    public function resumeManagedRelay(#[SensitiveParameter] string $mid, ManagedResume $resume): ManagedRelayRecord
    {
        self::guardManagedRelayId($mid);

        $intent = $resume->toRedactedArray();

        $this->fake->record('resumeManagedRelay', $this->node, ['mid' => $mid, ...$intent]);

        return self::cannedGrant($mid, [
            'stream' => $intent['stream'],
            'session_id' => $intent['session_id'],
            'epoch' => $intent['epoch'],
            'revision' => $intent['revision'],
            'predecessor' => $intent['predecessor'],
            'hold_generation' => $intent['hold_generation'],
            'visible_state' => ManagedRelayRecord::VISIBLE_STATE_RESUMED,
        ]);
    }

    /**
     * @param  array<string, mixed>  $values  what this call changes
     */
    private static function cannedGrant(string $mid, array $values = []): ManagedRelayRecord
    {
        return ManagedRelayRecord::fromArray([
            'id' => $mid,
            'stream' => 'fake-stream',
            'session_id' => 'fake-session',
            'epoch' => 1,
            'revision' => 1,
            'predecessor' => 0,
            'state' => ManagedRelayRecord::STATE_ACTIVE,
            'stop_code' => ManagedRelayRecord::STOP_CODE_NONE,
            'stop_proof' => ManagedRelayRecord::STOP_PROOF_NONE,
            'stop_proof_attempt' => 0,
            'crash_proof_unavailable' => false,
            'held' => false,
            'hold_generation' => 0,
            'dispatch_generation' => 0,
            'pipeline' => '',
            'visible_state' => ManagedRelayRecord::VISIBLE_STATE_NONE,
            'fault_code' => ManagedRelayRecord::FAULT_CODE_NONE,
            'observed_sequence' => 0,
            'retired' => false,
            'retired_at' => null,
            'created_at' => '2026-01-01T00:00:00Z',
            'updated_at' => '2026-01-01T00:00:00Z',
            ...$values,
        ]);
    }
}
