<?php

declare(strict_types=1);

namespace App\Message\Command\OAuth;

use App\Entity\OAuthClient;

/**
 * What declaring an application gives back: the application, and the
 * secret to hand to whoever runs it, which is stored nowhere.
 */
final readonly class NewOAuthClient
{
    public function __construct(
        public OAuthClient $client,
        #[\SensitiveParameter]
        public string $secret,
    ) {
    }
}
