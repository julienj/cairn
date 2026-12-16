<?php

declare(strict_types=1);

namespace App\Tests\Controller\OAuth;

use App\Entity\Enum\ApiTokenScope;
use App\Entity\Enum\OAuthResource;
use App\Message\Command\OAuth\CreateOAuthClient;
use App\Message\Command\OAuth\NewOAuthClient;
use App\Message\Command\User\UpdateUser;
use App\Message\CommandBus;
use App\Repository\OAuthGrantRepository;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class TokenTest extends OAuthTestCase
{
    use ClockSensitiveTrait;

    public function testACodeBecomesAPairOfTokens(): void
    {
        $application = $this->application();
        $answer = $this->consent(self::DEVELOPER, $application, grant: 'read');

        $tokens = $this->exchange($application, $answer['code']);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertMatchesRegularExpression('/^cairn_oat_[0-9a-f]{64}$/', $tokens['access_token']);
        self::assertMatchesRegularExpression('/^cairn_ort_[0-9a-f]{64}$/', $tokens['refresh_token']);
        self::assertSame('Bearer', $tokens['token_type']);
        self::assertSame(3600, $tokens['expires_in']);
        self::assertSame('read', $tokens['scope']);
        $grants = self::getContainer()->get(OAuthGrantRepository::class)->findByUser($this->scene->user(self::DEVELOPER));
        self::assertCount(1, $grants);
        self::assertSame(ApiTokenScope::Read, $grants[0]->getScope());
        self::assertSame(OAuthResource::Api, $grants[0]->getResource());
    }

    public function testACodeIsGoodForWhoeverHoldsItsVerifierOnly(): void
    {
        $application = $this->application();
        $other = $this->application(name: 'Other');

        foreach ([
            'invalid_grant' => ['code_verifier' => 'another-verifier-long-enough-to-be-one-0123456789'],
            'invalid_client' => ['client_id' => $other->getIdentifier()],
            'invalid_target' => ['resource' => 'http://localhost/mcp'],
            'invalid_request' => ['code_verifier' => ''],
        ] as $error => $with) {
            $answer = $this->consent(self::DEVELOPER, $application);

            self::assertSame($error, $this->exchange($application, $answer['code'], $with)['error']);
            self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());
        }

        $answer = $this->consent(self::DEVELOPER, $application);
        self::assertSame('invalid_grant', $this->exchange($application, $answer['code'], ['redirect_uri' => 'https://app.example/other'])['error']);
        self::assertSame('invalid_grant', $this->exchange($application, 'cairn_oac_'.str_repeat('0', 64))['error']);
        self::assertSame('unsupported_grant_type', $this->token(['grant_type' => 'password'])['error']);
        self::assertCount(0, self::getContainer()->get(OAuthGrantRepository::class)->findByUser($this->scene->user(self::DEVELOPER)));
    }

    public function testACodeExpiresAfterAMinute(): void
    {
        self::mockTime('2026-03-03 10:00:00');
        $application = $this->application();
        $answer = $this->consent(self::DEVELOPER, $application);

        self::mockTime('2026-03-03 10:01:01');

        self::assertSame('invalid_grant', $this->exchange($application, $answer['code'])['error']);
    }

    public function testACodeShownTwiceEndsWhatItBecame(): void
    {
        $application = $this->application();
        $answer = $this->consent(self::DEVELOPER, $application);
        $tokens = $this->exchange($application, $answer['code']);

        self::assertSame('invalid_grant', $this->exchange($application, $answer['code'])['error']);

        self::assertCount(0, self::getContainer()->get(OAuthGrantRepository::class)->findByUser($this->scene->user(self::DEVELOPER)));
        $this->client->request('GET', '/api/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$tokens['access_token']]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testRefreshingGivesTheNextPairAndRetiresTheFormer(): void
    {
        $application = $this->application();
        $first = $this->authorized(self::DEVELOPER, $application, scope: ApiTokenScope::Read);

        $second = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => $application->getIdentifier()]);

        self::assertResponseIsSuccessful();
        self::assertNotSame($first['access_token'], $second['access_token']);
        self::assertNotSame($first['refresh_token'], $second['refresh_token']);
        self::assertSame('read', $second['scope']);
        $this->client->request('GET', '/api/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$first['access_token']]);
        self::assertResponseStatusCodeSame(401);
        $this->client->request('GET', '/api/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$second['access_token']]);
        self::assertResponseIsSuccessful();
    }

    public function testARefreshTokenShownTwiceEndsTheAuthorization(): void
    {
        $application = $this->application();
        $first = $this->authorized(self::DEVELOPER, $application);
        $refresh = ['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => $application->getIdentifier()];
        $second = $this->token($refresh);

        self::assertSame('invalid_grant', $this->token($refresh)['error']);

        self::assertSame('invalid_grant', $this->token(['refresh_token' => $second['refresh_token']] + $refresh)['error']);
        $this->client->request('GET', '/api/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$second['access_token']]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testARefreshTokenAsksForNoMoreAndLastsThirtyDaysFromItsLastUse(): void
    {
        self::mockTime('2026-03-03 10:00:00');
        $application = $this->application();
        $tokens = $this->authorized(self::DEVELOPER, $application, scope: ApiTokenScope::Read);
        $refresh = ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $application->getIdentifier()];

        self::assertSame('invalid_scope', $this->token($refresh + ['scope' => 'read write'])['error']);
        self::assertSame('invalid_client', $this->token(['client_id' => 'cairn_app_other'] + $refresh)['error']);

        self::mockTime('2026-04-02 10:00:01');
        self::assertSame('invalid_grant', $this->token($refresh)['error']);
    }

    public function testAnAccountThatMayNoLongerUseTheApiGetsNoToken(): void
    {
        $application = $this->application();
        $tokens = $this->authorized(self::DEVELOPER, $application);

        self::getContainer()->get(CommandBus::class)->dispatch(new UpdateUser((int) $this->scene->user(self::DEVELOPER)->getId(), active: false));

        self::assertSame('invalid_grant', $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $application->getIdentifier()])['error']);
        self::assertCount(0, self::getContainer()->get(OAuthGrantRepository::class)->findByUser($this->scene->user(self::DEVELOPER)), 'what a deactivated account authorized is gone for good');
    }

    public function testAnApplicationOfTheAdministrationShowsItsSecret(): void
    {
        $new = self::getContainer()->get(CommandBus::class)->dispatch(new CreateOAuthClient('Chat', [self::CALLBACK]));
        \assert($new instanceof NewOAuthClient);
        $identifier = $new->client->getIdentifier();

        $answer = $this->consent(self::DEVELOPER, $new->client);
        self::assertSame('invalid_client', $this->exchange($new->client, $answer['code'])['error']);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('invalid_client', $this->exchange($new->client, $answer['code'], ['client_secret' => 'cairn_ocs_'.str_repeat('0', 64)])['error']);

        $tokens = $this->exchange($new->client, $answer['code'], ['client_secret' => $new->secret]);
        self::assertResponseIsSuccessful();

        $basic = ['HTTP_AUTHORIZATION' => 'Basic '.base64_encode($identifier.':'.$new->secret)];
        $next = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']], $basic);
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('access_token', $next);
    }

    public function testATokenGivenUpEndsItsAuthorization(): void
    {
        $application = $this->application();
        $tokens = $this->authorized(self::DEVELOPER, $application);

        $this->client->request('POST', '/oauth/revoke', ['token' => 'cairn_ort_'.str_repeat('0', 64)]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, self::getContainer()->get(OAuthGrantRepository::class)->findByUser($this->scene->user(self::DEVELOPER)));

        $this->client->request('POST', '/oauth/revoke', ['token' => $tokens['refresh_token'], 'client_id' => $application->getIdentifier()]);
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/api/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$tokens['access_token']]);
        self::assertResponseStatusCodeSame(401);
        self::assertCount(0, self::getContainer()->get(OAuthGrantRepository::class)->findByUser($this->scene->user(self::DEVELOPER)));
    }

    public function testOnlyAnApplicationThatShowsItsSecretGivesUpItsTokens(): void
    {
        $new = self::getContainer()->get(CommandBus::class)->dispatch(new CreateOAuthClient('Chat', [self::CALLBACK]));
        \assert($new instanceof NewOAuthClient);
        $answer = $this->consent(self::DEVELOPER, $new->client);
        $tokens = $this->exchange($new->client, $answer['code'], ['client_secret' => $new->secret]);

        $this->client->request('POST', '/oauth/revoke', ['token' => $tokens['access_token'], 'client_id' => $new->client->getIdentifier()]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, self::getContainer()->get(OAuthGrantRepository::class)->findByUser($this->scene->user(self::DEVELOPER)));

        $this->client->request('POST', '/oauth/revoke', ['token' => $tokens['access_token'], 'client_id' => $new->client->getIdentifier(), 'client_secret' => $new->secret]);
        self::assertCount(0, self::getContainer()->get(OAuthGrantRepository::class)->findByUser($this->scene->user(self::DEVELOPER)));
    }

    public function testTheTokenEndpointIsHeldToAPace(): void
    {
        self::getContainer()->get('limiter.oauth')->create('127.0.0.1')->consume(120);

        $this->client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => 'x']);

        self::assertResponseStatusCodeSame(429);
    }
}
