<?php

declare(strict_types=1);

use AlexHackney\Tmesis\Client\NodeRegistry;
use AlexHackney\Tmesis\Client\Transport;
use AlexHackney\Tmesis\Data\ErrorResponse;
use AlexHackney\Tmesis\Data\Node\NodeConfig;
use AlexHackney\Tmesis\Data\Relays\ManagedApply;
use AlexHackney\Tmesis\Data\Relays\ManagedRelayRecord;
use AlexHackney\Tmesis\Data\Relays\ManagedResume;
use AlexHackney\Tmesis\Exceptions\AuthenticationException;
use AlexHackney\Tmesis\Exceptions\ConflictException;
use AlexHackney\Tmesis\Exceptions\ConnectionException;
use AlexHackney\Tmesis\Exceptions\ErrorMap;
use AlexHackney\Tmesis\Exceptions\InsecureTransportException;
use AlexHackney\Tmesis\Exceptions\InvalidConfigurationException;
use AlexHackney\Tmesis\Exceptions\TmesisException;
use AlexHackney\Tmesis\Exceptions\UnavailableException;
use AlexHackney\Tmesis\Exceptions\ValidationException;
use AlexHackney\Tmesis\Facades\Tmesis;
use AlexHackney\Tmesis\Keys\KeyEpoch;
use AlexHackney\Tmesis\Keys\SessionEpoch;
use AlexHackney\Tmesis\Resources\Relays;
use AlexHackney\Tmesis\Support\RelayUrl;
use AlexHackney\Tmesis\Testing\FakeRelaysResource;
use AlexHackney\Tmesis\Testing\FakeTmesis;
use AlexHackney\Tmesis\Tests\TestCase;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException as LaravelConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

// Every host, app, key and token below is made up. "zq7" marks each secret part, so one
// needle finds any fragment that escaped. The values stay up here, away from the calls,
// because a dumped trace can quote the source lines around a frame.

const MANAGED_LEAK_URL = 'rtmps://zq7host.example.com:1935/zq7app/zq7key';

const MANAGED_LEAK_TOKEN = 'zq7token';

const MANAGED_LEAK_WEBHOOK_SECRET = 'zq7webhook';

const MANAGED_LEAK_HOOK_SECRET = 'zq7hook';

const MANAGED_LEAK_KEYTERMS_SECRET = 'zq7keyterms';

const MANAGED_LEAK_BAD_MID = 'rtmps://live.example.com/app/zq7key';

const MANAGED_LEAK_NEEDLE = 'zq7';

// The parts that stay secret after the destination is redacted to scheme, host, port.
const MANAGED_LEAK_SECRETS = ['zq7app', 'zq7key', 'zq7token', 'zq7webhook', 'zq7hook', 'zq7keyterms'];

const MANAGED_LEAK_MID = 'mrelay.show-1.ingest';

const MANAGED_LEAK_OPERATIONS = ['applyManagedRelay', 'getManagedRelay', 'retireManagedRelay', 'resumeManagedRelay'];

function managedLeakCall(string $operation): ManagedRelayRecord
{
    $relays = Tmesis::node()->relays();
    $intent = ['show-1', 'sess-1', SessionEpoch::fromInt(3), '2026-08', KeyEpoch::fromInt(7), 2, 1, MANAGED_LEAK_URL];

    return match ($operation) {
        'applyManagedRelay' => $relays->applyManagedRelay(MANAGED_LEAK_MID, ManagedApply::make(...$intent)),
        'getManagedRelay' => $relays->getManagedRelay(MANAGED_LEAK_MID),
        'retireManagedRelay' => $relays->retireManagedRelay(MANAGED_LEAK_MID),
        'resumeManagedRelay' => $relays->resumeManagedRelay(MANAGED_LEAK_MID, ManagedResume::make(...$intent, holdGeneration: 4)),
        default => throw new RuntimeException("No operation [{$operation}]."),
    };
}

function managedLeakThrown(string $operation): TmesisException
{
    try {
        managedLeakCall($operation);
    } catch (TmesisException $e) {
        return $e;
    }

    throw new RuntimeException('Nothing was thrown.');
}

/**
 * A response body that echoes the destination and the admin token everywhere a node
 * could put them.
 *
 * @return array<string, mixed>
 */
