<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Enum\ApiTokenScope;
use App\Entity\Enum\OAuthResource;
use App\Factory\UserFactory;
use App\Message\Command\OAuth\DeleteOAuthClient;
use App\Message\Command\User\UpdateUser;
use App\Message\CommandBus;
use App\Repository\OAuthGrantRepository;
use App\Tests\Api\Mcp\McpTestCase;
use App\Tests\OAuth\AuthorizesApplications;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * The API and the MCP server, called by an application its user
 * authorized: the token of one does not open the other.
 */
final class ApplicationAccessTest extends McpTestCase
{
    use AuthorizesApplications;
    use ClockSensitiveTrait;

    public function testAnAuthorizedApplicationSpeaksForItsUser(): void
    {
        $tokens = $this->authorized(self::DEVELOPER, scope: ApiTokenScope::Read);

        $me = $this->api('GET', '/api/me', $tokens['access_token']);

        self::assertResponseIsSuccessful();
        self::assertSame(self::DEVELOPER, $me['email']);
        self::assertSame('read', $me['scope']);

        $this->api('POST', '/api/issues/MD-SPT-1/comments', $tokens['access_token'], ['body' => 'Looking into it.']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testATokenOpensTheResourceItWasAskedForOnly(): void
    {
        $api = $this->authorized(self::DEVELOPER, resource: OAuthResource::Api)['access_token'];
        $mcp = $this->authorized(self::DEVELOPER, resource: OAuthResource::Mcp)['access_token'];

        $this->api('GET', '/api/me', $mcp);
        self::assertResponseStatusCodeSame(401);
        $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']], $api);
        self::assertResponseStatusCodeSame(401);

        $this->api('GET', '/api/me', $api);
        self::assertResponseIsSuccessful();
        self::assertContains('add_comment', $this->tools($mcp));
    }

    public function testAnAssistantAuthorizedToReadIsOfferedNoToolThatWrites(): void
    {
        $secret = $this->authorized(self::DEVELOPER, resource: OAuthResource::Mcp, scope: ApiTokenScope::Read)['access_token'];

        $tools = $this->tools($secret);

        self::assertContains('get_issue', $tools);
        self::assertNotContains('add_comment', $tools);
        self::assertArrayHasKey('error', $this->rpc('tools/call', ['name' => 'add_comment', 'arguments' => ['key' => 'MD-SPT-1', 'body' => 'Hello']], $secret));
    }

    public function testAnAccessTokenLastsAnHour(): void
    {
        self::mockTime('2026-03-03 10:00:00');
        $secret = $this->authorized(self::DEVELOPER)['access_token'];

        self::mockTime('2026-03-03 10:59:59');
        $this->api('GET', '/api/me', $secret);
        self::assertResponseIsSuccessful();
        self::getContainer()->get('doctrine')->getManager()->clear();
        $grant = self::getContainer()->get(OAuthGrantRepository::class)->findAll()[0];
        self::assertEquals(new \DateTimeImmutable('2026-03-03 10:59:59'), $grant->getLastUsedAt());

        self::mockTime('2026-03-03 11:00:00');
        $this->api('GET', '/api/me', $secret);
        self::assertResponseStatusCodeSame(401);
    }

    public function testWhatAnAccountAuthorizedEndsWithItsRightToTheApi(): void
    {
        $commands = self::getContainer()->get(CommandBus::class);
        $user = UserFactory::new()->internal()->create();
        $userId = (int) $user->getId();
        $secret = $this->authorized($user)['access_token'];

        $commands->dispatch(new UpdateUser($userId, internal: false));
        $this->api('GET', '/api/me', $secret);
        self::assertResponseStatusCodeSame(401);

        $commands->dispatch(new UpdateUser($userId, internal: true));
        $this->api('GET', '/api/me', $secret);
        self::assertResponseStatusCodeSame(401, 'becoming internal again brings nothing back');
    }

    public function testDeletingAnApplicationEndsWhatWasAuthorizedToIt(): void
    {
        $application = $this->application();
        $secret = $this->authorized(self::DEVELOPER, $application)['access_token'];

        self::getContainer()->get(CommandBus::class)->dispatch(new DeleteOAuthClient((int) $application->getId()));

        $this->api('GET', '/api/me', $secret);
        self::assertResponseStatusCodeSame(401);
    }
}
