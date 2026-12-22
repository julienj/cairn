<?php

declare(strict_types=1);

namespace App\Message\Command\ErrorTracker;

/**
 * Removes an error tracker from its project. The errors attached stay, with
 * what was read from it. The actor needs `error_tracker.manage`.
 */
final readonly class RemoveErrorTracker
{
    public function __construct(
        public int $actorId,
        public int $trackerId,
    ) {
    }
}
