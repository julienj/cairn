<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\OAuth;

use App\Entity\OAuthAuthorizationCode;
use App\Message\Command\OAuth\AuthorizeOAuthClient;
use App\OAuth\OpaqueSecret;
use App\OAuth\RedirectUris;
use App\Repository\OAuthClientRepository;
use App\Repository\UserRepository;
use App\Security\AccessControl;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Only who may use the API authorizes an application to, and the code
 * goes nowhere but to an address of that application.
 */
#[AsMessageHandler(bus: 'command.bus')]
final class AuthorizeOAuthClientHandler
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly OAuthClientRepository $clients,
        private readonly AccessControl $access,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(AuthorizeOAuthClient $command): string
    {
        $actor = $this->users->find($command->actorId) ?? throw OAuthClientException::notFound('User', $command->actorId);
        $client = $this->clients->find($command->clientId) ?? throw OAuthClientException::notFound('Application', $command->clientId);
        if (!$this->access->canUseApi($actor)) {
            throw new AccessDeniedException('The API is for internal users.');
        }
        if (!RedirectUris::matches($client, $command->redirectUri)) {
            throw OAuthClientException::redirectUriRefused($command->redirectUri);
        }

        $secret = OpaqueSecret::generate(OpaqueSecret::CODE);
        $this->entityManager->persist(new OAuthAuthorizationCode($secret, $actor, $client, $command->redirectUri, $command->scope, $command->resource, $command->codeChallenge));

        return $secret;
    }
}
