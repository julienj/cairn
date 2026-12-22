<?php

declare(strict_types=1);

namespace App\Message\Command\Issue;

/**
 * Takes an error off an issue; the journal keeps it. The actor needs
 * `issue.link_errors` and must see the issue. Handled by
 * RemoveErrorReferenceHandler.
 */
final readonly class RemoveErrorReference
{
    public function __construct(
        public int $actorId,
        public int $errorId,
    ) {
    }
}
