<?php

declare(strict_types=1);

use AlexHackney\Tmesis\Data\Relays\ManagedApply;
use AlexHackney\Tmesis\Data\Relays\ManagedRelayRecord;
use AlexHackney\Tmesis\Data\Relays\ManagedResume;
use AlexHackney\Tmesis\Exceptions\InvalidConfigurationException;
use AlexHackney\Tmesis\Exceptions\MalformedStreamKeyException;
use AlexHackney\Tmesis\Keys\KeyEpoch;
use AlexHackney\Tmesis\Keys\SessionEpoch;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

// Every host, app and key below is made up. "zq7" marks each part of a destination,
// so one needle finds any fragment of it that escaped.

const MANAGED_DTO_URL = 'rtmps://zq7host.example.com:1935/zq7app/zq7key';

const MANAGED_DTO_REDACTED = 'rtmps://zq7host.example.com:1935';

/**
 * @return array<string, array{0: string, 1: string}> row name to URL and redacted form
 */
function managedDtoAcceptedRows(): array
{
    return [
        'no port' => ['rtmps://zq7host.example.com/zq7app/zq7key', 'rtmps://zq7host.example.com'],
        'port 1' => ['rtmps://zq7host.example.com:1/zq7app/zq7key', 'rtmps://zq7host.example.com:1'],
        'port 65535' => ['rtmps://zq7host.example.com:65535/zq7app/zq7key', 'rtmps://zq7host.example.com:65535'],
        'port with a leading zero' => ['rtmps://zq7host.example.com:0443/zq7app/zq7key', 'rtmps://zq7host.example.com:443'],
        'ipv4 host' => ['rtmps://192.0.2.10/zq7app/zq7key', 'rtmps://192.0.2.10'],
        'single label host' => ['rtmps://zq7host/zq7app/zq7key', 'rtmps://zq7host'],
        'bracketed ipv6' => ['rtmps://[2001:db8::1]/zq7app/zq7key', 'rtmps://[2001:db8::1]'],
        'bracketed ipv6 with a port' => ['rtmps://[::1]:1935/zq7app/zq7key', 'rtmps://[::1]:1935'],
        'bracketed ipv4 mapped ipv6' => ['rtmps://[::ffff:192.0.2.10]/zq7app/zq7key', 'rtmps://[::ffff:192.0.2.10]'],
        'mixed case scheme' => ['RtMpS://zq7host.example.com/zq7app/zq7key', 'RtMpS://zq7host.example.com'],
        'three segments' => ['rtmps://zq7host.example.com/zq7app/zq7instance/zq7key', 'rtmps://zq7host.example.com'],
        'percent escapes inside a segment' => ['rtmps://zq7host.example.com/zq7app/zq7%20key%3F%23%25', 'rtmps://zq7host.example.com'],
        'escaped slash beside a second segment' => ['rtmps://zq7host.example.com/zq7app%2Fzq7/zq7key', 'rtmps://zq7host.example.com'],
        'escaped slash the node reads as a separator' => ['rtmps://zq7host.example.com/zq7app%2Fzq7key|', 'rtmps://zq7host.example.com'],
        'at sign and colon in the path' => ['rtmps://zq7host.example.com/zq7app/zq7@key:1', 'rtmps://zq7host.example.com'],
        'escaped non ascii host' => ['rtmps://zq7h%C3%B8st.example.com/zq7app/zq7key', 'rtmps://zq7h%C3%B8st.example.com'],
        'space in the path' => ['rtmps://zq7host.example.com/zq7app/zq7 key', 'rtmps://zq7host.example.com'],
        'trailing space' => ['rtmps://zq7host.example.com/zq7app/zq7key ', 'rtmps://zq7host.example.com'],
    ];
}

/**
 * The classes of TestManagedTargetRefusalMirrorsTheDialer, then control characters,
 * spaces in the host or before the scheme, and the other shapes the node's URL parser
 * refuses. A space inside the path is taken, as the node takes it.
 *
 * @return array<string, string>
 */
