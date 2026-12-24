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

it('returns null and leaves the payload alone when capture is not an object', function (string $name): void {
    foreach ([null, 'signed', 7] as $value) {
        $payload = $this->fixtureJson("contract/docs/contract/examples/{$name}.json");
        $payload['capture'] = $value;

        /** @var StreamPublished|StreamUnpublished|StreamInputReturned $event */
        $event = EventMap::make($payload);

        expect($event->capture())->toBeNull()
            ->and($event->toArray())->toBe($payload);
    }
})->with('capture events');
