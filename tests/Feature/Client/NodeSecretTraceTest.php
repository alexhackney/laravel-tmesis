<?php

declare(strict_types=1);

use AlexHackney\Tmesis\Client\NodeRegistry;
use AlexHackney\Tmesis\Client\NodeResolver;
use AlexHackney\Tmesis\Data\Artifacts\AuthorizationBundle;
use AlexHackney\Tmesis\Data\Artifacts\AuthorizationRequest;
use AlexHackney\Tmesis\Data\Artifacts\SignedRequest;
use AlexHackney\Tmesis\Data\Jobs\EditSpec;
use AlexHackney\Tmesis\Data\Jobs\JobSource;
use AlexHackney\Tmesis\Data\Jobs\JobTarget;
use AlexHackney\Tmesis\Data\Jobs\MediaEditRequest;
use AlexHackney\Tmesis\Data\Jobs\Spec;
use AlexHackney\Tmesis\Data\Node\NodeConfig;
use AlexHackney\Tmesis\Data\Relays\RelayInput;
use AlexHackney\Tmesis\Data\Relays\RelayPatch;
use AlexHackney\Tmesis\Data\Streams\StreamSpec;
use AlexHackney\Tmesis\Exceptions\InsecureTransportException;
use AlexHackney\Tmesis\Exceptions\InvalidConfigurationException;
use AlexHackney\Tmesis\Exceptions\NodeResolverException;
use AlexHackney\Tmesis\Facades\Tmesis;
use AlexHackney\Tmesis\Keys\StreamKey;
use AlexHackney\Tmesis\Keys\StreamKeyMinter;
use AlexHackney\Tmesis\Resources\Artifacts;
use AlexHackney\Tmesis\Resources\JobArtifacts;
use AlexHackney\Tmesis\Resources\Relays;
use AlexHackney\Tmesis\Resources\Streams;
use AlexHackney\Tmesis\Resources\TranscodeJobs;
use AlexHackney\Tmesis\Testing\ArrayNodeResolver;
use AlexHackney\Tmesis\Tests\Doubles\TransferNode;
use AlexHackney\Tmesis\Tests\TestCase;
use AlexHackney\Tmesis\Transfers\TransferAuthorizationNeed;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Http;

// Every host and secret below is made up. "qv9" marks each secret, so one needle finds
// any that escaped. The values stay up here, away from the calls, because dataset values
// and the source lines around a frame can both show in a trace.

const NODE_TRACE_MARKER = 'qv9';

const NODE_TRACE_TOKEN = 'qv9token';

const NODE_TRACE_WEBHOOK_SECRET = 'qv9webhook';

const NODE_TRACE_HOOK_SECRET = 'qv9hook';

const NODE_TRACE_KEYTERMS_SECRET = 'qv9keyterms';

const NODE_TRACE_KEY_SECRET = 'qv9signing';

const NODE_TRACE_OLD_SECRET = 'qv9retired';

// A publish key's MAC must be hex, so it has a marker of its own.
const NODE_TRACE_MAC_MARKER = 'feedface';

const NODE_TRACE_PUBLISH_KEY = 'show-1.7.feedfacefeedfacefeedfacefeedfacefeedfacefeedfacefeedfacefeedface';

const NODE_TRACE_DESTINATION = 'rtmps://live.example.com/app/qv9destination';

const NODE_TRACE_CALLBACK = 'https://app.example.com/hooks?token=qv9callback';

const NODE_TRACE_SOURCE_URL = 'https://storage.example.com/uploads/in.mov?signature=qv9source';

const NODE_TRACE_SIGNED_URL = 'https://storage.example.com/bucket/init.mp4?signature=qv9signed';

const NODE_TRACE_SIGNED_HEADER = 'qv9header';

const NODE_TRACE_RESOLVED = 'resolved-edge-01';

const NODE_TRACE_RESOLVER_KEY = 'services.node_store.dsn';

/**
 * A resolver that holds a node's secrets and fails on every lookup.
 */
class NodeTraceFailingResolver extends ArrayNodeResolver
{
    public function __construct(private readonly bool $configurationError)
    {
        parent::__construct([new NodeConfig(
            name: NODE_TRACE_RESOLVED,
            url: 'https://node.example.com',
            token: NODE_TRACE_TOKEN,
            webhookSecret: NODE_TRACE_WEBHOOK_SECRET,
        )]);
    }

