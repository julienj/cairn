<?php

declare(strict_types=1);

namespace App\Message\Command\ErrorTracker;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Declares an error tracker a project reads its errors from, by its address
 * (only its origin is kept) and the API token Cairn presents to it. The
 * actor needs `error_tracker.manage`. Handled by AddErrorTrackerHandler,
 * which returns the ErrorTracker.
 */
final readonly class AddErrorTracker
{
    public function __construct(
        public int $actorId,
        public int $projectId,
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string $address,
        #[\SensitiveParameter]
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 500)]
        public string $token,
    ) {
    }
}
