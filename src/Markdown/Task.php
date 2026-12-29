<?php

declare(strict_types=1);

namespace App\Markdown;

/**
 * An item to tick of a text (`- [ ] …`): the line its box is written on,
 * counted from 1, and its words as they are read, without their markup.
 */
final readonly class Task
{
    public function __construct(
        public int $line,
        public string $text,
        public bool $done,
    ) {
    }
}