    public function find(string $name): ?NodeConfig
    {
        $this->refuse();
    }

    public function all(): iterable
    {
        $this->refuse();
    }

    private function refuse(): never
    {
        if ($this->configurationError) {
            throw InvalidConfigurationException::missing(NODE_TRACE_RESOLVER_KEY);
        }

        throw new RuntimeException('The node store is down.');
    }
}

function nodeTraceSpec(): StreamSpec
{
    return StreamSpec::make()
        ->relays([RelayInput::make(NODE_TRACE_DESTINATION)])
        ->webhookUrl(NODE_TRACE_CALLBACK);
}

function nodeTraceThrown(Closure $call): Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e;
    }

    throw new RuntimeException('Nothing was thrown.');
}

/**
 * The frames whose class is the package's own, not the test harness's.
 *
 * @return list<array<string, mixed>>
 */
function nodeTraceFrames(Throwable $e): array
{
    return array_values(array_filter($e->getTrace(), fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'AlexHackney\\Tmesis\\')
        && ! str_starts_with($frame['class'] ?? '', 'AlexHackney\\Tmesis\\Tests\\')));
}

/**
 * Every string reachable from a value, private properties included, which is what a
 * reporter that casts to an array or uses VarDumper can show. The application, its
 * config, closures and exceptions are not entered.
 *
 * @param  array<int, true>  $seen
 * @return list<string>
 */
function nodeTraceStrings(mixed $value, array &$seen = []): array
{
    if (is_string($value)) {
        return [$value];
    }

    if (is_object($value)) {
        if ($value instanceof Container || $value instanceof Repository || $value instanceof Closure || $value instanceof Throwable
            || isset($seen[spl_object_id($value)])) {
            return [];
        }

        $seen[spl_object_id($value)] = true;
        $value = (array) $value;
    }

    if (! is_array($value)) {
        return [];
    }

    $strings = [];

    foreach ($value as $key => $item) {
        array_push($strings, (string) $key, ...nodeTraceStrings($item, $seen));
    }

    return $strings;
}

/**
 * The witness is a harmless string the failing path passes as an argument: finding it
 * proves the walk reads arguments, so the absences are not those of an empty trace.
 *
 * @param  list<string>  $needles
 */
function nodeTraceAssertClean(Throwable $e, ?string $witness, array $needles = [NODE_TRACE_MARKER]): void
{
    $strings = nodeTraceStrings(array_column(nodeTraceFrames($e), 'args'));

    if ($witness !== null) {
        expect(in_array($witness, $strings, true))->toBeTrue("No package frame holds the witness {$witness}.");
    }

    $everyFrame = (string) json_encode($e->getTrace(), JSON_PARTIAL_OUTPUT_ON_ERROR);
    $packageFrames = implode("\n", $strings);

    foreach ($needles as $needle) {
        expect(str_contains($everyFrame, $needle))->toBeFalse("The trace JSON carries {$needle}.")
            ->and(str_contains($packageFrames, $needle))->toBeFalse("A package frame argument carries {$needle}.");
    }
}

function nodeTraceKey(string $field): string
{
    return 'tmesis.nodes.'.TestCase::NODE.'.'.$field;
}

/**
 * @return list<string>
 */
function nodeTraceTypeNames(?ReflectionType $type): array
{
    if ($type instanceof ReflectionNamedType) {
        return [$type->getName()];
    }

    if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
        return array_merge(...array_map(nodeTraceTypeNames(...), $type->getTypes()));
    }

    return [];
}

beforeEach(function (): void {
    // The trace assertions are empty ones when PHP drops the arguments.
    ini_set('zend.exception_ignore_args', '0');

    config()->set('tmesis.nodes.'.TestCase::NODE, [
        'url' => 'https://node.example.com',
        'token' => NODE_TRACE_TOKEN,
        'webhook_secret' => NODE_TRACE_WEBHOOK_SECRET,
        'hook_secret' => NODE_TRACE_HOOK_SECRET,
        'keyterms_hook_secret' => NODE_TRACE_KEYTERMS_SECRET,
    ]);

    Http::fake();
});

