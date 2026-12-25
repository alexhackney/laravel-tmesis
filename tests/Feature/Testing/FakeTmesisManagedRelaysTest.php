<?php

declare(strict_types=1);

use AlexHackney\Tmesis\Data\Node\NodeConfig;
use AlexHackney\Tmesis\Data\Relays\ManagedApply;
use AlexHackney\Tmesis\Data\Relays\ManagedRelayRecord;
use AlexHackney\Tmesis\Data\Relays\ManagedResume;
use AlexHackney\Tmesis\Exceptions\ConflictException;
use AlexHackney\Tmesis\Exceptions\InvalidConfigurationException;
use AlexHackney\Tmesis\Exceptions\NotFoundException;
use AlexHackney\Tmesis\Exceptions\TmesisException;
use AlexHackney\Tmesis\Exceptions\UnavailableException;
use AlexHackney\Tmesis\Facades\Tmesis;
use AlexHackney\Tmesis\Keys\KeyEpoch;
use AlexHackney\Tmesis\Keys\SessionEpoch;
use AlexHackney\Tmesis\Resources\Relays;
use AlexHackney\Tmesis\Tests\Contract\Support\SchemaValidator;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

// Every host, app and key below is made up. "qk4" marks each secret part, so one needle
// finds any fragment that escaped. The URLs stay up here and tests name them by a short
// label, so no helper takes one as an argument and a dumped trace cannot quote one.

const FAKE_LEDGER_URLS = [
    'first' => 'rtmps://live.example.com:1935/qk4app/qk4key',
    'other' => 'rtmps://live.example.com:1935/qk4app/qk4other',
];

const FAKE_LEDGER_SECRETS = ['qk4app', 'qk4key', 'qk4other'];

const FAKE_LEDGER_MID = 'mrelay.show-1.ingest';

/**
 * The intent's members, without the destination.
 *
 * @param  array<string, mixed>  $changes
 * @return array{stream: string, session_id: string, epoch: int, kid: string, key_epoch: int, revision: int, predecessor: int, url: string}
 */
function fakeLedgerMembers(array $changes = []): array
{
    return array_replace([
        'stream' => 'show-1',
        'session_id' => 'sess-1',
        'epoch' => 3,
        'kid' => '2026-08',
        'key_epoch' => 7,
        'revision' => 1,
        'predecessor' => 0,
        'url' => 'first',
    ], $changes);
}

/**
 * @param  array<string, mixed>  $changes
 */
function fakeLedgerApply(array $changes = [], string $mid = FAKE_LEDGER_MID): ManagedRelayRecord
{
    $m = fakeLedgerMembers($changes);

    return Tmesis::node()->relays()->applyManagedRelay($mid, ManagedApply::make(
        $m['stream'], $m['session_id'], SessionEpoch::fromInt($m['epoch']), $m['kid'], KeyEpoch::fromInt($m['key_epoch']),
        $m['revision'], $m['predecessor'], FAKE_LEDGER_URLS[$m['url']],
    ));
}

/**
 * @param  array<string, mixed>  $changes
 */
function fakeLedgerResume(int $holdGeneration, array $changes = [], string $mid = FAKE_LEDGER_MID): ManagedRelayRecord
{
    $m = fakeLedgerMembers($changes);

    return Tmesis::node()->relays()->resumeManagedRelay($mid, ManagedResume::make(
        $m['stream'], $m['session_id'], SessionEpoch::fromInt($m['epoch']), $m['kid'], KeyEpoch::fromInt($m['key_epoch']),
        $m['revision'], $m['predecessor'], FAKE_LEDGER_URLS[$m['url']], $holdGeneration,
    ));
}

function fakeLedgerGet(string $mid = FAKE_LEDGER_MID): ManagedRelayRecord
{
    return Tmesis::node()->relays()->getManagedRelay($mid);
}

function fakeLedgerRetire(string $mid = FAKE_LEDGER_MID): ManagedRelayRecord
{
    return Tmesis::node()->relays()->retireManagedRelay($mid);
}

function fakeLedgerStop(string $stream = 'show-1'): int
{
    return Tmesis::node()->relays()->stopRelays($stream)->stopped();
}

function fakeLedgerThrown(Closure $call): TmesisException
{
    try {
        $call();
    } catch (TmesisException $e) {
        return $e;
    }

    throw new RuntimeException('Nothing was thrown.');
}