function managedLeakEcho(string $code): array
{
    $echo = 'refused '.MANAGED_LEAK_URL.' for Bearer '.MANAGED_LEAK_TOKEN;

    return [
        'error' => [
            'code' => $code,
            'message' => $echo,
            'details' => [['path' => 'destination', 'message' => $echo, 'value' => $echo]],
            'request_id' => 'req_01J8ZC',
            'milestone' => null,
            'received' => ['destination' => MANAGED_LEAK_URL, 'token' => MANAGED_LEAK_TOKEN],
        ],
        'request' => $echo,
    ];
}

/**
 * The exception's trace frames that are the package's own, not the test harness's.
 *
 * @return list<array<string, mixed>>
 */
function managedLeakFrames(TmesisException $e): array
{
    return array_values(array_filter($e->getTrace(), fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'AlexHackney\\Tmesis\\')
        && ! str_starts_with($frame['class'] ?? '', 'AlexHackney\\Tmesis\\Tests\\')));
}

/**
 * What the package put on an exception, dumped every way. The test harness's own
 * frames are left out: they reach the app container, which holds the configured token
 * and is too large to dump.
 *
 * @return array<string, string>
 */
function managedLeakDumps(TmesisException $e): array
{
    $value = (object) [
        'message' => $e->getMessage(),
        'error' => $e->error(),
        'previous' => $e->getPrevious(),
        'frames' => managedLeakFrames($e),
    ];

    ob_start();
    var_dump($value);
    $varDump = (string) ob_get_clean();

    $dumper = new CliDumper;
    $dumper->setColors(false);

    return [
        'array cast' => print_r((array) $value, true),
        'var_dump' => $varDump,
        'print_r' => print_r($value, true),
        'json_encode' => (string) json_encode($value),
        'VarDumper' => (string) $dumper->dump((new VarCloner)->cloneVar($value), true),
    ];
}

function managedLeakAssertClean(TmesisException $e, string $witness = MANAGED_LEAK_MID): void
{
    $trace = (string) json_encode($e->getTrace(), JSON_PARTIAL_OUTPUT_ON_ERROR);

    // The witness is a harmless argument the failing path passes (the mid is in the
    // path handed to Transport), so its presence proves the trace carries arguments
    // and the absences below are not empty ones.
    expect($trace)->toContain($witness)
        ->and($trace)->not->toContain(MANAGED_LEAK_NEEDLE)
        ->and((string) $e)->not->toContain(MANAGED_LEAK_NEEDLE)
        ->and((string) json_encode($e->error()?->toArray()))->not->toContain(MANAGED_LEAK_NEEDLE);

    // No frame may hold what was thrown underneath, or the response: each can carry
    // the request. Checked before the dumps, which cannot walk such an object.
    foreach (managedLeakFrames($e) as $frame) {
        foreach ($frame['args'] ?? [] as $argument) {
            expect($argument instanceof Throwable || $argument instanceof Response || $argument instanceof ErrorResponse)
                ->toBeFalse("{$frame['function']}() keeps ".get_debug_type($argument).' as a trace argument.');
        }
    }

    // The ManagedApply in a frame dumps its redaction, host included, so a dump is
    // held to the secret parts.
    foreach (managedLeakDumps($e) as $how => $dump) {
        foreach (MANAGED_LEAK_SECRETS as $secret) {
            expect(str_contains($dump, $secret))->toBeFalse("The {$how} dump carries {$secret}.");
        }
    }
}

beforeEach(function (): void {
    // The trace assertions are empty ones when PHP drops the arguments.
    ini_set('zend.exception_ignore_args', '0');
    config()->set('tmesis.nodes.'.TestCase::NODE.'.token', MANAGED_LEAK_TOKEN);
});

it('keeps only the safe fields of a response that echoes the request', function (string $operation): void {
    Http::fake(['*' => Http::response(managedLeakEcho('validation_failed'), 422)]);

    $e = managedLeakThrown($operation);

    managedLeakAssertClean($e);

    expect($e)->toBeInstanceOf(ValidationException::class)
        ->and($e->getMessage())->toBe('The Tmesis node answered 422 (validation_failed).')
        ->and($e->code())->toBe('validation_failed')
        ->and($e->requestId())->toBe('req_01J8ZC')
        ->and($e->getPrevious())->toBeNull()
        ->and($e->error()?->toArray())->toBe([
            'code' => 'validation_failed',
            'request_id' => 'req_01J8ZC',
            'milestone' => null,
            'details' => [['path' => 'destination']],
        ]);
})->with(MANAGED_LEAK_OPERATIONS);

