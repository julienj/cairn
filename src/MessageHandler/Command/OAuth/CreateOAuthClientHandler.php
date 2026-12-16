<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\OAuth;

use App\Entity\OAuthClient;
use App\Message\Command\OAuth\CreateOAuthClient;
use App\Message\Command\OAuth\NewOAuthClient;
use App\OAuth\OpaqueSecret;
use App\OAuth\RedirectUris;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final class CreateOAuthClientHandler
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(CreateOAuthClient $command): NewOAuthClient
    {
        foreach ($command->redirectUris as $uri) {
            if (!RedirectUris::accepts($uri)) {
                throw OAuthClientException::redirectUriRefused($uri);
            }
        }

        $secret = OpaqueSecret::generate(OpaqueSecret::CLIENT);
        $client = OAuthClient::declared($command->name, $command->redirectUris, $secret);
        $this->entityManager->persist($client);

        return new NewOAuthClient($client, $secret);
    }
}
