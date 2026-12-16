<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\OAuth;

use App\Message\Command\OAuth\RevokeOAuthGrant;
use App\Repository\OAuthGrantRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The authorization of someone else is reported as not found: nobody
 * learns which ids exist.
 */
#[AsMessageHandler(bus: 'command.bus')]
final class RevokeOAuthGrantHandler
{
    public function __construct(
        private readonly OAuthGrantRepository $grants,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(RevokeOAuthGrant $command): void
    {
        $grant = $this->grants->find($command->grantId);
        if (null === $grant || $grant->getUser()->getId() !== $command->actorId) {
            throw OAuthClientException::notFound('Authorization', $command->grantId);
        }

        $this->entityManager->remove($grant);
    }
}
