<?php

declare(strict_types=1);

namespace App\ErrorTracker;

/**
 * What an error tracker said of an error when it was read: every field may
 * be missing, the three trackers do not all send the same.
 */
final readonly class ErrorSnapshot
{
    public function __construct(
        public ?string $title,
        public ?string $status,
        public ?int $eventCount,
        public ?int $userCount,
        public ?string $level,
        public ?\DateTimeImmutable $lastSeenAt,
    ) {
    }
}
