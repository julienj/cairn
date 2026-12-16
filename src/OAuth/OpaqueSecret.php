<?php

declare(strict_types=1);

namespace App\OAuth;

/**
 * The secrets the authorization server hands out, each told from the
 * others, and from a personal token, by its prefix. They are long random
 * strings: a plain SHA-256 is enough, and lets a row be found by its hash.
 */
final class OpaqueSecret
{
    public const string ACCESS = 'cairn_oat_';
    public const string REFRESH = 'cairn_ort_';
    public const string CODE = 'cairn_oac_';
    public const string CLIENT = 'cairn_ocs_';

    public const string ACCESS_PATTERN = '/^cairn_oat_[0-9a-f]{64}$/';

    public static function generate(string $prefix): string
    {
        return $prefix.bin2hex(random_bytes(32));
    }

    public static function hash(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
    }
}
