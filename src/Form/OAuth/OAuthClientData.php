<?php

declare(strict_types=1);

namespace App\Form\OAuth;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * What the form of an application collects: its name, and the addresses
 * it may be answered at, one per line. The controller turns it into
 * CreateOAuthClient or UpdateOAuthClient.
 */
final class OAuthClientData
{
    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: 120)]
    public ?string $name = null;

    #[Assert\NotBlank(normalizer: 'trim')]
    public ?string $redirectUris = null;

    /**
     * @return list<string>
     */
    public function redirectUriList(): array
    {
        return array_values(array_unique(array_filter(array_map(trim(...), preg_split('/\R/', (string) $this->redirectUris) ?: []), static fn (string $line): bool => '' !== $line)));
    }
}
