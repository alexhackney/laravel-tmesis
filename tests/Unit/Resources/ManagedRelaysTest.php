<?php

declare(strict_types=1);

use AlexHackney\Tmesis\Data\Relays\ManagedApply;
use AlexHackney\Tmesis\Data\Relays\ManagedRelayRecord;
use AlexHackney\Tmesis\Data\Relays\ManagedResume;
use AlexHackney\Tmesis\Exceptions\AuthenticationException;
use AlexHackney\Tmesis\Exceptions\BadRequestException;
use AlexHackney\Tmesis\Exceptions\ConflictException;
use AlexHackney\Tmesis\Exceptions\FleetOwnedException;
use AlexHackney\Tmesis\Exceptions\InvalidConfigurationException;
use AlexHackney\Tmesis\Exceptions\NotFoundException;
use AlexHackney\Tmesis\Exceptions\NotImplementedException;
use AlexHackney\Tmesis\Exceptions\PayloadTooLargeException;
use AlexHackney\Tmesis\Exceptions\TmesisException;
use AlexHackney\Tmesis\Exceptions\UnavailableException;
use AlexHackney\Tmesis\Exceptions\UnsupportedMediaTypeException;
use AlexHackney\Tmesis\Exceptions\ValidationException;
use AlexHackney\Tmesis\Facades\Tmesis;
use AlexHackney\Tmesis\Keys\KeyEpoch;
use AlexHackney\Tmesis\Keys\SessionEpoch;
use AlexHackney\Tmesis\Resources\Relays;
use AlexHackney\Tmesis\Tests\Contract\Support\SchemaValidator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const MANAGED_OPS_MID = 'mrelay.show-1.ingest';

const MANAGED_OPS_URL = 'rtmps://zq7host.example.com:1935/zq7app/zq7key';

const MANAGED_OPS_BASE = 'http://127.0.0.1:7000/api/v1/managed-relays/';

function managedOpsApply(): ManagedApply
{
    return ManagedApply::make('show-1', 'sess-1', SessionEpoch::fromInt(3), '2026-08', KeyEpoch::fromInt(0), 2, 1, MANAGED_OPS_URL);
}

function managedOpsResume(): ManagedResume
{
    return ManagedResume::make('show-1', 'sess-1', SessionEpoch::fromInt(3), '2026-08', KeyEpoch::fromInt(7), 2, 0, MANAGED_OPS_URL, 4);
}

/**
 * One call of the named operation, on the real client or on the fake.
 */
function managedOpsCall(string $operation, string $mid = MANAGED_OPS_MID): ManagedRelayRecord
{
    $relays = Tmesis::node()->relays();

    return match ($operation) {
        'applyManagedRelay' => $relays->applyManagedRelay($mid, managedOpsApply()),
        'getManagedRelay' => $relays->getManagedRelay($mid),
        'retireManagedRelay' => $relays->retireManagedRelay($mid),
        'resumeManagedRelay' => $relays->resumeManagedRelay($mid, managedOpsResume()),
        default => throw new RuntimeException("No operation [{$operation}]."),
    };
}

/**
 * @return array<string, mixed>
 */
function managedOpsAnswer(): array
{
    return [
        'id' => MANAGED_OPS_MID,
        'stream' => 'show-1',
        'session_id' => 'sess-1',
        'epoch' => 3,
        'revision' => 2,
        'predecessor' => 1,
        'state' => 'active',
        'stop_code' => '',
        'stop_proof' => '',
        'stop_proof_attempt' => 0,
        'crash_proof_unavailable' => false,
        'held' => false,
        'hold_generation' => 0,
        'dispatch_generation' => 1,
        'pipeline' => 'passthrough',
        'visible_state' => 'connecting',
        'fault_code' => '',
        'observed_sequence' => 1,
        'retired' => false,
        'retired_at' => null,
        'created_at' => '2026-08-28T19:12:01Z',
        'updated_at' => '2026-08-28T19:12:01Z',
    ];
}

/**
 * @param  list<string>  $paths
 * @return array<string, mixed>
 */
