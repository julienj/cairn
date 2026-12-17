<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\Enum\OAuthClientOrigin;
use App\Repository\OAuthClientRepository;
use App\Repository\OAuthGrantRepository;
use App\Tests\Controller\OAuth\OAuthTestCase;

final class ApplicationTest extends OAuthTestCase
{
    private const string ADMIN = 'julie.admin@cairn.test';

    public function testAnAdministratorDeclaresAnApplicationAndReadsItsSecretOnce(): void
    {
        $this->client->loginUser($this->scene->user(self::ADMIN));
        $crawler = $this->client->request('GET', '/admin/applications');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('nav a[href="/admin/applications"]');

        $crawler = $this->client->click($crawler->selectLink('Declare an application')->link());
        $this->client->submit($crawler->selectButton('Create')->form(), [
            'application[name]' => 'Chat plugin',
            'application[redirectUris]' => "https://chat.example/oauth/callback\n\nhttps://chat.example/oauth/other\n",
        ]);
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        $secret = $crawler->filter('[data-test="oauth-client-secret"]')->text();
        self::assertMatchesRegularExpression('/^cairn_ocs_[0-9a-f]{64}$/', $secret);
        $application = self::getContainer()->get(OAuthClientRepository::class)->findOneByIdentifier($crawler->filter('[data-test="oauth-client-id"]')->text());
        self::assertNotNull($application);
        self::assertSame(OAuthClientOrigin::Admin, $application->getOrigin());
        self::assertSame(['https://chat.example/oauth/callback', 'https://chat.example/oauth/other'], $application->getRedirectUris());
        self::assertTrue($application->holdsSecret($secret));

        $crawler = $this->client->request('GET', '/admin/applications/'.$application->getId());
        self::assertSelectorNotExists('[data-test="oauth-client-secret"]');
        self::assertStringNotContainsString($secret, (string) $this->client->getResponse()->getContent());

        $this->client->submit($crawler->selectButton('Save')->form(), ['application[name]' => 'Chat', 'application[redirectUris]' => 'https://chat.example/oauth/callback']);
        self::assertResponseRedirects('/admin/applications/'.$application->getId());
        self::getContainer()->get('doctrine')->getManager()->clear();
        $application = self::getContainer()->get(OAuthClientRepository::class)->find($application->getId());
        self::assertSame('Chat', $application?->getName());
        self::assertSame(['https://chat.example/oauth/callback'], $application->getRedirectUris());
    }

    public function testAnAddressThatIsNotOneToAnswerAtIsRefused(): void
    {
        $this->client->loginUser($this->scene->user(self::ADMIN));
        $crawler = $this->client->request('GET', '/admin/applications/new');

        $this->client->submit($crawler->selectButton('Create')->form(), ['application[name]' => 'Chat', 'application[redirectUris]' => 'http://chat.example/callback']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'http://chat.example/callback is not an address');
        self::assertCount(0, self::getContainer()->get(OAuthClientRepository::class)->findAll());
    }

    public function testAnApplicationThatRegisteredItselfIsReadAndDeletedWithWhatWasAuthorizedToIt(): void
    {
        $application = $this->application(name: 'Assistant');
        $this->authorized(self::DEVELOPER, $application);
        $this->client->loginUser($this->scene->user(self::ADMIN));

        $this->client->request('GET', '/admin/applications');
        self::assertSelectorTextContains('table', 'Assistant');
        self::assertSelectorTextContains('table', 'Registered itself');
        self::assertSelectorTextContains('table', '1 authorization');

        $crawler = $this->client->request('GET', '/admin/applications/'.$application->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name="application[name]"]');
        $this->client->request('POST', '/admin/applications/'.$application->getId(), ['application' => ['name' => 'Renamed', 'redirectUris' => 'https://evil.example/']]);
        self::getContainer()->get('doctrine')->getManager()->clear();
        self::assertSame('Assistant', self::getContainer()->get(OAuthClientRepository::class)->find($application->getId())?->getName());

        $crawler = $this->client->request('GET', '/admin/applications/'.$application->getId());
        $this->client->submit($crawler->selectButton('Delete the application')->form());
        self::assertResponseRedirects('/admin/applications');
        self::assertCount(0, self::getContainer()->get(OAuthClientRepository::class)->findAll());
        self::assertCount(0, self::getContainer()->get(OAuthGrantRepository::class)->findAll());
    }

    public function testThePagesAreTheAdministrators(): void
    {
        $this->client->loginUser($this->scene->user(self::DEVELOPER));

        $this->client->request('GET', '/admin/applications');

        self::assertResponseStatusCodeSame(403);
    }
}
