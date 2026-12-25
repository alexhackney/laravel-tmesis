<?php

declare(strict_types=1);

namespace AlexHackney\Tmesis\Support;

use SensitiveParameter;

/**
 * Redacts a relay destination URL to scheme, host and port.
 *
 * A relay URL is a credential: an SRT passphrase or an RTMP stream key travels in the
 * query string or the path. The node already redacts before sending, and this package
 * redacts again on the way in, so nothing here can hold, log, or persist an
 * unredacted one even if a node ever sent it.
 */
final class RelayUrl
{
    public static function redact(#[SensitiveParameter] string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host'])) {
            // Unparseable: return the scheme alone when the string starts with an
            // RFC 3986 scheme followed by `://`, and nothing else. Anything more
            // risks passing a credential through.
            return preg_match('/^([A-Za-z][A-Za-z0-9+.-]*):\/\//', $url, $matches) === 1
                ? $matches[1].'://'
                : '';
        }

        $redacted = '';

        if (isset($parts['scheme'])) {
            $redacted .= $parts['scheme'].'://';
        }

        $redacted .= $parts['host'];

        if (isset($parts['port'])) {
            $redacted .= ':'.$parts['port'];
        }

        return $redacted;
    }
}