function managedOpsError(string $code, array $paths = [], ?string $milestone = null): array
{
    return ['error' => [
        'code' => $code,
        'message' => 'the node said no',
        'details' => $paths === [] ? null : array_map(fn (string $path): array => ['path' => $path, 'message' => 'refused'], $paths),
        'request_id' => 'req_01J8ZC',
        'milestone' => $milestone,
    ]];
}

it('sends each operation as the contract writes it and decodes the record', function (string $operation, string $method, string $suffix, ?array $body): void {
    Http::fake(['*' => Http::response(managedOpsAnswer())]);

    $record = managedOpsCall($operation);

    expect($record->id())->toBe(MANAGED_OPS_MID)
        ->and($record->toArray())->toBe(managedOpsAnswer());

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === $method
        && $request->url() === MANAGED_OPS_BASE.MANAGED_OPS_MID.$suffix
        && $request->hasHeader('Authorization', 'Bearer test-token')
        && ($body === null ? $request->body() === '' : json_decode($request->body(), true) === $body));
})->with([
    'apply' => ['applyManagedRelay', 'PUT', '', [
        'stream' => 'show-1', 'session_id' => 'sess-1', 'epoch' => 3, 'kid' => '2026-08', 'key_epoch' => 0,
        'revision' => 2, 'predecessor' => 1, 'destination' => MANAGED_OPS_URL,
    ]],
    'get' => ['getManagedRelay', 'GET', '', null],
    'retire' => ['retireManagedRelay', 'DELETE', '', null],
    'resume' => ['resumeManagedRelay', 'POST', '/resume', [
        'stream' => 'show-1', 'session_id' => 'sess-1', 'epoch' => 3, 'kid' => '2026-08', 'key_epoch' => 7,
        'revision' => 2, 'predecessor' => 0, 'destination' => MANAGED_OPS_URL, 'hold_generation' => 4,
    ]],
]);

it('accepts every id inside the managed grammar', function (string $mid): void {
    Relays::guardManagedRelayId($mid);

    Http::fake(['*' => Http::response(managedOpsAnswer())]);
    managedOpsCall('getManagedRelay', $mid);

    Http::assertSent(fn (Request $request): bool => $request->url() === MANAGED_OPS_BASE.$mid);
})->with([
    'one character' => ['mrelay.a'],
    'a digit first' => ['mrelay.9'],
    'dot, underscore and dash' => ['mrelay.a._-Z'],
    'the longest' => ['mrelay.'.str_repeat('a', 128)],
]);

it('refuses an id outside the managed grammar before any request, echoing nothing', function (string $mid): void {
    Http::fake();

    foreach (['applyManagedRelay', 'getManagedRelay', 'retireManagedRelay', 'resumeManagedRelay'] as $operation) {
        try {
            managedOpsCall($operation, $mid);
            $this->fail("{$operation} sent");
        } catch (InvalidConfigurationException $e) {
            expect($e->getMessage())->toBe('The config key [managed_relay.id] is invalid: it must be "mrelay." followed by 1 to 128 characters of [A-Za-z0-9._-], starting with a letter or a digit.');
        }
    }

    Http::assertNothingSent();
})->with([
    'empty' => [''],
    'prefix only' => ['mrelay.'],
    'no dot' => ['mrelay'],
    'a legacy relay id' => ['zq7-relay-1'],
    'upper case prefix' => ['MRELAY.zq7'],
    'dash first' => ['mrelay.-zq7'],
    'dot first' => ['mrelay..zq7'],
    'underscore first' => ['mrelay._zq7'],
    'slash' => ['mrelay.zq7/resume'],
    'space' => ['mrelay.zq7 a'],
    'percent' => ['mrelay.zq7%2F'],
    'query' => ['mrelay.zq7?a'],
    'trailing newline' => ["mrelay.zq7\n"],
    'leading space' => [' mrelay.zq7'],
    'too long' => ['mrelay.'.str_repeat('a', 129)],
    'non ascii' => ['mrelay.zq7é'],
]);