function managedDtoRefusedRows(): array
{
    $host = 'zq7host.example.com';
    $path = '/zq7app/zq7key';
    $base = 'rtmps://'.$host.$path;

    return [
        'unparseable escape' => 'rtmps://zq7host%zz'.$path,
        'opaque url' => 'rtmps:'.$host.$path,
        'no host' => 'rtmps://'.$path,
        'port without host' => 'rtmps://:443'.$path,
        'unbracketed ipv6 loopback' => 'rtmps://::1'.$path,
        'unbracketed ipv6 ending in digits' => 'rtmps://2001:db8::1'.$path,
        'ipv6 zone' => 'rtmps://[fe80::1%25en0]:1935'.$path,
        'bracketed non ipv6 host' => 'rtmps://['.$host.']'.$path,
        'url order precedes scheme' => 'rtmp://'.$path,
        'rtmp scheme' => 'rtmp://'.$host.$path,
        'srt scheme' => 'srt://'.$host.':8890'.$path,
        'no scheme' => $host.$path,
        'userinfo user and password' => 'rtmps://zq7user:zq7pass@'.$host.$path,
        'userinfo user only' => 'rtmps://zq7user@'.$host.$path,
        'empty userinfo' => 'rtmps://@'.$host.$path,
        'query string' => $base.'?token=zq7token',
        'force query trailing question mark' => $base.'?',
        'fragment' => $base.'#zq7fragment',
        'empty trailing fragment' => $base.'#',
        'empty port' => 'rtmps://'.$host.':'.$path,
        'empty port on ipv6' => 'rtmps://[::1]:'.$path,
        'port 0' => 'rtmps://'.$host.':0'.$path,
        'port 65536' => 'rtmps://'.$host.':65536'.$path,
        'port 99999' => 'rtmps://'.$host.':99999'.$path,
        'very long port' => 'rtmps://'.$host.':99999999999999999999'.$path,
        'port not a number' => 'rtmps://'.$host.':zq7'.$path,
        'signed port' => 'rtmps://'.$host.':+443'.$path,
        'empty path' => 'rtmps://'.$host,
        'root path' => 'rtmps://'.$host.'/',
        'app only, one segment' => 'rtmps://'.$host.'/zq7app',
        'trailing slash' => $base.'/',
        'empty middle segment' => 'rtmps://'.$host.'/zq7app//zq7key',
        'leading double slash path' => 'rtmps://'.$host.'/'.$path,
        'escaped slash in single segment' => 'rtmps://'.$host.'/zq7app%2Fzq7key',
        'empty segment once the node re-escapes' => 'rtmps://'.$host.'/zq7app%2F%2Fzq7key|/zq7',
        'malformed escape in the path' => 'rtmps://'.$host.'/zq7app/zq7%zz',
        'truncated escape in the path' => $base.'%2',
        'unclosed bracket' => 'rtmps://[::1'.$path,
        'text after the bracket' => 'rtmps://[::1]zq7'.$path,
        'stray closing bracket' => 'rtmps://zq7host]'.$path,
        'ascii escape in the host' => 'rtmps://zq7host%41'.$path,
        'escaped percent in the host' => 'rtmps://zq7host%25'.$path,
        'backslash in the host' => 'rtmps://zq7host\\'.$path,
        'space in the host' => 'rtmps://zq7 host'.$path,
        'leading space' => ' '.$base,
        'newline in the path' => 'rtmps://'.$host.'/zq7app/zq7'."\n".'key',
        'trailing newline' => $base."\n",
        'carriage return in the host' => 'rtmps://zq7host'."\r".$path,
        'tab in the path' => $base."\t",
        'nul byte' => $base."\0",
        'unit separator' => $base."\x1f",
        'delete character' => $base."\x7f",
        'invalid utf-8' => $base."\xff",
    ];
}

/**
 * Built without the destination as an argument of any test frame, so that a refusal's
 * trace holds only what the source frames put there.
 */
function managedDtoThrown(Closure $build): Throwable
{
    try {
        $build();
    } catch (Throwable $e) {
        return $e;
    }

    throw new RuntimeException('Nothing was thrown.');
}

/**
 * @return array<string, string>
 */
function managedDtoDumps(object $value): array
{
    ob_start();
    var_dump($value);
    $varDump = (string) ob_get_clean();

    $dumper = new CliDumper;
    $dumper->setColors(false);

    return [
        'array cast' => var_export((array) $value, true),
        'var_export' => var_export($value, true),
        'var_dump' => $varDump,
        'print_r' => print_r($value, true),
        'json_encode' => (string) json_encode($value),
        'VarDumper' => (string) $dumper->dump((new VarCloner)->cloneVar($value), true),
    ];
}

