<?php

declare(strict_types=1);

namespace AlexHackney\Tmesis\Data\Webhooks;

use AlexHackney\Tmesis\Keys\KeyEpoch;

/**
 * The signed attachment behind a publisher session, on `stream.published`,
 * `stream.unpublished` and `stream.input_returned` (tmesis `v0.13.0`).
 *
 * The `$defs.SessionAttachment` shape of those three schemas.
 */
final readonly class SessionAttachment
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(private array $raw) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    /**
     * The key id of the signed attachment.
     */
    public function kid(): string
    {
        $value = $this->raw['kid'] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * The KEY epoch of the signed attachment. Not the session epoch and not the
     * fencing epoch. Anything other than a nonnegative integer becomes key epoch 0.
     */
    public function keyEpoch(): KeyEpoch
    {
        $value = $this->raw['key_epoch'] ?? null;

        return is_int($value) && $value >= 0 ? KeyEpoch::fromInt($value) : KeyEpoch::fromInt(0);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->raw;
    }
}