/**
 * A fresh grant as the node reads it back.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function fakeLedgerRecord(array $changes = []): array
{
    return array_replace([
        'id' => FAKE_LEDGER_MID,
        'stream' => 'show-1',
        'session_id' => 'sess-1',
        'epoch' => 3,
        'revision' => 1,
        'predecessor' => 0,
        'state' => 'active',
        'stop_code' => '',
        'stop_proof' => '',
        'stop_proof_attempt' => 0,
        'crash_proof_unavailable' => false,
        'held' => false,
        'hold_generation' => 0,
        'dispatch_generation' => 0,
        'pipeline' => '',
        'visible_state' => '',
        'fault_code' => '',
        'observed_sequence' => 0,
        'retired' => false,
        'retired_at' => null,
        'created_at' => '2026-03-01T10:00:00Z',
        'updated_at' => '2026-03-01T10:00:00Z',
    ], $changes);
}

/**
 * Every way a test or a log line can render a value.
 *
 * @return array<string, string>
 */
function fakeLedgerDumps(mixed $value): array
{
    ob_start();
    var_dump($value);
    $varDump = (string) ob_get_clean();

    $dumper = new CliDumper;
    $dumper->setColors(false);

    return [
        'var_dump' => $varDump,
        'print_r' => print_r($value, true),
        'var_export' => var_export($value, true),
        'array cast' => print_r((array) $value, true),
        'json_encode' => (string) json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR),
        'VarDumper' => (string) $dumper->dump((new VarCloner)->cloneVar($value), true),
    ];
}

beforeEach(function (): void {
    // The trace assertions are empty ones when PHP drops the arguments.
    ini_set('zend.exception_ignore_args', '0');
    Date::setTestNow('2026-03-01T10:00:00Z');
    $this->fake = Tmesis::fake();
    Http::fake();
});

afterEach(function (): void {
    Date::setTestNow();
    Http::assertNothingSent();
});

it('writes and starts nothing on an exact replay after retirement', function (): void {
    fakeLedgerApply();
    $retired = fakeLedgerRetire();

    Date::setTestNow('2026-03-01T11:00:00Z');

    expect(fakeLedgerApply()->toArray())->toBe($retired->toArray())
        ->and(fakeLedgerGet()->toArray())->toBe($retired->toArray());
});

it('reads back what was applied, and writes nothing on a replay', function (): void {
    expect(fakeLedgerApply()->toArray())->toBe(fakeLedgerRecord())
        ->and(fakeLedgerGet()->toArray())->toBe(fakeLedgerRecord());

    Date::setTestNow('2026-03-01T11:00:00Z');

    expect(fakeLedgerApply()->toArray())->toBe(fakeLedgerRecord())
        ->and(fakeLedgerGet()->toArray())->toBe(fakeLedgerRecord());
});

it('updates the grant on a higher revision, a changed destination included', function (array $changes): void {
    fakeLedgerApply();
    Date::setTestNow('2026-03-01T11:00:00Z');

    $updated = fakeLedgerRecord(['revision' => 4, 'predecessor' => 1, 'updated_at' => '2026-03-01T11:00:00Z']);
    $intent = ['revision' => 4, 'predecessor' => 1, ...$changes];

    expect(fakeLedgerApply($intent)->toArray())->toBe($updated)
        ->and(fakeLedgerGet()->toArray())->toBe($updated)
        // The new intent is the stored one: its replay writes nothing.
        ->and(fakeLedgerApply($intent)->toArray())->toBe($updated);
})->with([
    'the same destination' => [[]],
    'a changed destination' => [['url' => 'other']],
]);

it('refuses an intent the node refuses, writing nothing', function (array $changes): void {
    fakeLedgerApply();
    fakeLedgerApply(['revision' => 3, 'predecessor' => 1]);
    $before = fakeLedgerGet()->toArray();

    Date::setTestNow('2026-03-01T11:00:00Z');

    $e = fakeLedgerThrown(fn () => fakeLedgerApply(['revision' => 3, 'predecessor' => 1, ...$changes]));

    expect($e)->toBeInstanceOf(ConflictException::class)
        ->and($e->status())->toBe(409)
        ->and($e->code())->toBe('managed_conflict')
        ->and($e->getMessage())->toBe('The managed relay intent conflicts with the stored grant.')
        ->and(fakeLedgerGet()->toArray())->toBe($before)
        // The stored intent still replays.
        ->and(fakeLedgerApply(['revision' => 3, 'predecessor' => 1])->toArray())->toBe($before);
})->with([
    'same revision, changed kid' => [['kid' => '2026-09']],
    'same revision, changed key epoch' => [['key_epoch' => 8]],
    'same revision, changed destination' => [['url' => 'other']],
    'same revision, changed predecessor' => [['predecessor' => 2]],
    'same revision, changed stream' => [['stream' => 'show-2']],
    'same revision, changed session' => [['session_id' => 'sess-2']],
    'same revision, changed epoch' => [['epoch' => 4]],
    'higher revision, changed kid' => [['revision' => 4, 'predecessor' => 3, 'kid' => '2026-09']],
    'higher revision, changed key epoch' => [['revision' => 4, 'predecessor' => 3, 'key_epoch' => 8]],
    'higher revision, changed stream' => [['revision' => 4, 'predecessor' => 3, 'stream' => 'show-2']],
    'higher revision, changed session' => [['revision' => 4, 'predecessor' => 3, 'session_id' => 'sess-2']],
    'higher revision, changed epoch' => [['revision' => 4, 'predecessor' => 3, 'epoch' => 4]],
    'stale predecessor' => [['revision' => 4, 'predecessor' => 1]],
    'lower revision' => [['revision' => 2, 'predecessor' => 3]],
]);

