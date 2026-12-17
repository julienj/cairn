<?php

declare(strict_types=1);

namespace App\Tests\Controller\OAuth;

final class MetadataTest extends OAuthTestCase
{
    public function testWhoeverComesWithoutATokenIsToldWhereToAskForOne(): void
    {
        $this->client->request('POST', '/mcp');

        self::assertResponseStatusCodeSame(401);
        self::assertSame('Bearer resource_metadata="http://localhost/.well-known/oauth-protected-resource/mcp"', $this->client->getResponse()->headers->get('WWW-Authenticate'));

        $this->client->request('GET', '/api/me');
        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('/.well-known/oauth-protected-resource/api', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testEachResourceNamesItsAuthorizationServer(): void
    {
        $this->client->request('GET', '/.well-known/oauth-protected-resource/mcp');

        self::assertResponseIsSuccessful();
        $metadata = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('http://localhost/mcp', $metadata['resource']);
        self::assertSame(['http://localhost'], $metadata['authorization_servers']);
        self::assertSame(['read', 'write'], $metadata['scopes_supported']);
        self::assertSame(['header'], $metadata['bearer_methods_supported']);

        $this->client->request('GET', '/.well-known/oauth-protected-resource/api');
        self::assertResponseIsSuccessful();
        self::assertSame('http://localhost/api', json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['resource']);
    }

    public function testTheAuthorizationServerSaysHowToAsk(): void
    {
        foreach (['/.well-known/oauth-authorization-server', '/.well-known/openid-configuration'] as $address) {
            $this->client->request('GET', $address);

            self::assertResponseIsSuccessful();
            self::assertSame('*', $this->client->getResponse()->headers->get('Access-Control-Allow-Origin'));
            $metadata = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame('http://localhost', $metadata['issuer']);
            self::assertSame('http://localhost/oauth/authorize', $metadata['authorization_endpoint']);
            self::assertSame('http://localhost/oauth/token', $metadata['token_endpoint']);
            self::assertSame('http://localhost/oauth/register', $metadata['registration_endpoint']);
            self::assertSame('http://localhost/oauth/revoke', $metadata['revocation_endpoint']);
            self::assertSame(['S256'], $metadata['code_challenge_methods_supported']);
            self::assertTrue($metadata['client_id_metadata_document_supported']);
            self::assertTrue($metadata['authorization_response_iss_parameter_supported']);
        }
    }

    public function testAPageOfAnotherSiteMayCallTheTokenEndpointAndNothingElse(): void
    {
        $this->client->request('OPTIONS', '/oauth/token', server: ['HTTP_ORIGIN' => 'https://assistant.example']);
        self::assertResponseStatusCodeSame(204);
        self::assertSame('*', $this->client->getResponse()->headers->get('Access-Control-Allow-Origin'));

        $this->client->loginUser($this->scene->user(self::DEVELOPER));
        $this->client->request('GET', '/oauth/authorize', $this->request($this->application()), server: ['HTTP_ORIGIN' => 'https://assistant.example']);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->client->getResponse()->headers->has('Access-Control-Allow-Origin'));
        self::assertSame('DENY', $this->client->getResponse()->headers->get('X-Frame-Options'));
    }
}
