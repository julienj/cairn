<?php

declare(strict_types=1);

namespace App\OAuth;

use App\Entity\Enum\ApiTokenScope;

/**
 * The pair of tokens just made, in clear for the one answer that carries
 * them: only their hashes are kept.
 */
final readonly class IssuedTokens
{
    public function __construct(
        #[\SensitiveParameter]
        public string $access,
        #[\SensitiveParameter]
        public string $refresh,
        public int $expiresIn,
        public ApiTokenScope $scope,
    ) {
    }

    /**
     * @return array<string, int|string>
     */
    public function toArray(): array
    {
        return [
            'access_token' => $this->access,
            'token_type' => 'Bearer',
            'expires_in' => $this->expiresIn,
            'refresh_token' => $this->refresh,
            'scope' => $this->scope->names(),
        ];
    }
}
