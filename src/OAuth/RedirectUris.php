<?php

declare(strict_types=1);

namespace App\OAuth;

use App\Entity\OAuthClient;
use Uri\Rfc3986\Uri;

/**
 * The one place that says where an application may be answered: over
 * HTTPS; on the machine of the person (a loopback address over HTTP, for
 * the command line tools that listen there); or through a scheme of its
 * own, which opens a native application. An address is compared as it is
 * written, a loopback one whatever its port, which such a tool picks when
 * it starts (RFC 8252 §7.3).
 */
final class RedirectUris
{
    public const int MAX_LENGTH = 2048;

    private const array LOOPBACK = ['localhost', '127.0.0.1', '[::1]'];

    /** The schemes a browser gives a meaning of its own, which are nobody's application. */
    private const array REFUSED_SCHEMES = ['http', 'javascript', 'data', 'vbscript', 'file', 'filesystem', 'blob', 'about', 'view-source', 'ftp', 'ws', 'wss', 'mailto', 'tel', 'sms', 'chrome', 'chrome-extension', 'moz-extension', 'resource', 'jar', 'intent'];

    public static function accepts(string $uri): bool
    {
        if ('' === $uri || \strlen($uri) > self::MAX_LENGTH || null === $parsed = Uri::parse($uri)) {
            return false;
        }
        $scheme = strtolower((string) $parsed->getScheme());
        if ('' === $scheme || null !== $parsed->getFragment() || null !== $parsed->getUserInfo()) {
            return false;
        }
        if (self::isLoopback($parsed)) {
            return true;
        }

        return 'https' === $scheme ? '' !== (string) $parsed->getHost() : !\in_array($scheme, self::REFUSED_SCHEMES, true);
    }

    public static function matches(OAuthClient $client, string $uri): bool
    {
        if (!self::accepts($uri)) {
            return false;
        }
        if (\in_array($uri, $client->getRedirectUris(), true)) {
            return true;
        }
        $asked = Uri::parse($uri);
        if (null === $asked || !self::isLoopback($asked)) {
            return false;
        }
        foreach ($client->getRedirectUris() as $registered) {
            $known = Uri::parse($registered);
            if (null !== $known && self::isLoopback($known) && $known->withPort(null)->toString() === $asked->withPort(null)->toString()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where an address leads, as the consent page names it: its host, or
     * its scheme when it opens an application.
     */
    public static function destination(string $uri): string
    {
        $parsed = Uri::parse($uri);
        $host = (string) $parsed?->getHost();

        return '' !== $host && \in_array(strtolower((string) $parsed?->getScheme()), ['http', 'https'], true) ? $host : (string) $parsed?->getScheme().'://'.$host;
    }

    private static function isLoopback(Uri $uri): bool
    {
        return 'http' === strtolower((string) $uri->getScheme()) && \in_array(strtolower((string) $uri->getHost()), self::LOOPBACK, true);
    }
}
