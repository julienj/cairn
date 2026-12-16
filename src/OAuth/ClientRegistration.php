<?php

declare(strict_types=1);

namespace App\OAuth;

use App\Entity\OAuthClient;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Lets an application register itself (RFC 7591), which is how an
 * assistant that knows nothing of this instance gets an identifier: it
 * says its name and where to be answered, and is public, holding no
 * secret and proving itself with PKCE. Nobody vouches for what it says,
 * which the consent page tells the person.
 */
final class ClientRegistration
{
    private const int MAX_REDIRECT_URIS = 10;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param mixed $metadata the decoded body of the request
     *
     * @return array<string, mixed> what the application is told of itself
     *
     * @throws OAuthError
     */
    public function register(mixed $metadata): array
    {
        if (!\is_array($metadata)) {
            throw new OAuthError('invalid_client_metadata', 'The body must be a JSON object.');
        }
        $redirectUris = $metadata['redirect_uris'] ?? null;
        if (!\is_array($redirectUris) || [] === $redirectUris || \count($redirectUris) > self::MAX_REDIRECT_URIS) {
            throw new OAuthError('invalid_redirect_uri', \sprintf('Between 1 and %d redirect_uris are required.', self::MAX_REDIRECT_URIS));
        }
        foreach ($redirectUris as $redirectUri) {
            if (!\is_string($redirectUri) || !RedirectUris::accepts($redirectUri)) {
                throw new OAuthError('invalid_redirect_uri', 'A redirect_uri is over HTTPS, on a loopback address, or of a scheme of the application.');
            }
        }
        $name = $metadata['client_name'] ?? null;
        if (null !== $name && (!\is_string($name) || '' === trim($name) || mb_strlen($name) > OAuthClient::NAME_LENGTH)) {
            throw new OAuthError('invalid_client_metadata', \sprintf('client_name is a text of at most %d characters.', OAuthClient::NAME_LENGTH));
        }

        $client = OAuthClient::registered($name ?? RedirectUris::destination($redirectUris[0]), array_values($redirectUris));
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        return [
            'client_id' => $client->getIdentifier(),
            'client_id_issued_at' => $client->getCreatedAt()->getTimestamp(),
            'client_name' => $client->getName(),
            'redirect_uris' => $client->getRedirectUris(),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ];
    }
}
