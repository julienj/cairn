<?php

declare(strict_types=1);

namespace App\Message\Command\OAuth;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Changes an application an administrator declared; a null property keeps
 * its value. What users authorized to it stays. Handled by
 * UpdateOAuthClientHandler.
 */
final readonly class UpdateOAuthClient
{
    /**
     * @param list<string>|null $redirectUris
     */
    public function __construct(
        public int $clientId,
        #[Assert\NotBlank(normalizer: 'trim', allowNull: true)]
        #[Assert\Length(max: 120)]
        public ?string $name = null,
        #[Assert\Count(min: 1, max: 20)]
        public ?array $redirectUris = null,
    ) {
    }
}
