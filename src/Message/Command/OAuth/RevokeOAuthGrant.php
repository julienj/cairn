<?php

declare(strict_types=1);

namespace App\Message\Command\OAuth;

/**
 * The actor takes back what they authorized an application to do: its
 * tokens stop opening the API at once. Handled by RevokeOAuthGrantHandler.
 */
final readonly class RevokeOAuthGrant
{
    public function __construct(
        public int $actorId,
        public int $grantId,
    ) {
    }
}
