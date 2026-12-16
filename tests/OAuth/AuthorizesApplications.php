<?php

declare(strict_types=1);

namespace App\Tests\OAuth;

use App\Entity\Enum\ApiTokenScope;
use App\Entity\Enum\OAuthResource;
use App\Entity\OAuthClient;
use App\Entity\User;
use App\OAuth\OAuthServer;

/**
 * Goes through the authorization server as an application and its user
 * do: the consent page signed in, then the token endpoint. For the tests
 * that hold a `$client` browser and a `$scene`.
 */
trait AuthorizesApplications
{
    protected const string VERIFIER = 'a-verifier-long-enough-to-be-one-0123456789abcdefghij';
    protected const string CALLBACK = 'https://app.example/callback';

    /**
     * An application that registered itself, written as the registration writes it.
     *
     * @param list<string> $redirectUris
     */
    protected function application(array $redirectUris = [self::CALLBACK], string $name = 'Assistant'): OAuthClient
    {
        // The public endpoints are held to a pace by address, and every test comes from the same.
        self::getContainer()->get('cache.rate_limiter')->clear();
        $application = OAuthClient::registered($name, $redirectUris);
        $entityManager = self::getContainer()->get('doctrine')->getManager();
        $entityManager->persist($application);
        $entityManager->flush();

        return $application;
    }

    protected static function challenge(string $verifier = self::VERIFIER): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    protected function identifierOf(OAuthResource $resource): string
    {
        return self::getContainer()->get(OAuthServer::class)->identifierOf($resource);
    }

    /**
     * The query of an authorization request, as an application sends the person with.
     *
     * @param array<string, string> $with
     *
     * @return array<string, string>
     */
    protected function request(OAuthClient $application, array $with = []): array
    {
        return $with + [
            'client_id' => $application->getIdentifier(),
            'redirect_uri' => $application->getRedirectUris()[0],
            'response_type' => 'code',
            'code_challenge' => self::challenge(),
            'code_challenge_method' => 'S256',
            'state' => 'xyz',
        ];
    }

    /**
     * Signs the user in, asks, answers the consent page, and returns what
     * the application is sent back with.
     *
     * @param array<string, string> $with
     *
     * @return array<string, string>
     */
    protected function consent(User|string $who, OAuthClient $application, array $with = [], string $decision = 'Authorize', ?string $grant = null): array
    {
        $this->client->loginUser($who instanceof User ? $who : $this->scene->user($who));
        $crawler = $this->client->request('GET', '/oauth/authorize', $this->request($application, $with));
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton($decision)->form();
        if (null !== $grant) {
            $form->setValues(['grant' => $grant]);
        }
        $this->client->submit($form);

        return $this->answer();
    }

    /**
     * The parameters of the redirection the application is answered by.
     *
     * @return array<string, string>
     */
    protected function answer(): array
    {
        self::assertResponseRedirects();
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $answer);

        return array_filter($answer, static fn (mixed $value, mixed $name): bool => \is_string($value) && \is_string($name), \ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Calls the token endpoint and returns its decoded answer.
     *
     * @param array<string, string> $body
     * @param array<string, string> $server
     *
     * @return array<string, mixed>
     */
    protected function token(array $body, array $server = []): array
    {
        $this->client->request('POST', '/oauth/token', $body, server: $server);

        return (array) json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, string> $with
     *
     * @return array<string, mixed>
     */
    protected function exchange(OAuthClient $application, string $code, array $with = []): array
    {
        return $this->token($with + [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => self::VERIFIER,
            'client_id' => $application->getIdentifier(),
            'redirect_uri' => $application->getRedirectUris()[0],
        ]);
    }

    /**
     * The whole way: the tokens an application holds once its user agreed.
     *
     * @return array<string, mixed>
     */
    protected function authorized(User|string $who, ?OAuthClient $application = null, OAuthResource $resource = OAuthResource::Api, ApiTokenScope $scope = ApiTokenScope::Write): array
    {
        $application ??= $this->application();
        $answer = $this->consent($who, $application, ['resource' => $this->identifierOf($resource)], grant: $scope->value);
        $tokens = $this->exchange($application, $answer['code']);
        self::assertResponseIsSuccessful();

        return $tokens;
    }
}