it('drops a safe field that is not a string', function (): void {
    $body = ['error' => [
        'code' => 'validation_failed',
        'details' => [['path' => [MANAGED_LEAK_URL]], MANAGED_LEAK_URL],
        'request_id' => [MANAGED_LEAK_URL],
        'milestone' => [MANAGED_LEAK_URL],
    ]];
    Http::fake(['*' => Http::response($body, 422)]);

    $e = managedLeakThrown('applyManagedRelay');

    managedLeakAssertClean($e);

    expect($e->error()?->toArray())->toBe(['code' => 'validation_failed', 'request_id' => '', 'milestone' => null, 'details' => null]);
});

it('leaks nothing on each refusal status', function (int $status, string $code, string $class): void {
    Http::fake(['*' => Http::response(managedLeakEcho($code), $status)]);

    foreach (['applyManagedRelay', 'resumeManagedRelay'] as $operation) {
        $e = managedLeakThrown($operation);

        managedLeakAssertClean($e);
        expect($e)->toBeInstanceOf($class);
    }
})->with([
    '401' => [401, 'unauthorized', AuthenticationException::class],
    '409' => [409, 'managed_conflict', ConflictException::class],
    '422' => [422, 'validation_failed', ValidationException::class],
    '503' => [503, 'managed_tag_unavailable', UnavailableException::class],
]);

it('leaks nothing from a body that is not the error envelope', function (): void {
    Http::fake(['*' => Http::response('<html>'.MANAGED_LEAK_URL.' '.MANAGED_LEAK_TOKEN.'</html>', 502)]);

    $e = managedLeakThrown('applyManagedRelay');

    managedLeakAssertClean($e);
    expect($e->getMessage())->toBe('The Tmesis node answered 502.')->and($e->error())->toBeNull();
});

it('retains no request when the connection fails', function (string $operation): void {
    // Guzzle's own ConnectException, which holds the request: header and body.
    Http::fake(['*' => Http::failedConnection('cURL error 7: '.MANAGED_LEAK_URL.' Bearer '.MANAGED_LEAK_TOKEN)]);

    $e = managedLeakThrown($operation);

    managedLeakAssertClean($e);

    expect($e)->toBeInstanceOf(ConnectionException::class)
        ->and($e->getMessage())->toBe('Could not reach the Tmesis node ['.TestCase::NODE.']: the request got no response.')
        ->and($e->getPrevious())->toBeNull()
        ->and($e->node())->toBe(TestCase::NODE);
})->with(MANAGED_LEAK_OPERATIONS);

it('lets nothing else thrown while sending escape with the request', function (Closure $thrown): void {
    Http::fake(['*' => $thrown]);

    foreach (['applyManagedRelay', 'resumeManagedRelay'] as $operation) {
        $e = managedLeakThrown($operation);

        managedLeakAssertClean($e);
        expect($e)->toBeInstanceOf(ConnectionException::class)->and($e->getPrevious())->toBeNull();
    }
})->with([
    'Laravel ConnectionException' => [fn () => fn (Request $request) => throw new LaravelConnectionException('failed: '.$request->body())],
    'any other throwable' => [fn () => fn (Request $request) => throw new RuntimeException('failed: '.$request->body())],
]);

it('maps a response Laravel throws itself the same way', function (): void {
    // A send that throws Laravel's RequestException directly, whose message quotes
    // the response body.
    Http::fake(['*' => fn () => throw new RequestException(new Response(
        new Psr7Response(409, ['Content-Type' => 'application/json'], (string) json_encode(managedLeakEcho('managed_conflict'))),
    ))]);

    $e = managedLeakThrown('applyManagedRelay');

    managedLeakAssertClean($e);

    expect($e)->toBeInstanceOf(ConflictException::class)
        ->and($e->getPrevious())->toBeNull()
        ->and($e->getMessage())->toBe('The Tmesis node answered 409 (managed_conflict).');
});

