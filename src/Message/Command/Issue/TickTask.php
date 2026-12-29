<?php

declare(strict_types=1);

namespace App\Message\Command\Issue;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Ticks an item of the description of an issue (`- [ ] …`), or takes its
 * tick off, for whoever may edit the description. The item is named by its
 * line and by its words as the actor read them: when they no longer stand
 * there, nothing is ticked. Handled by TickTaskHandler.
 */
final readonly class TickTask
{
    /**
     * @param int    $line the line of the box in the description, counted from 1
     * @param string $text the words of the item, as `Markdown\Task` gives them
     */
    public function __construct(
        public int $actorId,
        #[Assert\NotBlank(normalizer: 'trim')]
        public string $issueKey,
        #[Assert\Positive]
        public int $line,
        public string $text,
        public bool $done,
    ) {
    }
}