it('keeps the node out of the trace of a call that finds its token blank', function (): void {
    config()->set(nodeTraceKey('token'), '');

    $e = nodeTraceThrown(fn () => Tmesis::node()->relays()->listRelays('show-1'));

    expect($e)->toBeInstanceOf(InvalidConfigurationException::class)
        ->and($e->getMessage())->toBe('The config key ['.nodeTraceKey('token').'] is required and is not set.');

    nodeTraceAssertClean($e, nodeTraceKey('token'));
    Http::assertNothingSent();
});

it('keeps the node out of the trace of a health read with a blank url', function (): void {
    config()->set(nodeTraceKey('url'), '');

    $e = nodeTraceThrown(fn () => Tmesis::node()->getHealth());

    expect($e)->toBeInstanceOf(InvalidConfigurationException::class)
        ->and($e->getMessage())->toBe('The config key ['.nodeTraceKey('url').'] is required and is not set.');

    nodeTraceAssertClean($e, nodeTraceKey('url'));
});

it('keeps the node out of the trace of each registry accessor', function (string $method, array $blank, string $named, bool $byName): void {
    foreach ($blank as $field) {
        config()->set(nodeTraceKey($field), '');
    }

    $registry = app(NodeRegistry::class);
    $node = $byName ? TestCase::NODE : $registry->get(TestCase::NODE);

    $e = nodeTraceThrown(fn () => $registry->{$method}($node));

    expect($e)->toBeInstanceOf(InvalidConfigurationException::class)
        ->and($e->getMessage())->toBe('The config key ['.nodeTraceKey($named).'] is required and is not set.');

    nodeTraceAssertClean($e, nodeTraceKey($named));
})->with([
    'url' => ['url', ['url'], 'url'],
    'token' => ['token', ['token'], 'token'],
    'webhookSecret' => ['webhookSecret', ['webhook_secret'], 'webhook_secret'],
    'hookSecret' => ['hookSecret', ['hook_secret', 'webhook_secret'], 'webhook_secret'],
    'keytermsHookSecret' => ['keytermsHookSecret', ['keyterms_hook_secret', 'webhook_secret'], 'webhook_secret'],
])->with(['by name' => true, 'by NodeConfig' => false]);

it('keeps the node out of the trace of a refused cleartext call', function (): void {
    $this->app['env'] = 'production';
    config()->set(nodeTraceKey('url'), 'http://node.example.com');

    $e = nodeTraceThrown(fn () => Tmesis::node()->relays()->listRelays('show-1'));

    expect($e)->toBeInstanceOf(InsecureTransportException::class);

    nodeTraceAssertClean($e, TestCase::NODE);
    Http::assertNothingSent();
});

it('keeps the resolver out of the trace of its own configuration error', function (Closure $lookup): void {
    app()->instance(NodeResolver::class, new NodeTraceFailingResolver(configurationError: true));

    $e = nodeTraceThrown(fn () => $lookup(app(NodeRegistry::class)));

    expect($e)->toBeInstanceOf(InvalidConfigurationException::class)
        ->and($e->getMessage())->toBe('The config key ['.NODE_TRACE_RESOLVER_KEY.'] is required and is not set.');

    nodeTraceAssertClean($e, NODE_TRACE_RESOLVER_KEY);
})->with([
    'get' => [fn (NodeRegistry $registry) => $registry->get(NODE_TRACE_RESOLVED)],
    'has' => [fn (NodeRegistry $registry) => $registry->has(NODE_TRACE_RESOLVED)],
    'names' => [fn (NodeRegistry $registry) => $registry->names()],
    'default' => [function (NodeRegistry $registry) {
        config()->set('tmesis.default', NODE_TRACE_RESOLVED);

        return $registry->default();
    }],
]);

it('keeps the resolver out of the trace when a lookup by name fails', function (Closure $lookup): void {
    app()->instance(NodeResolver::class, new NodeTraceFailingResolver(configurationError: false));

    $e = nodeTraceThrown(fn () => $lookup(app(NodeRegistry::class)));

    expect($e)->toBeInstanceOf(NodeResolverException::class)
        ->and($e->getMessage())->toBe('The node resolver ['.NodeTraceFailingResolver::class.'] failed finding node ['.NODE_TRACE_RESOLVED.']: RuntimeException.')
        ->and($e->getPrevious())->toBeInstanceOf(RuntimeException::class);

    nodeTraceAssertClean($e, NodeTraceFailingResolver::class);
    nodeTraceAssertClean($e->getPrevious(), NODE_TRACE_RESOLVED);
})->with([
    'get' => [fn (NodeRegistry $registry) => $registry->get(NODE_TRACE_RESOLVED)],
    'has' => [fn (NodeRegistry $registry) => $registry->has(NODE_TRACE_RESOLVED)],
    'default' => [function (NodeRegistry $registry) {
        config()->set('tmesis.default', NODE_TRACE_RESOLVED);

        return $registry->default();
    }],
]);

