<?php

declare(strict_types=1);

namespace App\OAuth;

use App\Entity\Enum\OAuthClientOrigin;
use App\Entity\OAuthClient;
use App\Repository\OAuthClientRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Uri\Rfc3986\Uri;

/**
 * Finds the application an identifier names when an authorization is
 * asked: one of ours, or the address of a Client ID Metadata Document,
 * which is then read, checked, and kept as an application for an hour
 * before it is read again. The address is typed by whoever asks: the
 * client that reads it refuses the private networks, follows no
 * redirection and takes a small document only.
 */
final class Clients
{
    private const string FRESH_FOR = '-1 hour';
    private const int MAX_BYTES = 32768;
    private const int MAX_REDIRECT_URIS = 20;

    public function __construct(
        private readonly OAuthClientRepository $clients,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'app.oauth.http_client')]
        private readonly HttpClientInterface $http,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function find(string $identifier): ?OAuthClient
    {
        if (\strlen($identifier) > OAuthClient::IDENTIFIER_LENGTH) {
            return null;
        }
        $client = $this->clients->findOneByIdentifier($identifier);
        if (!self::isDocumentAddress($identifier) || (null !== $client && OAuthClientOrigin::Document !== $client->getOrigin())) {
            return $client;
        }
        if (null !== $client && $client->getFetchedAt() > $this->clock->now()->modify(self::FRESH_FOR)) {
            return $client;
        }

        $document = $this->read($identifier);
        if (null === $document) {
            return null;
        }
        if (null === $client) {
            $client = OAuthClient::fromDocument($identifier, $document['name'], $document['redirectUris']);
            $this->entityManager->persist($client);
        } else {
            $client->readAgain($document['name'], $document['redirectUris']);
        }
        $this->entityManager->flush();

        return $client;
    }

    /**
     * An HTTPS address with a path, and nothing that hides where it leads.
     */
    public static function isDocumentAddress(string $identifier): bool
    {
        $uri = Uri::parse($identifier);

        return null !== $uri && 'https' === $uri->getScheme() && '' !== (string) $uri->getHost()
            && !\in_array($uri->getPath(), ['', '/'], true)
            && null === $uri->getFragment() && null === $uri->getUserInfo();
    }

    /**
     * @return array{name: string, redirectUris: list<string>}|null
     */
    private function read(string $address): ?array
    {
        try {
            $response = $this->http->request('GET', $address, ['headers' => ['Accept' => 'application/json']]);
            if (200 !== $response->getStatusCode()) {
                return null;
            }
            $body = '';
            foreach ($this->http->stream($response) as $chunk) {
                $body .= $chunk->getContent();
                if (\strlen($body) > self::MAX_BYTES) {
                    $response->cancel();

                    return null;
                }
            }
            $document = json_decode($body, true, 16, \JSON_THROW_ON_ERROR);
        } catch (ExceptionInterface|\JsonException $e) {
            $this->logger->notice('The metadata document of an OAuth application could not be read.', ['address' => $address, 'exception' => $e]);

            return null;
        }

        if (!\is_array($document) || ($document['client_id'] ?? null) !== $address || 'none' !== ($document['token_endpoint_auth_method'] ?? 'none')) {
            return null;
        }
        $redirectUris = $document['redirect_uris'] ?? null;
        if (!\is_array($redirectUris) || [] === $redirectUris || \count($redirectUris) > self::MAX_REDIRECT_URIS) {
            return null;
        }
        foreach ($redirectUris as $redirectUri) {
            if (!\is_string($redirectUri) || !RedirectUris::accepts($redirectUri)) {
                return null;
            }
        }
        $name = $document['client_name'] ?? null;

        return [
            'name' => \is_string($name) && '' !== trim($name) ? $name : (string) Uri::parse($address)?->getHost(),
            'redirectUris' => array_values($redirectUris),
        ];
    }
}
