<?php

declare(strict_types=1);

namespace AlexHackney\Tmesis\Data\Jobs;

use AlexHackney\Tmesis\Exceptions\InvalidConfigurationException;
use AlexHackney\Tmesis\Support\Keyterms;

/**
 * The `transcript` output's options. The openapi component TranscriptOpts (tmesis
 * `v0.6.0`, `docs/API.md` 9.10). Whether the node has a transcription provider is its
 * `422`.
 */
final readonly class TranscriptOpts
{
    /** @var list<string> */
    public const FORMATS = ['vtt', 'srt', 'json'];

    /**
     * @param  list<string>|null  $formats
     * @param  list<string>|null  $keyterms
     */
    private function __construct(private ?string $provider, private ?string $language, private ?array $formats, private ?array $keyterms) {}

    /**
     * Null leaves the node's batch provider, `transcription.language`, and all three
     * formats. Since tmesis v0.9.1, K3, provider must match `transcription.batch_provider`.
     *
     * `$keyterms` is optional (tmesis v0.12.0): at most 100 terms, each 1 to 50
     * characters after trimming, no control characters (`Support\Keyterms`). Omitted,
     * null and `[]` all mean none. `keyterms()` returns the exact normalised provider
     * list the node is sent (each term trimmed, case-insensitive duplicates removed
     * keeping the first spelling, the order kept); the node normalises again and stays
     * authoritative. This differs from `StreamSpec::captionsKeyterms()`, which sends
     * the caller's list verbatim; `StreamRecord::captions()->keyterms()` reads back
     * the node's stored (normalised) list. Deepgram's ~500-token estimate and
     * self-hosted's 220-byte prompt bound are node facts and are never mirrored here.
     *
     * @param  string|null  $provider  `deepgram` or `self_hosted`; must equal the node's `transcription.batch_provider` (not the live provider since tmesis v0.9.1)
     * @param  string|null  $language  an RFC 5646 tag
     * @param  array<array-key, string>|null  $formats  any of FORMATS
     * @param  array<array-key, string>|null  $keyterms  any of the rules above, or null/[] for none
     */
    public static function make(?string $provider = null, ?string $language = null, ?array $formats = null, ?array $keyterms = null): self
    {
        if ($formats !== null) {
            $formats = array_values(array_unique($formats));

            if ($formats === []) {
                throw InvalidConfigurationException::invalid('transcript.formats', 'name at least one format, or null for all three');
            }

            foreach ($formats as $format) {
                if (! in_array($format, self::FORMATS, true)) {
                    throw InvalidConfigurationException::invalid('transcript.formats', 'each must be one of '.implode(', ', self::FORMATS));
                }
            }
        }

        if ($keyterms !== null) {
            $problem = Keyterms::problem($keyterms);

            if ($problem !== null) {
                throw InvalidConfigurationException::invalid('transcript.keyterms', $problem.' '.Keyterms::RULE);
            }

            $keyterms = Keyterms::normalize($keyterms);
        }

        return new self($provider, $language, $formats, $keyterms);
    }

    public function provider(): ?string
    {
        return $this->provider;
    }

    public function language(): ?string
    {
        return $this->language;
    }

    /**
     * @return list<string>|null
     */
    public function formats(): ?array
    {
        return $this->formats;
    }

    /**
     * @return list<string>|null
     */
    public function keyterms(): ?array
    {
        return $this->keyterms;
    }

    /**
     * Only what was set.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter(
            ['provider' => $this->provider, 'language' => $this->language, 'formats' => $this->formats, 'keyterms' => $this->keyterms],
            static fn (mixed $value): bool => $value !== null,
        );
    }
}
