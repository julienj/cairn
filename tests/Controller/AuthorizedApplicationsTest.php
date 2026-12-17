<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Enum\ApiTokenScope;
use App\Entity\Enum\OAuthResource;
use App\Tests\Controller\OAuth\OAuthTestCase;

final class AuthorizedApplicationsTest extends OAuthTestCase
{
    public function testWhatWasAuthorizedIsListedAndTakenBack(): void
    {
        $tokens = $this->authorized(self::DEVELOPER, $this->application(name: 'Assistant'), OAuthResource::Mcp, ApiTokenScope::Read);

        $crawler = $this->client->request('GET', '/account/applications');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Authorized applications');
        self::assertSelectorExists('nav a[href="/account/applications"]');
        self::assertCount(1, $crawler->filter('[data-test="authorized-application"]'));
        self::assertSelectorTextContains('[data-test="authorized-application"]', 'Assistant');
        self::assertSelectorTextContains('[data-test="authorized-application"]', 'Read');
        self::assertSelectorTextContains('[data-test="authorized-application"]', 'MCP server');
        self::assertSelectorTextContains('[data-test="authorized-application"]', 'registered itself');

        $this->client->submit($crawler->selectButton('Revoke')->form());
        self::assertResponseRedirects('/account/applications');
        $this->client->followRedirect();
        self::assertSelectorNotExists('[data-test="authorized-application"]');
        self::assertSelectorTextContains('body', 'No authorized application');

        $this->client->request('POST', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$tokens['access_token']]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testNobodyTakesBackWhatSomeoneElseAuthorized(): void
    {
        $this->authorized(self::DEVELOPER);
        $crawler = $this->client->request('GET', '/account/applications');
        $form = $crawler->selectButton('Revoke')->form();

        $this->client->loginUser($this->scene->user('thomas.girard@cairn.test'));
        $token = $this->client->request('GET', '/account/applications')->filter('input[name="_token"]');
        self::assertCount(0, $token, 'nothing of theirs to revoke');
        $this->client->request('POST', $form->getUri(), $form->getPhpValues());

        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());
        $this->client->loginUser($this->scene->user(self::DEVELOPER));
        self::assertCount(1, $this->client->request('GET', '/account/applications')->filter('[data-test="authorized-application"]'));
    }

    public function testThePageIsForWhoeverMayUseTheApi(): void
    {
        $this->client->loginUser($this->scene->user(self::CLIENT));

        $this->client->request('GET', '/account');
        self::assertSelectorNotExists('a[href="/account/applications"]');
        $this->client->request('GET', '/account/applications');
        self::assertResponseStatusCodeSame(403);
    }
}
