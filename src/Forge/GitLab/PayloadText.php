<?php

declare(strict_types=1);

namespace App\Forge\GitLab;

/**
 * Tames what GitLab sends, in a webhook or in an answer of its API, before
 * it is kept or shown.
 */
final class PayloadText
{
    /** A text, fit for a column: scalar only, no NUL byte, trimmed, cut to `$max`. */
    public static function text(mixed $value, int $max): string
    {
        return \is_scalar($value) ? mb_substr(trim(str_replace("\0", '', (string) $value)), 0, $max) : '';
    }

    /** An address, shown as a link: one of the web, or none. */
    public static function url(mixed $value, int $max): string
    {
        $url = self::text($value, $max);

        return 1 === preg_match('#^https?://#i', $url) ? $url : '';
    }
}
