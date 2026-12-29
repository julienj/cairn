<?php

declare(strict_types=1);

namespace App\Repository;

use Symfony\Component\String\UnicodeString;

use function Symfony\Component\String\u;

/**
 * A text typed in a search box, as what it is compared with needs it.
 */
final class SearchText
{
    /**
     * The LIKE pattern, wildcards escaped with `!` (`… LIKE :text ESCAPE '!'`),
     * which needs no quoting of its own in a string of DQL or SQL. Lowercase,
     * to compare with LOWER().
     */
    public static function containing(string $text): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($text))).'%';
    }

    /**
     * Lowercase and without accents, to compare in PHP with a text folded the
     * same way: "ve" finds "Véronique". `assets/search_text.js` is the same in
     * the page.
     */
    public static function folded(string $text): string
    {
        return u($text)->normalize(UnicodeString::NFD)->replaceMatches('/\p{Mn}+/u', '')->lower()->toString();
    }
}
