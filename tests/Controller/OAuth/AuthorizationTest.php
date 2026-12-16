<?php

declare(strict_types=1);

namespace App\Tests\Controller\OAuth;

use App\Entity\Enum\ApiTokenScope;
use App\Entity\Enum\OAuthResource;
use App\Entity\OAuthAuthorizationCode;
use App\Factory\UserFactory;
use App\Message\Command\OAuth\CreateOAuthClient;
use App\Message\Command\OAuth\NewOAuthClient;
use App\Message\CommandBus;
use App\Repository\OAuthAuthorizationCodeRepository;

final class AuthorizationTest extends OAuthTestCase
{
    public function testWhoeverIsNotSignedInGoesThroughTheSignInPageAndComesBack(): void
    {
        UserFactory::new()->internal()->create(['email' => 'lea@cairn.test']);
        $application = $this->application();
        // The address a person comes back to is the one they asked, its parameters in order.
        $parameters = $this->request($application);
        ksort($parameters);
        $query = http_build_query($parameters);

        $this->client->request('GET', '/oauth/authorize?'.$query);
        self::assertResponseRedirects('/login');

        $this->client->followRedirect();
        $this->client->submitForm('Sign in', ['email' => 'lea@cairn.test', 'password' => UserFactory::DEFAULT_PASSWORD]);
        self::assertResponseRedirects('http://localhost/oauth/authorize?'.$query);

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test="oauth-client"]', 'Authorize Assistant?');
    }

    public function testThePersonReadsWhoAsksAndWhereTheAnswerGoes(): void
    {
        $this->client->loginUser($this->scene->user(self::DEVELOPER));

        $this->client->request('GET', '/oauth/authorize', $this->request($this->application(), ['resource' => 'http://localhost/mcp']));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test="oauth-destination"]', 'app.example');
        self::assertSelectorTextContains('form', 'MCP server');
        self::assertSelectorTextContains('form', 'Nobody of your instance vouches for this application');
        self::assertSelectorTextContains('form', 'Nadia Benali');
    }

    public function testAnApplicationOfTheAdministrationIsVouchedFor(): void
    {
        $new = self::getContainer()->get(CommandBus::class)->dispatch(new CreateOAuthClient('Chat', [self::CALLBACK]));
        \assert($new instanceof NewOAuthClient);
        $this->client->loginUser($this->scene->user(self::DEVELOPER));

        $this->client->request('GET', '/oauth/authorize', $this->request($new->client));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextNotContains('form', 'Nobody of your instance vouches');
    }

    public function testAgreeingSendsACodeBackWithTheStateAndTheIssuer(): void
    {
        $application = $this->application();

        $answer = $this->consent(self::DEVELOPER, $application, ['resource' => 'http://localhost/mcp']);

        self::assertStringStartsWith(self::CALLBACK.'?', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame('xyz', $answer['state']);
        self::assertSame('http://localhost', $answer['iss']);
        self::assertMatchesRegularExpression('/^cairn_oac_[0-9a-f]{64}$/', $answer['code']);
        $code = self::getContainer()->get(OAuthAuthorizationCodeRepository::class)->findOneBySecret($answer['code']);
        self::assertInstanceOf(OAuthAuthorizationCode::class, $code);
        self::assertSame(self::DEVELOPER, $code->getUser()->getEmail());
        self::assertSame(ApiTokenScope::Write, $code->getScope());
        self::assertSame(OAuthResource::Mcp, $code->getResource());
    }

    public function testThePersonMayGiveLessThanWhatIsAsked(): void
    {
        $answer = $this->consent(self::DEVELOPER, $this->application(), grant: 'read');

        self::assertSame(ApiTokenScope::Read, self::getContainer()->get(OAuthAuthorizationCodeRepository::class)->findOneBySecret($answer['code'])?->getScope());
    }

    public function testNobodyGivesMoreThanWhatIsAsked(): void
    {
        $application = $this->application();
        $this->client->loginUser($this->scene->user(self::DEVELOPER));
        $crawler = $this->client->request('GET', '/oauth/authorize', $this->request($application, ['scope' => 'read']));
        self::assertSelectorNotExists('input[name="grant"]');

        $form = $crawler->selectButton('Authorize')->form();
        $this->client->request('POST', '/oauth/authorize', $form->getPhpValues() + ['decision' => 'allow', 'grant' => 'write']);

        $answer = $this->answer();
        self::assertSame(ApiTokenScope::Read, self::getContainer()->get(OAuthAuthorizationCodeRepository::class)->findOneBySecret($answer['code'])?->getScope());
    }

    public function testRefusingIsToldToTheApplication(): void
    {
        $answer = $this->consent(self::DEVELOPER, $this->application(), decision: 'Refuse');

        self::assertSame('access_denied', $answer['error']);
        self::assertSame('xyz', $answer['state']);
        self::assertArrayNotHasKey('code', $answer);
    }

    public function testAnExternalUserAuthorizesNothing(): void
    {
        $application = $this->application();
        $this->client->loginUser($this->scene->user(self::CLIENT));

        $this->client->request('GET', '/oauth/authorize', $this->request($application));
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('[data-test="oauth-refused"]', 'Only internal users');

        $this->client->request('POST', '/oauth/authorize', $this->request($application) + ['decision' => 'allow', '_token' => 'csrf-token'], server: ['HTTP_COOKIE' => 'csrf-token=csrf-token']);
        self::assertFalse($this->client->getResponse()->isRedirection());
        self::assertCount(0, self::getContainer()->get(OAuthAuthorizationCodeRepository::class)->findAll());
    }

    public function testAnAnswerNeverGoesToAnAddressThatIsNotOfTheApplication(): void
    {
        $application = $this->application();
        $this->client->loginUser($this->scene->user(self::DEVELOPER));

        foreach ([
            ['redirect_uri' => 'https://evil.example/callback'],
            ['redirect_uri' => self::CALLBACK.'/more'],
            ['client_id' => 'cairn_app_unknown'],
        ] as $with) {
            $this->client->request('GET', '/oauth/authorize', $this->request($application, $with));

            self::assertResponseStatusCodeSame(400);
            self::assertSelectorTextContains('[data-test="oauth-refused"]', 'Nothing was authorized');
        }
    }

    public function testARequestThatIsNotWellMadeIsRefusedToTheApplication(): void
    {
        $application = $this->application();
        $this->client->loginUser($this->scene->user(self::DEVELOPER));

        foreach ([
            'unsupported_response_type' => ['response_type' => 'token'],
            'invalid_request' => ['code_challenge_method' => 'plain'],
            'invalid_scope' => ['scope' => 'read admin'],
            'invalid_target' => ['resource' => 'https://elsewhere.example/mcp'],
        ] as $error => $with) {
            $this->client->request('GET', '/oauth/authorize', $this->request($application, $with));

            $answer = $this->answer();
            self::assertSame($error, $answer['error']);
            self::assertSame('xyz', $answer['state']);
            self::assertSame('http://localhost', $answer['iss']);
        }
    }

    public function testATokenOfTheFormIsNeededToAgree(): void
    {
        $application = $this->application();
        $this->client->loginUser($this->scene->user(self::DEVELOPER));
        $this->client->request('GET', '/oauth/authorize', $this->request($application));

        $this->client->request('POST', '/oauth/authorize', $this->request($application) + ['decision' => 'allow', '_token' => 'forged']);

        self::assertFalse($this->client->getResponse()->isRedirection());
        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());
    }

    public function testAToolOfTheCommandLineIsAnsweredOnWhateverPortItListensTo(): void
    {
        $application = $this->application(['http://127.0.0.1/callback']);

        $answer = $this->consent(self::DEVELOPER, $application, ['redirect_uri' => 'http://127.0.0.1:53112/callback']);

        self::assertStringStartsWith('http://127.0.0.1:53112/callback?', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertArrayHasKey('code', $answer);
    }
}
