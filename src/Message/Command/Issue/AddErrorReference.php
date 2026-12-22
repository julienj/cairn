<?php

declare(strict_types=1);

namespace App\Message\Command\Issue;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Attaches an error of an error tracker to an issue, by its address.
 * Internal users only: the actor needs `issue.link_errors` and must see
 * the issue. Handled by AddErrorReferenceHandler, which returns the
 * ErrorReference.
 */
final readonly class AddErrorReference
{
    public function __construct(
        public int $actorId,
        #[Assert\NotBlank(normalizer: 'trim')]
        public string $issueKey,
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 500)]
        #[Assert\Url(protocols: ['http', 'https'], requireTld: false, normalizer: 'trim')]
        public string $url,
        #[Assert\Length(max: 255)]
        public ?string $title = null,
    ) {
    }
}
