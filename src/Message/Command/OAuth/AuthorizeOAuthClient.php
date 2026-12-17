<?php

declare(strict_types=1);

namespace App\Message\Command\OAuth;

use App\Entity\Enum\ApiTokenScope;
use App\Entity\Enum\OAuthResource;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The actor agrees, on the consent page, to what an application asked of
 * them. Handled by AuthorizeOAuthClientHandler, which returns the
 * authorization code to send back to the application: it is kept nowhere
 * in clear.
 */
final readonly class AuthorizeOAuthClient
{
    public function __construct(
        public int $actorId,
        public int $clientId,
        #[Assert\NotBlank]
        public string $redirectUri,
        public ApiTokenScope $scope,
        public OAuthResource $resource,
        #[Assert\Regex('/^[A-Za-z0-9_-]{43,128}$/')]
        public string $codeChallenge,
    ) {
    }
}
