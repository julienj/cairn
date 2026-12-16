<?php

declare(strict_types=1);

namespace App\Message\Command\OAuth;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * An administrator declares an application. Handled by
 * CreateOAuthClientHandler, which returns a NewOAuthClient: the
 * application and its secret, known at that moment only.
 */
final readonly class CreateOAuthClient
{
    /**
     * @param list<string> $redirectUris
     */
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 120)]
        public string $name,
        #[Assert\Count(min: 1, max: 20)]
        public array $redirectUris,
    ) {
    }
}
