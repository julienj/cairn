<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\ApiToken;
use App\Entity\Enum\ApiTokenScope;
use App\Entity\OAuthGrant;
use App\Entity\User;

/**
 * What signed a request of the API or of the MCP server: a personal
 * token, or the access token of an application a user authorized. Either
 * way a user, and the scope that narrows what they may do.
 */
final readonly class ApiAccess
{
    private function __construct(
        public User $user,
        public ApiTokenScope $scope,
    ) {
    }

    public static function ofToken(ApiToken $token): self
    {
        return new self($token->getUser(), $token->getScope());
    }

    public static function ofGrant(OAuthGrant $grant): self
    {
        return new self($grant->getUser(), $grant->getScope());
    }
}
