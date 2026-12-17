<?php

declare(strict_types=1);

namespace App\Message\Command\Issue;

/**
 * Reads an attached error again from its tracker. The actor needs
 * `issue.link_errors` and must see the issue; the project must declare the
 * tracker. Not an activity of the issue: nothing is journaled.
 */
final readonly class RefreshErrorReference
{
    public function __construct(
        public int $actorId,
        public int $errorId,
    ) {
    }
}