it('maps each declared status and code to its exception class', function (string $operation, int $status, string $code, string $class): void {
    Http::fake(['*' => Http::response(managedOpsError($code), $status)]);

    try {
        managedOpsCall($operation);
        $this->fail('Expected an exception.');
    } catch (TmesisException $e) {
        expect($e::class)->toBe($class)
            ->and($e->status())->toBe($status)
            ->and($e->code())->toBe($code)
            ->and($e->requestId())->toBe('req_01J8ZC')
            ->and($e->getMessage())->toBe("The Tmesis node answered {$status} ({$code}).");
    }
})->with([
    'apply 400' => ['applyManagedRelay', 400, 'bad_request', BadRequestException::class],
    'apply 401' => ['applyManagedRelay', 401, 'unauthorized', AuthenticationException::class],
    'apply 409 conflict' => ['applyManagedRelay', 409, 'managed_conflict', ConflictException::class],
    'apply 409 target' => ['applyManagedRelay', 409, 'managed_target_unavailable', ConflictException::class],
    'apply 409 fleet' => ['applyManagedRelay', 409, 'fleet_owned', FleetOwnedException::class],
    'apply 413' => ['applyManagedRelay', 413, 'payload_too_large', PayloadTooLargeException::class],
    'apply 415' => ['applyManagedRelay', 415, 'unsupported_media_type', UnsupportedMediaTypeException::class],
    'apply 422' => ['applyManagedRelay', 422, 'validation_failed', ValidationException::class],
    'apply 503 tag' => ['applyManagedRelay', 503, 'managed_tag_unavailable', UnavailableException::class],
    'apply 503 journal' => ['applyManagedRelay', 503, 'journal_unavailable', UnavailableException::class],
    'get 401' => ['getManagedRelay', 401, 'unauthorized', AuthenticationException::class],
    'get 404' => ['getManagedRelay', 404, 'not_found', NotFoundException::class],
    'get 422' => ['getManagedRelay', 422, 'validation_failed', ValidationException::class],
    'get 503' => ['getManagedRelay', 503, 'journal_unavailable', UnavailableException::class],
    'retire 404' => ['retireManagedRelay', 404, 'not_found', NotFoundException::class],
    'retire 503' => ['retireManagedRelay', 503, 'journal_unavailable', UnavailableException::class],
    'resume 400' => ['resumeManagedRelay', 400, 'bad_request', BadRequestException::class],
    'resume 404' => ['resumeManagedRelay', 404, 'not_found', NotFoundException::class],
    'resume 409 conflict' => ['resumeManagedRelay', 409, 'managed_conflict', ConflictException::class],
    'resume 409 target' => ['resumeManagedRelay', 409, 'managed_target_unavailable', ConflictException::class],
    'resume 422' => ['resumeManagedRelay', 422, 'validation_failed', ValidationException::class],
    'resume 503' => ['resumeManagedRelay', 503, 'managed_tag_unavailable', UnavailableException::class],
]);

it('keeps the fleet-owned path on a PUT', function (): void {
    Http::fake(['*' => Http::response(managedOpsError('fleet_owned', ['stream']), 409)]);

    try {
        managedOpsCall('applyManagedRelay');
        $this->fail('Expected an exception.');
    } catch (FleetOwnedException $e) {
        expect($e->ownedPaths())->toBe(['stream']);
    }
});

it('keeps the milestone on a 501', function (): void {
    Http::fake(['*' => Http::response(managedOpsError('not_implemented', [], 'M9'), 501)]);

    try {
        managedOpsCall('getManagedRelay');
        $this->fail('Expected an exception.');
    } catch (NotImplementedException $e) {
        expect($e->milestone())->toBe('M9');
    }
});