it('keeps the resolver out of the trace when listing its nodes fails', function (): void {
    app()->instance(NodeResolver::class, new NodeTraceFailingResolver(configurationError: false));

    $e = nodeTraceThrown(fn () => app(NodeRegistry::class)->names());

    expect($e)->toBeInstanceOf(NodeResolverException::class)
        ->and($e->getMessage())->toBe('The node resolver ['.NodeTraceFailingResolver::class.'] failed listing its nodes: RuntimeException.')
        ->and($e->getPrevious())->toBeInstanceOf(RuntimeException::class);

    nodeTraceAssertClean($e, NodeTraceFailingResolver::class);

    // No string is passed on the way to the thrown exception, so the witness is that
    // the frame records its one argument at all.
    $previous = $e->getPrevious();
    $frames = array_values(array_filter(
        nodeTraceFrames($previous),
        fn (array $frame): bool => $frame['class'] === NodeRegistry::class && $frame['function'] === 'all',
    ));

    expect($frames)->toHaveCount(1)
        ->and($frames[0]['args'])->toHaveCount(1);

    nodeTraceAssertClean($previous, null);

    expect($frames[0]['args'][0])->toBeInstanceOf(SensitiveParameterValue::class);
});

it('keeps a key secret set to a list out of the trace', function (): void {
    config()->set('tmesis.keys.secret', [NODE_TRACE_KEY_SECRET]);

    $e = nodeTraceThrown(fn () => app(NodeRegistry::class)->keySecret());

    expect($e)->toBeInstanceOf(InvalidConfigurationException::class)
        ->and($e->getMessage())->toBe('The config key [tmesis.keys.secret] is required and is not set.');

    nodeTraceAssertClean($e, 'tmesis.keys.secret');
});

it('keeps the presented key and the old secrets out of the trace of a verification', function (Closure $verification): void {
    config()->set('tmesis.keys.secret', '');

    $e = nodeTraceThrown(fn () => $verification(app(StreamKeyMinter::class)));

    expect($e)->toBeInstanceOf(InvalidConfigurationException::class)
        ->and($e->getMessage())->toBe('The config key [tmesis.keys.secret] is required and is not set.');

    nodeTraceAssertClean($e, 'tmesis.keys.secret', [NODE_TRACE_MARKER, NODE_TRACE_MAC_MARKER]);
})->with([
    'verify a string' => [fn (StreamKeyMinter $minter) => $minter->verify(NODE_TRACE_PUBLISH_KEY)],
    'verify a parsed key' => [fn (StreamKeyMinter $minter) => $minter->verify(StreamKey::parse(NODE_TRACE_PUBLISH_KEY))],
    'verifyAgainstAny a string' => [fn (StreamKeyMinter $minter) => $minter->verifyAgainstAny(NODE_TRACE_PUBLISH_KEY)],
    'verifyAgainstAny a parsed key' => [fn (StreamKeyMinter $minter) => $minter->verifyAgainstAny(StreamKey::parse(NODE_TRACE_PUBLISH_KEY))],
    'verifyAgainstAny with old secrets' => [fn (StreamKeyMinter $minter) => $minter->verifyAgainstAny(NODE_TRACE_PUBLISH_KEY, [NODE_TRACE_OLD_SECRET])],
]);

it('keeps a relay destination out of the trace', function (Closure $write): void {
    config()->set(nodeTraceKey('url'), '');

    $e = nodeTraceThrown(fn () => $write(Tmesis::node()->relays()));

    expect($e)->toBeInstanceOf(InvalidConfigurationException::class)
        ->and($e->getMessage())->toBe('The config key ['.nodeTraceKey('url').'] is required and is not set.');

    nodeTraceAssertClean($e, nodeTraceKey('url'));
    Http::assertNothingSent();
})->with([
    'createRelay' => [fn (Relays $relays) => $relays->createRelay('show-1', RelayInput::make(NODE_TRACE_DESTINATION))],
    'updateRelay' => [fn (Relays $relays) => $relays->updateRelay('show-1', 'relay-1', RelayPatch::make(url: NODE_TRACE_DESTINATION))],
]);