function managedDtoApply(
    string $stream = 'show-1',
    string $sessionId = 'sess-1',
    int $epoch = 3,
    string $kid = '2026-08',
    int $keyEpoch = 7,
    int $revision = 2,
    int $predecessor = 1,
): ManagedApply {
    return ManagedApply::make($stream, $sessionId, SessionEpoch::fromInt($epoch), $kid, KeyEpoch::fromInt($keyEpoch), $revision, $predecessor, MANAGED_DTO_URL);
}

function managedDtoResume(int $holdGeneration = 4): ManagedResume
{
    return ManagedResume::make('show-1', 'sess-1', SessionEpoch::fromInt(3), '2026-08', KeyEpoch::fromInt(7), 2, 1, MANAGED_DTO_URL, $holdGeneration);
}

/**
 * @return array<string, mixed>
 */
function managedDtoComponent(string $name): array
{
    $document = json_decode(
        (string) file_get_contents(__DIR__.'/../../../Fixtures/contract/docs/contract/openapi.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    return $document['components']['schemas'][$name];
}

/**
 * @return array<string, mixed>
 */
function managedDtoRecord(): array
{
    return [
        'id' => 'mrelay.show-1.ingest',
        'stream' => 'show-1',
        'session_id' => 'sess-1',
        'epoch' => 3,
        'revision' => 2,
        'predecessor' => 1,
        'state' => 'stop_pending',
        'stop_code' => 'awaiting_exit',
        'stop_proof' => 'boot_boundary',
        'stop_proof_attempt' => 5,
        'crash_proof_unavailable' => true,
        'held' => true,
        'hold_generation' => 4,
        'dispatch_generation' => 6,
        'pipeline' => 'passthrough',
        'visible_state' => 'held',
        'fault_code' => 'remote_closed',
        'observed_sequence' => 9,
        'retired' => true,
        'retired_at' => '2026-08-28T19:13:01Z',
        'created_at' => '2026-08-28T19:12:01Z',
        'updated_at' => '2026-08-28T19:14:01Z',
    ];
}

beforeEach(function (): void {
    // The trace assertions are empty ones when PHP drops the arguments.
    ini_set('zend.exception_ignore_args', '0');
});

describe('ManagedApply and ManagedResume', function (): void {
    it('sends exactly the component members', function (): void {
        $apply = managedDtoApply()->toArray();
        $resume = managedDtoResume()->toArray();

        expect($apply)->toBe([
            'stream' => 'show-1',
            'session_id' => 'sess-1',
            'epoch' => 3,
            'kid' => '2026-08',
            'key_epoch' => 7,
            'revision' => 2,
            'predecessor' => 1,
            'destination' => MANAGED_DTO_URL,
        ])
            ->and($resume)->toBe([...$apply, 'hold_generation' => 4])
            ->and(array_keys($apply))->toEqualCanonicalizing(managedDtoComponent('ManagedApply')['required'])
            ->and(array_keys($apply))->toEqualCanonicalizing(array_keys(managedDtoComponent('ManagedApply')['properties']))
            ->and(array_keys($resume))->toEqualCanonicalizing(managedDtoComponent('ManagedResume')['required'])
            ->and(array_keys($resume))->toEqualCanonicalizing(array_keys(managedDtoComponent('ManagedResume')['properties']));
    });

    it('sends an explicit zero for key_epoch, predecessor and hold_generation', function (): void {
        $apply = managedDtoApply(keyEpoch: 0, predecessor: 0)->toArray();

        expect($apply['key_epoch'])->toBe(0)
            ->and($apply['predecessor'])->toBe(0)
            ->and(managedDtoResume(0)->toArray()['hold_generation'])->toBe(0)
            ->and(managedDtoApply(epoch: 1, revision: 1)->toArray())->toMatchArray(['epoch' => 1, 'revision' => 1]);
    });

    it('refuses a value outside its range with fixed text', function (Closure $build, string $key, string $why): void {
        $e = managedDtoThrown($build);

        expect($e)->toBeInstanceOf(InvalidConfigurationException::class)
            ->and($e->getMessage())->toBe("The config key [managed_relay.{$key}] is invalid: {$why}.");
    })->with([
        'epoch 0' => [fn () => managedDtoApply(epoch: 0), 'epoch', 'it must be greater than 0'],
        'revision 0' => [fn () => managedDtoApply(revision: 0), 'revision', 'it must be greater than 0'],
        'revision -1' => [fn () => managedDtoApply(revision: -1), 'revision', 'it must be greater than 0'],
        'predecessor -1' => [fn () => managedDtoApply(predecessor: -1), 'predecessor', 'it must not be negative'],
        'hold_generation -1' => [fn () => managedDtoResume(-1), 'hold_generation', 'it must not be negative'],
        'empty stream' => [fn () => managedDtoApply(stream: ''), 'stream', 'it must not be blank'],
        'blank stream' => [fn () => managedDtoApply(stream: '  '), 'stream', 'it must not be blank'],
        'blank session_id' => [fn () => managedDtoApply(sessionId: "\t"), 'session_id', 'it must not be blank'],
        'blank kid' => [fn () => managedDtoApply(kid: ''), 'kid', 'it must not be blank'],
    ]);

    it('cannot be given a negative key epoch or session epoch', function (): void {
        expect(fn () => managedDtoApply(keyEpoch: -1))->toThrow(MalformedStreamKeyException::class)
            ->and(fn () => managedDtoApply(epoch: -1))->toThrow(MalformedStreamKeyException::class);
    });

    it('takes a destination the node takes', function (string $row): void {
        [$url, $redacted] = managedDtoAcceptedRows()[$row];

        $apply = ManagedApply::make('show-1', 'sess-1', SessionEpoch::fromInt(1), 'k', KeyEpoch::fromInt(0), 1, 0, $url);
        $resume = ManagedResume::make('show-1', 'sess-1', SessionEpoch::fromInt(1), 'k', KeyEpoch::fromInt(0), 1, 0, $url, 1);

        expect($apply->toArray()['destination'])->toBe($url)
            ->and($resume->toArray()['destination'])->toBe($url)
            ->and($apply->redactedDestination())->toBe($redacted)
            ->and($resume->redactedDestination())->toBe($redacted)
            ->and($apply->toRedactedArray()['destination'])->toBe($redacted)
            ->and($resume->toRedactedArray()['destination'])->toBe($redacted);
    })->with(array_keys(managedDtoAcceptedRows()));

    it('refuses a destination outside the grammar without carrying any part of it', function (string $row): void {
        $url = managedDtoRefusedRows()[$row];

        expect($url)->toContain('zq7');

        $refusals = [
            managedDtoThrown(function () use ($url): void {
                ManagedApply::make('show-visible', 'sess-1', SessionEpoch::fromInt(1), 'k', KeyEpoch::fromInt(0), 1, 0, $url);
            }),
            managedDtoThrown(function () use ($url): void {
                ManagedResume::make('show-visible', 'sess-1', SessionEpoch::fromInt(1), 'k', KeyEpoch::fromInt(0), 1, 0, $url, 1);
            }),
        ];

        foreach ($refusals as $e) {
            $trace = (string) json_encode($e->getTrace());

            expect($e)->toBeInstanceOf(InvalidConfigurationException::class)
                ->and($e->getMessage())->toBe('The config key [managed_relay.destination] is invalid: it must be an rtmps:// URL with a valid host, a port from 1 to 65535 when written, at least two non-empty path segments, and no user information, query string, fragment or control character.')
                // The trace does render arguments, so the absence below means something.
                ->and($trace)->toContain('show-visible')
                ->and($trace)->not->toContain('zq7')
                ->and((string) $e)->not->toContain('zq7');
        }
    })->with(array_keys(managedDtoRefusedRows()));

    it('refuses an empty or blank destination', function (string $url): void {
        expect(fn () => ManagedApply::make('show-1', 'sess-1', SessionEpoch::fromInt(1), 'k', KeyEpoch::fromInt(0), 1, 0, $url))
            ->toThrow(InvalidConfigurationException::class, 'managed_relay.destination');
    })->with(['', '   ']);

    it('keeps the destination out of a refusal of another member', function (): void {
        $e = managedDtoThrown(fn () => managedDtoResume(-1));
        $other = managedDtoThrown(fn () => managedDtoApply(revision: 0));

        foreach ([$e, $other] as $thrown) {
            expect((string) json_encode($thrown->getTrace()))->not->toContain('zq7app')->not->toContain('zq7key')
                ->and((string) $thrown)->not->toContain('zq7');
        }
    });

    it('shows no dumper the destination', function (Closure $build): void {
        $dto = $build();
        $dumps = managedDtoDumps($dto);

        foreach ($dumps as $name => $dump) {
            expect($dump)->not->toContain('zq7app', $name)->not->toContain('zq7key', $name);
        }

        expect($dumps['var_dump'])->toContain(MANAGED_DTO_REDACTED)
            ->and($dumps['print_r'])->toContain(MANAGED_DTO_REDACTED)
            ->and($dumps['VarDumper'])->toContain(MANAGED_DTO_REDACTED)
            ->and($dto->__debugInfo())->toBe($dto->toRedactedArray())
            ->and((string) json_encode($dto->toRedactedArray()))->not->toContain('zq7key');
    })->with([
        'apply' => [fn () => managedDtoApply()],
        'resume' => [fn () => managedDtoResume()],
    ]);

    it('redacts the destination and keeps every other member', function (): void {
        $resume = managedDtoResume();

        expect($resume->toRedactedArray())->toBe([...$resume->toArray(), 'destination' => MANAGED_DTO_REDACTED])
            ->and(managedDtoApply()->toRedactedArray())->toBe([...managedDtoApply()->toArray(), 'destination' => MANAGED_DTO_REDACTED]);
    });

    it('cannot be serialized or turned into a string', function (): void {
        foreach ([managedDtoApply(), managedDtoResume()] as $dto) {
            expect(fn () => serialize($dto))->toThrow(Exception::class, 'SensitiveParameterValue')
                ->and(method_exists($dto, '__toString'))->toBeFalse()
                ->and(method_exists($dto, 'destination'))->toBeFalse();
        }
    });
});

describe('ManagedRelayRecord', function (): void {
    it('reads every required member through its own accessor', function (): void {
        $data = managedDtoRecord();
        $record = ManagedRelayRecord::fromArray($data);
        $required = managedDtoComponent('ManagedRelayRecord')['required'];

        expect(array_keys($data))->toEqualCanonicalizing($required)
            ->and($required)->toHaveCount(22)
            ->and($record->toArray())->toBe($data);

        foreach ($required as $field) {
            $accessor = lcfirst(str_replace('_', '', ucwords($field, '_')));

            expect($record->{$accessor}())->toBe($data[$field], $field);
        }

        expect($record->sessionEpoch())->toEqual(SessionEpoch::fromInt(3));
    });

    it('reads a wrong typed or absent member as the empty value of its type', function (array $data): void {
        $record = ManagedRelayRecord::fromArray($data);

        foreach (managedDtoComponent('ManagedRelayRecord')['properties'] as $field => $schema) {
            $accessor = lcfirst(str_replace('_', '', ucwords($field, '_')));
            $empty = match ($schema['type'] ?? null) {
                'string' => '',
                'integer' => 0,
                'boolean' => false,
                default => null,
            };

            expect($record->{$accessor}())->toBe($empty, $field);
        }

        expect($record->sessionEpoch())->toEqual(SessionEpoch::fromInt(0));
    })->with([
        'absent' => [[]],
        'wrong typed' => [array_fill_keys(array_keys(managedDtoRecord()), ['nested'])],
    ]);

    it('reads a negative epoch as session epoch 0', function (): void {
        expect(ManagedRelayRecord::fromArray(['epoch' => -1])->sessionEpoch())->toEqual(SessionEpoch::fromInt(0));
    });

    it('has a constant for every value of the five closed enums', function (string $prefix, string $field): void {
        $constants = array_filter(
            (new ReflectionClass(ManagedRelayRecord::class))->getConstants(ReflectionClassConstant::IS_PUBLIC),
            static fn (string $name): bool => str_starts_with($name, $prefix),
            ARRAY_FILTER_USE_KEY,
        );

        expect(array_values($constants))
            ->toEqualCanonicalizing(managedDtoComponent('ManagedRelayRecord')['properties'][$field]['enum']);
    })->with([
        ['STATE_', 'state'],
        ['STOP_CODE_', 'stop_code'],
        ['STOP_PROOF_', 'stop_proof'],
        ['VISIBLE_STATE_', 'visible_state'],
        ['FAULT_CODE_', 'fault_code'],
    ]);

    it('never keeps a destination, kid or key_epoch a readback carries', function (): void {
        $record = ManagedRelayRecord::fromArray([
            ...managedDtoRecord(),
            'destination' => MANAGED_DTO_URL,
            'kid' => 'zq7kid',
            'key_epoch' => 7,
            'added_later' => 'kept',
        ]);

        expect($record->toArray())->not->toHaveKeys(['destination', 'kid', 'key_epoch'])
            ->and($record->toArray())->toBe([...managedDtoRecord(), 'added_later' => 'kept']);

        foreach ([...managedDtoDumps($record), 'serialize' => serialize($record)] as $name => $dump) {
            expect($dump)->not->toContain('zq7', $name)->not->toContain('key_epoch', $name);
        }
    });
});