it('keeps a secret passed as the relay id out of the trace', function (string $operation, bool $useFake): void {
    if ($useFake) {
        Tmesis::fake();
    }

    $relays = Tmesis::node()->relays();
    $intent = ['show-1', 'sess-1', SessionEpoch::fromInt(3), '2026-08', KeyEpoch::fromInt(7), 2, 1, MANAGED_LEAK_URL];

    try {
        match ($operation) {
            'applyManagedRelay' => $relays->applyManagedRelay(MANAGED_LEAK_BAD_MID, ManagedApply::make(...$intent)),
            'getManagedRelay' => $relays->getManagedRelay(MANAGED_LEAK_BAD_MID),
            'retireManagedRelay' => $relays->retireManagedRelay(MANAGED_LEAK_BAD_MID),
            'resumeManagedRelay' => $relays->resumeManagedRelay(MANAGED_LEAK_BAD_MID, ManagedResume::make(...$intent, holdGeneration: 4)),
            default => throw new RuntimeException("No operation [{$operation}]."),
        };
        $this->fail('Expected an exception.');
    } catch (InvalidConfigurationException $e) {
        $trace = (string) json_encode($e->getTrace(), JSON_PARTIAL_OUTPUT_ON_ERROR);

        expect($trace)->not->toContain(MANAGED_LEAK_NEEDLE)
            ->and((string) $e)->not->toContain(MANAGED_LEAK_NEEDLE);

        foreach (managedLeakDumps($e) as $how => $dump) {
            foreach (MANAGED_LEAK_SECRETS as $secret) {
                expect(str_contains($dump, $secret))->toBeFalse("The {$how} dump carries {$secret}.");
            }
        }
    }
})->with(MANAGED_LEAK_OPERATIONS)->with(['real' => false, 'fake' => true]);

it('keeps node secrets out of the trace when the node url or token is blank', function (string $operation, string $blankKey): void {
    config()->set('tmesis.nodes.'.TestCase::NODE.'.webhook_secret', MANAGED_LEAK_WEBHOOK_SECRET);
    config()->set('tmesis.nodes.'.TestCase::NODE.'.hook_secret', MANAGED_LEAK_HOOK_SECRET);
    config()->set('tmesis.nodes.'.TestCase::NODE.'.keyterms_hook_secret', MANAGED_LEAK_KEYTERMS_SECRET);
    config()->set('tmesis.nodes.'.TestCase::NODE.'.'.$blankKey, '');
    Http::fake();

    $e = managedLeakThrown($operation);

    managedLeakAssertClean($e);

    expect($e)->toBeInstanceOf(InvalidConfigurationException::class)
        ->and($e->getPrevious())->toBeNull()
        ->and($e->getMessage())->toBe('The config key [tmesis.nodes.'.TestCase::NODE.'.'.$blankKey.'] is required and is not set.');

    expect(array_column(managedLeakFrames($e), 'class'))->toContain(NodeRegistry::class);

    foreach (managedLeakFrames($e) as $frame) {
        foreach ($frame['args'] ?? [] as $argument) {
            expect($argument instanceof NodeConfig)->toBeFalse();
        }
    }

    Http::assertNothingSent();
})->with(MANAGED_LEAK_OPERATIONS)->with(['blank url' => 'url', 'blank token' => 'token']);

it('keeps a refused verify value out of the trace', function (string $operation): void {
    config()->set('tmesis.http.verify', [MANAGED_LEAK_TOKEN]);
    Http::fake();

    try {
        $operation === 'listRelays' ? Tmesis::node()->relays()->listRelays('show-1') : managedLeakCall($operation);
        $this->fail('Expected an exception.');
    } catch (InvalidConfigurationException $e) {
        managedLeakAssertClean($e, $operation === 'listRelays' ? 'show-1' : MANAGED_LEAK_MID);

        expect($e->getMessage())->toBe('The config key [tmesis.http.verify] is invalid: must be true, false, or an absolute path to a CA bundle.');
    }

    Http::assertNothingSent();
})->with(['listRelays', 'getManagedRelay']);

it('redacts unparseable relay urls to an RFC 3986 scheme prefix only', function (string $url, string $expected): void {
    expect(RelayUrl::redact($url))->toBe($expected);
})->with([
    'single slash with fallback url in query' => ['rtmps:/zq7app/zq7key?fallback=rtmps://backup.example.com', ''],
    'userinfo with next url in query' => ['zq7user:zq7pass@host.example.com/path?next=https://other.example.com', ''],
    'scheme only' => ['srt://', 'srt://'],
    'scheme with plus' => ['srt+tls://', 'srt+tls://'],
    'scheme with dash and dot' => ['rtmp-1.0://', 'rtmp-1.0://'],
    'leading digit is not a scheme' => ['123://', ''],
    'empty scheme' => ['://', ''],
]);

it('logs nothing on apply or resume, success or failure', function (string $operation): void {
    Log::spy();

    Http::fake(['*' => Http::sequence()
        ->push(['id' => MANAGED_LEAK_MID])
        ->push(managedLeakEcho('validation_failed'), 422)
        ->pushFailedConnection(MANAGED_LEAK_URL)]);

    expect(managedLeakCall($operation)->id())->toBe(MANAGED_LEAK_MID);
    managedLeakThrown($operation);
    managedLeakThrown($operation);

    foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log', 'write', 'channel', 'stack', 'build', 'driver', 'withContext', 'shareContext'] as $method) {
        Log::shouldNotHaveReceived($method);
    }
})->with(['applyManagedRelay', 'resumeManagedRelay']);