it('keeps the members of the binding apart before it digests them', function (): void {
    fakeLedgerApply(['stream' => 'show', 'session_id' => '1sess']);

    expect(fn () => fakeLedgerApply(['stream' => 'show1', 'session_id' => 'sess']))->toThrow(ConflictException::class);
});

it('refuses a predecessor on an unknown id, storing nothing', function (): void {
    expect(fn () => fakeLedgerApply(['revision' => 2, 'predecessor' => 1]))->toThrow(ConflictException::class)
        ->and(fn () => fakeLedgerGet())->toThrow(NotFoundException::class);
});

it('refuses an update of a retired grant', function (): void {
    fakeLedgerApply();
    $retired = fakeLedgerRetire()->toArray();

    expect(fn () => fakeLedgerApply(['revision' => 2, 'predecessor' => 1]))->toThrow(ConflictException::class)
        ->and(fakeLedgerGet()->toArray())->toBe($retired);
});

it('retires a grant once, to stop_pending', function (): void {
    fakeLedgerApply();
    Date::setTestNow('2026-03-01T11:00:00Z');

    $retired = fakeLedgerRecord([
        'state' => 'stop_pending',
        'stop_code' => 'never_dispatched',
        'retired' => true,
        'retired_at' => '2026-03-01T11:00:00Z',
        'dispatch_generation' => 1,
        'updated_at' => '2026-03-01T11:00:00Z',
    ]);

    expect(fakeLedgerRetire()->toArray())->toBe($retired);

    Date::setTestNow('2026-03-01T12:00:00Z');

    expect(fakeLedgerRetire()->toArray())->toBe($retired)
        ->and(fakeLedgerGet()->toArray())->toBe($retired);
});

it('stamps a retirement once when the clock advances on every read', function (): void {
    fakeLedgerApply();

    // The node being mirrored samples ONE time for retired_at and updated_at. A
    // frozen clock cannot tell one reading from another, so this one advances on
    // every read: a retirement that reads the clock twice writes two instants.
    $reads = 0;

    Date::setTestNow(static function () use (&$reads): DateTimeImmutable {
        return (new DateTimeImmutable('2026-03-01T10:00:00Z'))->modify('+'.($reads++).' seconds');
    });

    $retired = fakeLedgerRetire();

    expect($retired->retiredAt())->not->toBeNull()
        ->and($retired->retiredAt())->toBe($retired->updatedAt());
});

it('answers 404 for a grant it does not hold', function (Closure $call): void {
    fakeLedgerApply(mid: 'mrelay.other');

    $e = fakeLedgerThrown($call);

    expect($e)->toBeInstanceOf(NotFoundException::class)
        ->and($e->status())->toBe(404)
        ->and($e->code())->toBe('not_found')
        ->and($e->getMessage())->toBe('No such managed relay.');
})->with([
    'get' => [fn () => fakeLedgerGet()],
    'retire' => [fn () => fakeLedgerRetire()],
    'resume' => [fn () => fakeLedgerResume(0)],
]);

it('holds on a stop, resumes at the hold generation and advances it on the next stop', function (): void {
    fakeLedgerApply();
    Date::setTestNow('2026-03-01T11:00:00Z');

    $held = fakeLedgerRecord(['held' => true, 'hold_generation' => 1, 'dispatch_generation' => 1, 'updated_at' => '2026-03-01T11:00:00Z']);

    // A managed grant is not a legacy leg: the count does not include it.
    expect(fakeLedgerStop())->toBe(0)
        ->and(fakeLedgerGet()->toArray())->toBe($held);

    Date::setTestNow('2026-03-01T12:00:00Z');

    expect(fakeLedgerStop())->toBe(0)
        ->and(fakeLedgerGet()->toArray())->toBe($held);

    $resumed = array_replace($held, ['held' => false, 'dispatch_generation' => 2, 'updated_at' => '2026-03-01T12:00:00Z']);

    expect(fakeLedgerResume(1)->toArray())->toBe($resumed)
        ->and(fakeLedgerGet()->toArray())->toBe($resumed);

    fakeLedgerStop();

    expect(fakeLedgerGet()->toArray())->toBe(array_replace($resumed, ['held' => true, 'hold_generation' => 2, 'dispatch_generation' => 3]));
});

