<?php

declare(strict_types=1);

namespace App\Tests\Controller\OAuth;

use App\Entity\Enum\OAuthClientOrigin;
use App\Repository\OAuthClientRepository;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ClientRegistrationTest extends OAuthTestCase
{
    use ClockSensitiveTrait;

    private const string DOCUMENT = 'https://assistant.example/oauth/client.json';

    public function testAnApplicationRegistersItselfAsAPublicOne(): void
    {
        $registered = $this->register(['client_name' => 'Assistant', 'redirect_uris' => ['https://assistant.example/callback', 'http://localhost:8123/callback'], 'token_endpoint_auth_method' => 'client_secret_post']);

        self::assertResponseStatusCodeSame(201);
        self::assertMatchesRegularExpression('/^cairn_app_[0-9a-f]{32}$/', $registered['client_id']);
        self::assertSame('none', $registered['token_endpoint_auth_method']);
        self::assertArrayNotHasKey('client_secret', $registered);
        self::assertSame(['authorization_code', 'refresh_token'], $registered['grant_types']);
        $application = self::getContainer()->get(OAuthClientRepository::class)->findOneByIdentifier($registered['client_id']);
        self::assertSame(OAuthClientOrigin::Registered, $application?->getOrigin());
        self::assertFalse($application->isConfidential());

        $answer = $this->consent(self::DEVELOPER, $application);
        self::assertArrayHasKey('access_token', $this->exchange($application, $answer['code']));
    }

    public function testAnAddressABrowserWouldRunIsNotOneToAnswerAt(): void
    {
        foreach ([
            'http://assistant.example/callback',
            'javascript:alert(1)',
            'data:text/html,hello',
            'https://assistant.example/callback#fragment',
            'https://user:secret@assistant.example/callback',
            'not an address',
            '',
        ] as $address) {
            self::assertSame('invalid_redirect_uri', $this->register(['redirect_uris' => [$address]])['error'], $address);
            self::assertResponseStatusCodeSame(400);
        }
        self::assertSame('invalid_redirect_uri', $this->register(['client_name' => 'Nowhere'])['error']);
        self::assertSame('invalid_client_metadata', $this->register(['client_name' => str_repeat('a', 121), 'redirect_uris' => [self::CALLBACK]])['error']);

        $this->client->request('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: 'not json');
        self::assertResponseStatusCodeSame(400);
    }

    public function testANativeApplicationIsAnsweredThroughItsOwnScheme(): void
    {
        $registered = $this->register(['client_name' => 'Editor', 'redirect_uris' => ['editor://assistant/oauth/callback']]);

        self::assertResponseStatusCodeSame(201);
        $application = self::getContainer()->get(OAuthClientRepository::class)->findOneByIdentifier($registered['client_id']);
        self::assertNotNull($application);
        $this->client->loginUser($this->scene->user(self::DEVELOPER));
        $this->client->request('GET', '/oauth/authorize', $this->request($application));
        self::assertSelectorTextContains('[data-test="oauth-destination"]', 'editor://assistant');
    }

    public function testRegisteringIsHeldToAPace(): void
    {
        self::getContainer()->get('limiter.oauth_register')->create('127.0.0.1')->consume(30);

        $this->register(['redirect_uris' => [self::CALLBACK]]);

        self::assertResponseStatusCodeSame(429);
    }

    public function testAnApplicationIsKnownByTheAddressOfItsDocument(): void
    {
        self::mockTime('2026-03-03 10:00:00');
        $read = $this->documents([
            ['client_id' => self::DOCUMENT, 'client_name' => 'Assistant', 'redirect_uris' => ['https://assistant.example/callback', 'http://127.0.0.1/callback']],
            ['client_id' => self::DOCUMENT, 'client_name' => 'Assistant 2', 'redirect_uris' => ['https://assistant.example/callback']],
        ]);
        $this->client->loginUser($this->scene->user(self::DEVELOPER));
        $query = ['client_id' => self::DOCUMENT, 'redirect_uri' => 'https://assistant.example/callback', 'response_type' => 'code', 'code_challenge' => self::challenge(), 'code_challenge_method' => 'S256'];

        $this->client->request('GET', '/oauth/authorize', $query);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test="oauth-client"]', 'Authorize Assistant?');
        self::assertSelectorTextContains('form', 'Nobody of your instance vouches for this application');
        $application = self::getContainer()->get(OAuthClientRepository::class)->findOneByIdentifier(self::DOCUMENT);
        self::assertSame(OAuthClientOrigin::Document, $application?->getOrigin());

        // The document is not read again at each request, and is after an hour.
        $this->client->request('GET', '/oauth/authorize', $query);
        self::assertCount(1, $read);
        self::mockTime('2026-03-03 11:00:01');
        $this->client->request('GET', '/oauth/authorize', $query);
        self::assertSame([self::DOCUMENT, self::DOCUMENT], $read->getArrayCopy());
        self::assertSelectorTextContains('[data-test="oauth-client"]', 'Authorize Assistant 2?');

        $answer = $this->consent(self::DEVELOPER, $application);
        self::assertArrayHasKey('access_token', $this->exchange($application, $answer['code']));
    }

    public function testADocumentThatDoesNotDescribeItsOwnAddressIsNobody(): void
    {
        $this->client->loginUser($this->scene->user(self::DEVELOPER));
        $query = ['client_id' => self::DOCUMENT, 'redirect_uri' => 'https://assistant.example/callback', 'response_type' => 'code', 'code_challenge' => self::challenge(), 'code_challenge_method' => 'S256'];

        foreach ([
            ['client_id' => 'https://assistant.example/another.json', 'redirect_uris' => ['https://assistant.example/callback']],
            ['client_id' => self::DOCUMENT, 'redirect_uris' => []],
            ['client_id' => self::DOCUMENT, 'redirect_uris' => ['javascript:alert(1)']],
            ['client_id' => self::DOCUMENT, 'redirect_uris' => ['https://assistant.example/callback'], 'token_endpoint_auth_method' => 'private_key_jwt'],
        ] as $document) {
            $this->documents([$document]);

            $this->client->request('GET', '/oauth/authorize', $query);

            self::assertResponseStatusCodeSame(400);
        }

        $this->documents([new MockResponse('', ['http_code' => 404]), new MockResponse(str_repeat('a', 40000)), new MockResponse('', ['error' => 'Private network refused.'])]);
        foreach (range(1, 3) as $ignored) {
            $this->client->request('GET', '/oauth/authorize', $query);
            self::assertResponseStatusCodeSame(400);
        }
        self::assertNull(self::getContainer()->get(OAuthClientRepository::class)->findOneByIdentifier(self::DOCUMENT));
    }

    public function testOnlyAnAddressOverHttpsWithAPathIsReadAsADocument(): void
    {
        $read = $this->documents([]);
        $this->client->loginUser($this->scene->user(self::DEVELOPER));

        foreach (['http://assistant.example/client.json', 'https://assistant.example', 'https://assistant.example/', 'https://user@assistant.example/client.json', 'https://assistant.example/client.json#x'] as $identifier) {
            $this->client->request('GET', '/oauth/authorize', ['client_id' => $identifier, 'redirect_uri' => self::CALLBACK, 'response_type' => 'code', 'code_challenge' => self::challenge(), 'code_challenge_method' => 'S256']);
            self::assertResponseStatusCodeSame(400);
        }
        self::assertCount(0, $read);
    }

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    private function register(array $metadata): array
    {
        $this->client->request('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($metadata, \JSON_THROW_ON_ERROR));

        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /**
     * What the addresses of the documents answer, in order; returns the
     * addresses that were read. The kernel is kept from one request to
     * the next, the client that answers with it.
     *
     * @param list<array<string, mixed>|MockResponse> $answers
     *
     * @return \ArrayObject<int, string>
     */
    private function documents(array $answers): \ArrayObject
    {
        $this->client->disableReboot();
        /** @var \ArrayObject<int, string> $read */
        $read = new \ArrayObject();
        $http = self::getContainer()->get('app.oauth.http_client');
        \assert($http instanceof MockHttpClient);
        $http->setResponseFactory(static function (string $method, string $url) use (&$answers, $read): MockResponse {
            $read->append($url);
            $answer = array_shift($answers) ?? new MockResponse('', ['http_code' => 500]);

            return $answer instanceof MockResponse ? $answer : new MockResponse(json_encode($answer, \JSON_THROW_ON_ERROR));
        });

        return $read;
    }
}
