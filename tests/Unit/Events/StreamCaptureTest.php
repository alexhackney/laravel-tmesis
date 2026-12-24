<?php

declare(strict_types=1);

use AlexHackney\Tmesis\Data\Webhooks\SessionAttachment;
use AlexHackney\Tmesis\Events\StreamInputReturned;
use AlexHackney\Tmesis\Events\StreamPublished;
use AlexHackney\Tmesis\Events\StreamUnpublished;
use AlexHackney\Tmesis\Keys\KeyEpoch;
use AlexHackney\Tmesis\Webhooks\EventMap;

dataset('capture events', [
    'stream.published' => ['stream.published', StreamPublished::class],
    'stream.unpublished' => ['stream.unpublished', StreamUnpublished::class],
    'stream.input_returned' => ['stream.input_returned', StreamInputReturned::class],
]);

it('reads the signed attachment when the payload carries one', function (string $name, string $class): void {
    $payload = $this->fixtureJson("contract/docs/contract/examples/{$name}.json");
    $payload['capture'] = ['kid' => '2026-08', 'key_epoch' => 7];

    /** @var StreamPublished|StreamUnpublished|StreamInputReturned $event */
    $event = EventMap::make($payload);

    expect($event)->toBeInstanceOf($class)
        ->and($event->capture())->toBeInstanceOf(SessionAttachment::class)
        ->and($event->capture()?->kid())->toBe('2026-08')
        ->and($event->capture()?->keyEpoch())->toBeInstanceOf(KeyEpoch::class)
        ->and($event->capture()?->keyEpoch()->value)->toBe(7)
        ->and($event->capture()?->toArray())->toBe($payload['capture'])
        ->and($event->toArray())->toBe($payload);
})->with('capture events');

it('keeps unknown keys on the signed attachment', function (string $name): void {
    $payload = $this->fixtureJson("contract/docs/contract/examples/{$name}.json");
    $payload['capture'] = ['kid' => '2026-08', 'key_epoch' => 7, 'added_later' => true];

    /** @var StreamPublished|StreamUnpublished|StreamInputReturned $event */
    $event = EventMap::make($payload);

    expect($event->capture()?->toArray())->toBe($payload['capture'])
        ->and($event->toArray())->toBe($payload);
})->with('capture events');

it('returns null and adds no key when the payload has no capture', function (string $name): void {
    $payload = $this->fixtureJson("contract/docs/contract/examples/{$name}.json");
    unset($payload['capture']);

    /** @var StreamPublished|StreamUnpublished|StreamInputReturned $event */
    $event = EventMap::make($payload);

    expect($event->toArray())->not->toHaveKey('capture')
        ->and($event->capture())->toBeNull()
        ->and($event->toArray())->not->toHaveKey('capture')
        ->and($event->toArray())->toBe($payload);
})->with('capture events');

it('returns null and leaves the payload alone when capture is a scalar or null', function (string $name): void {
    foreach ([null, 'signed', 7] as $value) {
        $payload = $this->fixtureJson("contract/docs/contract/examples/{$name}.json");
        $payload['capture'] = $value;

        /** @var StreamPublished|StreamUnpublished|StreamInputReturned $event */
        $event = EventMap::make($payload);

        expect($event->capture())->toBeNull()
            ->and($event->toArray())->toBe($payload);
    }
})->with('capture events');

it('falls back when the capture fields are absent', function (): void {
    $attachment = SessionAttachment::fromArray([]);

    expect($attachment->kid())->toBe('')
        ->and($attachment->keyEpoch()->value)->toBe(0)
        ->and($attachment->toArray())->toBe([]);
});

it('falls back when the capture fields are null', function (): void {
    $capture = ['kid' => null, 'key_epoch' => null];
    $attachment = SessionAttachment::fromArray($capture);

    expect($attachment->kid())->toBe('')
        ->and($attachment->keyEpoch()->value)->toBe(0)
        ->and($attachment->toArray())->toBe($capture);
});

dataset('wrong-typed capture fields', [
    'int kid, bool epoch' => [['kid' => 7, 'key_epoch' => true]],
    'array kid, array epoch' => [['kid' => [], 'key_epoch' => ['x' => 1]]],
    'bool kid, string epoch' => [['kid' => true, 'key_epoch' => 'seven']],
    'int kid, negative epoch' => [['kid' => 7, 'key_epoch' => -1]],
    'int kid, negative numeric string epoch' => [['kid' => 7, 'key_epoch' => '-1']],
    'int kid, fractional float epoch' => [['kid' => 7, 'key_epoch' => 7.5]],
    'int kid, fractional numeric string epoch' => [['kid' => 7, 'key_epoch' => '7.5']],
]);

it('falls back without a warning or an error when the capture fields carry wrong types', function (array $capture): void {
    $errors = [];

    set_error_handler(static function (int $number, string $message) use (&$errors): bool {
        $errors[] = $message;

        return true;
    });

    try {
        $attachment = SessionAttachment::fromArray($capture);

        expect($attachment->kid())->toBe('')
            ->and($attachment->keyEpoch()->value)->toBe(0)
            ->and($attachment->toArray())->toBe($capture);
    } finally {
        restore_error_handler();
    }

    expect($errors)->toBe([]);
})->with('wrong-typed capture fields');