it('refuses a resume the node refuses, writing nothing', function (int $holdGeneration, array $changes): void {
    fakeLedgerApply();
    fakeLedgerStop();
    fakeLedgerResume(1);
    fakeLedgerStop();
    $before = fakeLedgerGet()->toArray();

    $e = fakeLedgerThrown(fn () => fakeLedgerResume($holdGeneration, $changes));

    expect($e)->toBeInstanceOf(ConflictException::class)
        ->and($e->code())->toBe('managed_conflict')
        ->and(fakeLedgerGet()->toArray())->toBe($before);
})->with([
    'stale hold generation' => [1, []],
    'future hold generation' => [3, []],
    'another revision' => [2, ['revision' => 2, 'predecessor' => 1]],
    'another predecessor' => [2, ['predecessor' => 1]],
    'another destination' => [2, ['url' => 'other']],
    'another kid' => [2, ['kid' => '2026-09']],
    'another key epoch' => [2, ['key_epoch' => 8]],
    'another stream' => [2, ['stream' => 'show-2']],
    'another session' => [2, ['session_id' => 'sess-2']],
    'another epoch' => [2, ['epoch' => 4]],
]);

it('refuses a resume of a grant that is not held', function (): void {
    fakeLedgerApply();

    expect(fn () => fakeLedgerResume(0))->toThrow(ConflictException::class)
        ->and(fakeLedgerGet()->toArray())->toBe(fakeLedgerRecord());
});

it('refuses a resume of a retired grant that was held', function (): void {
    fakeLedgerApply();
    fakeLedgerStop();
    $retired = fakeLedgerRetire()->toArray();

    expect($retired['held'])->toBeTrue()
        ->and($retired['hold_generation'])->toBe(1)
        ->and(fn () => fakeLedgerResume(1))->toThrow(ConflictException::class)
        ->and(fakeLedgerGet()->toArray())->toBe($retired);
});

it('keeps the hold through an update, and resumes on the updated intent only', function (): void {
    fakeLedgerApply();
    fakeLedgerStop();

    $updated = fakeLedgerApply(['revision' => 2, 'predecessor' => 1, 'url' => 'other']);

    expect($updated->toArray())->toBe(fakeLedgerRecord([
        'revision' => 2, 'predecessor' => 1, 'held' => true, 'hold_generation' => 1, 'dispatch_generation' => 1,
    ]))
        ->and(fn () => fakeLedgerResume(1))->toThrow(ConflictException::class)
        ->and(fakeLedgerResume(1, ['revision' => 2, 'predecessor' => 1, 'url' => 'other'])->held())->toBeFalse();
});

it('leaves a grant of another stream and a retired grant untouched by a stop', function (): void {
    fakeLedgerApply(['stream' => 'show-2'], 'mrelay.elsewhere');
    fakeLedgerApply(mid: 'mrelay.retired');
    $retired = fakeLedgerRetire('mrelay.retired')->toArray();
    $elsewhere = fakeLedgerGet('mrelay.elsewhere')->toArray();
    fakeLedgerApply();

    Date::setTestNow('2026-03-01T11:00:00Z');
    fakeLedgerStop();

    expect(fakeLedgerGet()->held())->toBeTrue()
        ->and(fakeLedgerGet('mrelay.elsewhere')->toArray())->toBe($elsewhere)
        ->and(fakeLedgerGet('mrelay.retired')->toArray())->toBe($retired);
});

it('keeps one ledger across its nodes', function (): void {
    fakeLedgerApply();

    $other = $this->fake->connect(new NodeConfig('other', 'https://other.example.com', 'made-up-token'))->relays();

    expect($other->getManagedRelay(FAKE_LEDGER_MID)->toArray())->toBe(fakeLedgerRecord());
});

