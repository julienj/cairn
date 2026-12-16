<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\OAuth;

use App\Entity\Enum\OAuthClientOrigin;
use App\Message\Command\OAuth\UpdateOAuthClient;
use App\OAuth\RedirectUris;
use App\Repository\OAuthClientRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * An application that registered itself, or that a document describes,
 * says by itself what it is: only one an administrator declared is
 * changed here.
 */
#[AsMessageHandler(bus: 'command.bus')]
final class UpdateOAuthClientHandler
{
    public function __construct(
        private readonly OAuthClientRepository $clients,
    ) {
    }

    public function __invoke(UpdateOAuthClient $command): void
    {
        $client = $this->clients->find($command->clientId) ?? throw OAuthClientException::notFound('Application', $command->clientId);
        if (OAuthClientOrigin::Admin !== $client->getOrigin()) {
            throw OAuthClientException::notDeclared();
        }
        foreach ($command->redirectUris ?? [] as $uri) {
            if (!RedirectUris::accepts($uri)) {
                throw OAuthClientException::redirectUriRefused($uri);
            }
        }

        if (null !== $command->name) {
            $client->rename($command->name);
        }
        if (null !== $command->redirectUris) {
            $client->redirectTo($command->redirectUris);
        }
    }
}