it('records redacted arguments on the fake and answers a record', function (): void {
    $fake = Tmesis::fake();
    Http::fake();

    // A sequence the node takes: create, update, a stop to hold, then resume and retire.
    $capture = ['show-1', 'sess-1', SessionEpoch::fromInt(3), '2026-08', KeyEpoch::fromInt(7)];
    $create = ManagedApply::make(...$capture, revision: 1, predecessor: 0, destination: MANAGED_OPS_URL);
    $update = ManagedApply::make(...$capture, revision: 2, predecessor: 1, destination: MANAGED_OPS_URL);
    $lift = ManagedResume::make(...$capture, revision: 2, predecessor: 1, destination: MANAGED_OPS_URL, holdGeneration: 1);
    $relays = Tmesis::node()->relays();

    $relays->applyManagedRelay(MANAGED_OPS_MID, $create);
    $relays->applyManagedRelay(MANAGED_OPS_MID, $update);
    $relays->stopRelays('show-1');
    $relays->getManagedRelay(MANAGED_OPS_MID);
    $relays->resumeManagedRelay(MANAGED_OPS_MID, $lift);
    $relays->retireManagedRelay(MANAGED_OPS_MID);

    expect(array_column($fake->calls(), 'operation'))->toBe(['applyManagedRelay', 'applyManagedRelay', 'stopRelays', 'getManagedRelay', 'resumeManagedRelay', 'retireManagedRelay'])
        ->and(array_column($fake->calls(), 'args'))->toBe([
            ['mid' => MANAGED_OPS_MID, ...$create->toRedactedArray()],
            ['mid' => MANAGED_OPS_MID, ...$update->toRedactedArray()],
            ['streamId' => 'show-1'],
            ['mid' => MANAGED_OPS_MID],
            ['mid' => MANAGED_OPS_MID, ...$lift->toRedactedArray()],
            ['mid' => MANAGED_OPS_MID],
        ])
        ->and((string) json_encode($fake->calls()))->not->toContain('zq7app')->not->toContain('zq7key');

    Http::assertNothingSent();
});

it('answers records that are valid, secret free and consistent with the calls', function (): void {
    Tmesis::fake();

    $capture = ['show-1', 'sess-1', SessionEpoch::fromInt(3), '2026-08', KeyEpoch::fromInt(7)];
    $relays = Tmesis::node()->relays();

    $relays->applyManagedRelay(MANAGED_OPS_MID, ManagedApply::make(...$capture, revision: 1, predecessor: 0, destination: MANAGED_OPS_URL));
    $apply = $relays->applyManagedRelay(MANAGED_OPS_MID, ManagedApply::make(...$capture, revision: 2, predecessor: 1, destination: MANAGED_OPS_URL));
    $relays->stopRelays('show-1');
    $get = $relays->getManagedRelay(MANAGED_OPS_MID);
    $resume = $relays->resumeManagedRelay(MANAGED_OPS_MID, ManagedResume::make(...$capture, revision: 2, predecessor: 1, destination: MANAGED_OPS_URL, holdGeneration: 1));
    $retire = $relays->retireManagedRelay(MANAGED_OPS_MID);

    $validator = SchemaValidator::forOpenApi();

    foreach ([$apply, $get, $retire, $resume] as $record) {
        $document = json_decode((string) json_encode($record->toArray()), false);

        $validator->assertValid($document, '/components/schemas/ManagedRelayRecord');

        expect($record->toArray())->toHaveCount(22)
            ->and($record->id())->toBe(MANAGED_OPS_MID)
            ->and((string) json_encode($record->toArray()))->not->toContain('zq7');
    }

    foreach ([[$apply, 1], [$resume, 1]] as [$record, $predecessor]) {
        expect($record->stream())->toBe('show-1')
            ->and($record->sessionId())->toBe('sess-1')
            ->and($record->epoch())->toBe(3)
            ->and($record->revision())->toBe(2)
            ->and($record->predecessor())->toBe($predecessor)
            ->and($record->retired())->toBeFalse()
            ->and($record->held())->toBeFalse();
    }

    expect($resume->holdGeneration())->toBe(1)
        ->and($get->held())->toBeTrue()
        ->and($get->retired())->toBeFalse()
        ->and($retire->retired())->toBeTrue()
        ->and($retire->retiredAt())->not->toBeNull()
        ->and($retire->state())->toBe(ManagedRelayRecord::STATE_STOP_PENDING)
        ->and($retire->stopCode())->toBe(ManagedRelayRecord::STOP_CODE_NEVER_DISPATCHED);
});

it('refuses a bad id on the fake before anything is recorded', function (string $operation): void {
    $fake = Tmesis::fake();

    expect(fn () => managedOpsCall($operation, 'relay-1'))->toThrow(InvalidConfigurationException::class)
        ->and($fake->calls())->toBe([]);
})->with(['applyManagedRelay', 'getManagedRelay', 'retireManagedRelay', 'resumeManagedRelay']);