it('throws what throwOn() was given before the ledger is touched', function (string $operation, Closure $call): void {
    fakeLedgerApply();
    fakeLedgerStop();
    $before = fakeLedgerGet()->toArray();
    $thrown = new UnavailableException('made up');

    // The read back goes past throwOn(), which an armed get would not.
    $this->fake->throwOn($operation, $thrown);

    expect(fakeLedgerThrown($call))->toBe($thrown)
        ->and($this->fake->managedRelay(FAKE_LEDGER_MID)->toArray())->toBe($before);
})->with([
    'apply' => ['applyManagedRelay', fn () => fakeLedgerApply(['revision' => 2, 'predecessor' => 1])],
    'get' => ['getManagedRelay', fn () => fakeLedgerGet()],
    'retire' => ['retireManagedRelay', fn () => fakeLedgerRetire()],
    'resume' => ['resumeManagedRelay', fn () => fakeLedgerResume(1)],
]);

it('answers records the contract accepts', function (): void {
    $records = [fakeLedgerApply()];
    fakeLedgerStop();
    $records[] = fakeLedgerGet();
    $records[] = fakeLedgerResume(1);
    $records[] = fakeLedgerApply(['revision' => 2, 'predecessor' => 1]);
    $records[] = fakeLedgerRetire();

    $validator = SchemaValidator::forOpenApi();

    foreach ($records as $record) {
        $validator->assertValid(json_decode((string) json_encode($record->toArray()), false), '/components/schemas/ManagedRelayRecord');

        expect($record->toArray())->toHaveCount(22);
    }
});

it('holds no destination path or key, however it is dumped', function (): void {
    $records = [fakeLedgerApply()];
    fakeLedgerStop();
    $records[] = fakeLedgerResume(1);
    $records[] = fakeLedgerApply(['revision' => 2, 'predecessor' => 1, 'url' => 'other']);
    $records[] = fakeLedgerGet();
    $records[] = fakeLedgerRetire();

    $values = [
        'calls' => $this->fake->calls(),
        'fake' => $this->fake,
        'records' => array_map(fn (ManagedRelayRecord $record): array => $record->toArray(), $records),
        'record objects' => $records,
    ];

    // The redacted destination is what a recorded call may carry.
    expect((string) json_encode($this->fake->calls()))->toContain('live.example.com:1935')
        ->and(print_r($this->fake, true))->toContain(FAKE_LEDGER_MID);

    foreach ($values as $what => $value) {
        foreach (fakeLedgerDumps($value) as $how => $dump) {
            foreach (FAKE_LEDGER_SECRETS as $secret) {
                expect(str_contains($dump, $secret))->toBeFalse("The {$how} dump of the {$what} carries {$secret}.");
            }
        }
    }
});

it('leaks nothing from a refusal', function (Closure $call): void {
    fakeLedgerApply();
    fakeLedgerStop();

    $e = fakeLedgerThrown($call);
    $trace = (string) json_encode($e->getTrace(), JSON_PARTIAL_OUTPUT_ON_ERROR);

    // The error's status is an argument in the trace, so it keeps arguments and the
    // absences below are not empty ones.
    expect($trace)->toContain('"args":['.$e->status());

    foreach (FAKE_LEDGER_SECRETS as $secret) {
        expect((string) $e)->not->toContain($secret)
            ->and($trace)->not->toContain($secret)
            ->and((string) json_encode($e->error()?->toArray()))->not->toContain($secret);
    }

    expect($e->getMessage())->not->toContain('mrelay.');
})->with([
    'apply conflict' => [fn () => fakeLedgerApply(['url' => 'other'])],
    'apply unknown predecessor' => [fn () => fakeLedgerApply(['revision' => 2, 'predecessor' => 1], 'mrelay.unknown')],
    'resume conflict' => [fn () => fakeLedgerResume(1, ['url' => 'other'])],
    'resume unknown' => [fn () => fakeLedgerResume(1, mid: 'mrelay.unknown')],
]);

it('records nothing for an invalid destination', function (): void {
    $apply = fn () => Tmesis::node()->relays()->applyManagedRelay(FAKE_LEDGER_MID, ManagedApply::make(
        'show-1', 'sess-1', SessionEpoch::fromInt(3), '2026-08', KeyEpoch::fromInt(7), 1, 0, 'rtmp://live.example.com/app/key',
    ));

    expect($apply)->toThrow(InvalidConfigurationException::class)
        ->and($this->fake->calls())->toBe([])
        ->and(fn () => fakeLedgerGet())->toThrow(NotFoundException::class);
});

it('keeps the id guard ahead of the record on the fake', function (): void {
    expect(fn () => Relays::guardManagedRelayId('relay-1'))->toThrow(InvalidConfigurationException::class)
        ->and(fn () => fakeLedgerGet('relay-1'))->toThrow(InvalidConfigurationException::class)
        ->and($this->fake->calls())->toBe([]);
});
