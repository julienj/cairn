<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\OAuth;

use App\Message\Command\OAuth\DeleteOAuthClient;
use App\Repository\OAuthClientRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final class DeleteOAuthClientHandler
{
    public function __construct(
        private readonly OAuthClientRepository $clients,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(DeleteOAuthClient $command): void
    {
        $client = $this->clients->find($command->clientId) ?? throw OAuthClientException::notFound('Application', $command->clientId);

        $this->entityManager->remove($client);
    }
}