it('refuses cleartext to a remote host in production, sending nothing and naming no secret', function (string $operation): void {
    $this->app['env'] = 'production';
    config()->set('tmesis.nodes.'.TestCase::NODE.'.url', 'http://10.0.0.9:7000');
    Http::fake();

    $e = managedLeakThrown($operation);

    managedLeakAssertClean($e);
    expect($e)->toBeInstanceOf(InsecureTransportException::class)
        ->and($e->node())->toBe(TestCase::NODE);
    Http::assertNothingSent();
})->with(MANAGED_LEAK_OPERATIONS);

it('marks every parameter that receives a request or error body as sensitive', function (string $class, string $method, string $parameter): void {
    $found = array_values(array_filter(
        (new ReflectionMethod($class, $method))->getParameters(),
        fn (ReflectionParameter $candidate): bool => $candidate->getName() === $parameter,
    ));

    expect($found)->toHaveCount(1)
        ->and($found[0]->getAttributes(SensitiveParameter::class))->toHaveCount(1);
})->with([
    [Transport::class, 'post', 'body'],
    [Transport::class, 'put', 'body'],
    [Transport::class, 'patch', 'body'],
    [Transport::class, 'sendJson', 'body'],
    [Transport::class, 'send', 'send'],
    [ErrorMap::class, 'toException', 'body'],
    [ErrorMap::class, 'toException', 'headers'],
    [Relays::class, 'guardManagedRelayId', 'mid'],
    [Relays::class, 'applyManagedRelay', 'mid'],
    [Relays::class, 'getManagedRelay', 'mid'],
    [Relays::class, 'retireManagedRelay', 'mid'],
    [Relays::class, 'resumeManagedRelay', 'mid'],
    [FakeRelaysResource::class, 'applyManagedRelay', 'mid'],
    [FakeRelaysResource::class, 'getManagedRelay', 'mid'],
    [FakeRelaysResource::class, 'retireManagedRelay', 'mid'],
    [FakeRelaysResource::class, 'resumeManagedRelay', 'mid'],
    [Transport::class, 'resolveVerify', 'configured'],
    [Transport::class, 'answeredOrUnreachable', 'e'],
    [Transport::class, 'safeFieldsOf', 'body'],
    [ManagedApply::class, 'make', 'destination'],
    [ManagedApply::class, 'isManagedUrl', 'url'],
    [ManagedApply::class, 'isManagedAuthority', 'authority'],
    [ManagedApply::class, 'isManagedPath', 'path'],
    [ManagedResume::class, 'make', 'destination'],
    [ManagedRelayRecord::class, 'fromArray', 'data'],
    [RelayUrl::class, 'redact', 'url'],
    [FakeTmesis::class, 'appliedManagedRelay', 'mid'],
    [FakeTmesis::class, 'managedRelay', 'mid'],
    [FakeTmesis::class, 'retiredManagedRelay', 'mid'],
    [FakeTmesis::class, 'resumedManagedRelay', 'mid'],
    [FakeTmesis::class, 'managedGrant', 'mid'],
    [FakeTmesis::class, 'changeManagedRelay', 'mid'],
    [FakeTmesis::class, 'managedDigests', 'body'],
]);

it('leaves every other call as it was', function (): void {
    Http::fake(['*' => Http::response(errorBody('not_found', 'no such stream '.MANAGED_LEAK_NEEDLE), 404)]);

    expect(fn () => Tmesis::node()->relays()->listRelays('show-1'))
        ->toThrow(TmesisException::class, 'no such stream '.MANAGED_LEAK_NEEDLE);
});

it('leaves a connection failure on every other call as it was', function (): void {
    Http::fake(['*' => Http::failedConnection('cURL error 7: '.MANAGED_LEAK_NEEDLE)]);

    try {
        Tmesis::node()->relays()->listRelays('show-1');
        $this->fail('Expected an exception.');
    } catch (ConnectionException $e) {
        expect($e->getMessage())->toBe('Could not reach the Tmesis node ['.TestCase::NODE.']: cURL error 7: '.MANAGED_LEAK_NEEDLE)
            ->and($e->getPrevious())->toBeInstanceOf(LaravelConnectionException::class);
    }
});