it('keeps a signed transfer request out of the trace', function (): void {
    config()->set(nodeTraceKey('url'), '');

    $e = nodeTraceThrown(fn () => Tmesis::node()->artifacts()->supplyTransferAuthorization(
        'show-1',
        'generation-1',
        'object-1',
        AuthorizationRequest::make(1, str_repeat('a', 64), 'target-1', 'show-1/init.mp4', 2, null, AuthorizationBundle::make(
            put: SignedRequest::make('PUT', NODE_TRACE_SIGNED_URL, ['x-signed-token' => NODE_TRACE_SIGNED_HEADER], '2030-01-01T00:00:00Z'),
        )),
    ));

    expect($e)->toBeInstanceOf(InvalidConfigurationException::class)
        ->and($e->getMessage())->toBe('The config key ['.nodeTraceKey('url').'] is required and is not set.');

    nodeTraceAssertClean($e, nodeTraceKey('url'));
    Http::assertNothingSent();
});

it('keeps a stream spec out of the trace', function (Closure $write): void {
    config()->set(nodeTraceKey('url'), '');

    $e = nodeTraceThrown(fn () => $write(Tmesis::node()->streams()));

    expect($e)->toBeInstanceOf(InvalidConfigurationException::class)
        ->and($e->getMessage())->toBe('The config key ['.nodeTraceKey('url').'] is required and is not set.');

    nodeTraceAssertClean($e, nodeTraceKey('url'));
    Http::assertNothingSent();
})->with([
    'createStream' => [fn (Streams $streams) => $streams->createStream('show-1', nodeTraceSpec())],
    'createStreamWithOutcome' => [fn (Streams $streams) => $streams->createStreamWithOutcome('show-1', nodeTraceSpec())],
    'updateStream' => [fn (Streams $streams) => $streams->updateStream('show-1', nodeTraceSpec())],
]);

it('keeps a job request out of the trace', function (Closure $write): void {
    config()->set(nodeTraceKey('url'), '');

    $e = nodeTraceThrown(fn () => $write(Tmesis::node()->transcodeJobs()));

    expect($e)->toBeInstanceOf(InvalidConfigurationException::class)
        ->and($e->getMessage())->toBe('The config key ['.nodeTraceKey('url').'] is required and is not set.');

    nodeTraceAssertClean($e, nodeTraceKey('url'));
    Http::assertNothingSent();
})->with([
    'createTranscodeJob' => [fn (TranscodeJobs $jobs) => $jobs->createTranscodeJob(
        Spec::make(JobSource::url(NODE_TRACE_SOURCE_URL), 'job-1')
            ->ladder('vod')
            ->target(JobTarget::mp4('media', 'videos/1'))
            ->callbackUrl(NODE_TRACE_CALLBACK),
    )],
    'createMediaEdit' => [fn (TranscodeJobs $jobs) => $jobs->createMediaEdit(
        MediaEditRequest::make(JobSource::url(NODE_TRACE_SOURCE_URL), EditSpec::make()->trim(1.0, 2.0), JobTarget::mediaEdit('clips', 'clips/1.mp4'), 'clip-1')
            ->callbackUrl(NODE_TRACE_CALLBACK),
    )],
]);

it('marks every resource parameter that takes a request holding a credential', function (): void {
    $carriers = [RelayInput::class, RelayPatch::class, StreamSpec::class, Spec::class, MediaEditRequest::class];
    $found = [];
    $unmarked = [];

    foreach (glob(dirname(__DIR__, 3).'/src/Resources/*.php') ?: [] as $file) {
        $class = new ReflectionClass('AlexHackney\\Tmesis\\Resources\\'.basename($file, '.php'));

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic()) {
                continue;
            }

            foreach ($method->getParameters() as $parameter) {
                $type = $parameter->getType();
                $names = array_map(
                    static fn (ReflectionNamedType $one): string => $one->getName(),
                    $type instanceof ReflectionUnionType ? $type->getTypes() : array_filter([$type]),
                );

                if (array_intersect($names, $carriers) === []) {
                    continue;
                }

                $found[] = $method->getName();

                if ($parameter->getAttributes(SensitiveParameter::class) === []) {
                    $unmarked[] = $class->getShortName().'::'.$method->getName().'($'.$parameter->getName().')';
                }
            }
        }
    }

    expect($found)->toContain('createRelay', 'updateRelay', 'createStream', 'createStreamWithOutcome', 'updateStream', 'createTranscodeJob', 'createMediaEdit')
        ->and($unmarked)->toBe([]);
});

