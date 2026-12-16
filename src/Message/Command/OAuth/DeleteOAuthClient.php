<?php

declare(strict_types=1);

namespace App\Message\Command\OAuth;

/**
 * Deletes an application, wherever it comes from, and with it everything
 * users authorized to it. Handled by DeleteOAuthClientHandler.
 */
final readonly class DeleteOAuthClient
{
    public function __construct(
        public int $clientId,
    ) {
    }
}
