<?php

declare(strict_types=1);

namespace App\OAuth;

use App\Entity\Enum\ApiTokenScope;
use App\Entity\Enum\OAuthResource;
use App\Entity\OAuthClient;

/**
 * What an application asks of a user, once checked: who asks, where the
 * answer goes, the most it asks to do and on which resource, and the
 * challenge its code will have to be proved against.
 */
final readonly class AuthorizationRequest
{
    public function __construct(
        public OAuthClient $client,
        public string $redirectUri,
        public ApiTokenScope $scope,
        public OAuthResource $resource,
        public string $codeChallenge,
        public ?string $state,
    ) {
    }
}