it('marks every registry parameter that can carry a node or a resolver', function (): void {
    $found = [];
    $unmarked = [];

    foreach ((new ReflectionClass(NodeRegistry::class))->getMethods() as $method) {
        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            $names = array_map(
                static fn (ReflectionNamedType $one): string => $one->getName(),
                $type instanceof ReflectionUnionType ? $type->getTypes() : array_filter([$type]),
            );

            if (array_intersect($names, [NodeConfig::class, NodeResolver::class]) === []) {
                continue;
            }

            $found[] = $method->getName();

            if ($parameter->getAttributes(SensitiveParameter::class) === []) {
                $unmarked[] = $method->getName().'($'.$parameter->getName().')';
            }
        }
    }

    expect($found)->toContain('url', 'token', 'webhookSecret', 'hookSecret', 'keytermsHookSecret', 'find', 'all')
        ->and($unmarked)->toBe([]);
});

it('keeps the node out of the trace when resolving a stream transfer authorization need', function (): void {
    config()->set(nodeTraceKey('url'), '');
    $event = TransferNode::put()->toEvent();

    $e = nodeTraceThrown(fn () => TransferAuthorizationNeed::resolve(
        Tmesis::node()->artifacts(),
        $event,
        TestCase::NODE,
    ));

    expect($e)->toBeInstanceOf(InvalidConfigurationException::class)
        ->and($e->getMessage())->toBe('The config key ['.nodeTraceKey('url').'] is required and is not set.');

    nodeTraceAssertClean($e, nodeTraceKey('url'));
    Http::assertNothingSent();
});

it('keeps the node out of the trace when resolving a job transfer authorization need', function (): void {
    config()->set(nodeTraceKey('url'), '');
    $event = TransferNode::put()->asJobGeneration()->toEvent();

    $e = nodeTraceThrown(fn () => TransferAuthorizationNeed::resolve(
        Tmesis::node()->jobArtifacts(),
        $event,
        TestCase::NODE,
    ));

    expect($e)->toBeInstanceOf(InvalidConfigurationException::class)
        ->and($e->getMessage())->toBe('The config key ['.nodeTraceKey('url').'] is required and is not set.');

    nodeTraceAssertClean($e, nodeTraceKey('url'));
    Http::assertNothingSent();
});

it('marks every parameter in src typed with Artifacts or JobArtifacts and keeps them out of constructors', function (): void {
    $carriers = [Artifacts::class, JobArtifacts::class];
    $root = dirname(__DIR__, 3).'/src';
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
    $classes = 0;
    $found = [];
    $constructors = [];
    $unmarked = [];

    /** @var SplFileInfo $file */
    foreach ($iterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $relative = substr($file->getPathname(), strlen($root) + 1, -4);
        $class = new ReflectionClass('AlexHackney\\Tmesis\\'.str_replace(['/', '\\'], '\\', $relative));
        $classes++;

        foreach ($class->getMethods() as $method) {
            if ($method->getDeclaringClass()->getName() !== $class->getName()) {
                continue;
            }

            foreach ($method->getParameters() as $parameter) {
                if (array_intersect(nodeTraceTypeNames($parameter->getType()), $carriers) === []) {
                    continue;
                }

                $label = $class->getShortName().'::'.$method->getName().'($'.$parameter->getName().')';
                $found[] = $label;

                if ($method->isConstructor()) {
                    $constructors[] = $label;
                }

                if ($parameter->getAttributes(SensitiveParameter::class) === []) {
                    $unmarked[] = $label;
                }
            }
        }
    }

    expect($classes)->toBeGreaterThan(0)
        ->and($found)->toContain(
            'TransferAuthorizationNeed::resolve($artifacts)',
            'TransferAuthorizationNeed::findObject($artifacts)',
            'TransferAuthorizationNeed::owner($artifacts)',
        )
        ->and($constructors)->toBe([])
        ->and($unmarked)->toBe([]);
});
