<?php

declare(strict_types=1);

namespace App\Tests\Forge;

use App\Entity\Enum\Forge;
use App\Forge\DeploymentRequestParser;
use App\Forge\Event\DeploymentReceived;
use App\Tests\MessageHandler\Command\Forge\ForgeTestSupport;
use App\Tests\Security\AccessFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * What the parser makes of what a CI reports; the route and the worker are
 * covered end to end by DeploymentWebhookTest.
 */
final class DeploymentRequestParserTest extends KernelTestCase
{
    private const string SHA = 'da1560886d4f094c3e6c9ef40349f7d38b5d27d7';

    private DeploymentRequestParser $parser;
    private AccessFixtures $access;
    private ForgeTestSupport $forge;
    private string $secret;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->parser = self::getContainer()->get(DeploymentRequestParser::class);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->access = new AccessFixtures($entityManager);
        $this->forge = new ForgeTestSupport($entityManager);
        $this->secret = str_repeat('ab', 20);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function request(array $fields = [], ?string $token = null, bool $json = false): Request
    {
        $fields += ['repository' => 'maison-dupont/shop', 'environment' => 'production', 'sha' => self::SHA, 'url' => 'https://shop.example', 'commits' => 'fix export MD-SPT-4'];
        $server = ['HTTP_AUTHORIZATION' => 'Bearer '.($token ?? $this->secret)];

        return $json
            ? Request::create('/webhook/deployment', 'POST', server: $server + ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($fields))
            : Request::create('/webhook/deployment', 'POST', $fields, server: $server);
    }

    public function testADeploymentBecomesOneEventPerLinkThatAcceptsTheSecret(): void
    {
        $shop = $this->forge->link($this->access->shop, secret: $this->secret);
        $this->forge->link($this->access->otherProject, secret: $this->secret);
        $this->forge->link($this->access->intranet, secret: str_repeat('cd', 20));

        $events = $this->events($this->request());

        self::assertCount(2, $events, 'the shop and the other project share the secret, the intranet does not');
        self::assertSame($shop->getId(), $events[0]->codeRepositoryId);
        self::assertSame('production', $events[0]->environment);
        self::assertSame(self::SHA, $events[0]->sha);
        self::assertSame('https://shop.example', $events[0]->url);
        self::assertSame('fix export MD-SPT-4', $events[0]->commits);
    }

    public function testAnyForgeLinkedToThePathIsMatched(): void
    {
        $this->forge->link($this->access->shop, secret: $this->secret, forge: Forge::GitHub);

        self::assertCount(1, $this->events($this->request()));
    }

    public function testJsonIsReadAsAFormIs(): void
    {
        $this->forge->link($this->access->shop, secret: $this->secret);

        $events = $this->events($this->request(['sha' => strtoupper(self::SHA)], json: true));

        self::assertSame(self::SHA, $events[0]->sha, 'a sha is lower-cased');
    }

    #[TestWith(['wrong'])]
    #[TestWith([''])]
    #[TestWith(['0000000000000000000000000000000000000000'])]
    public function testAMissingMalformedOrWrongSecretIsRefused(string $token): void
    {
        $this->forge->link($this->access->shop, secret: $this->secret);

        $this->expectRefusal(403, fn () => $this->parser->parse($this->request(token: $token), ''));
    }

    public function testAnUnlinkedRepositoryIsRefused(): void
    {
        $this->forge->link($this->access->shop, secret: $this->secret);

        $this->expectRefusal(403, fn () => $this->parser->parse($this->request(['repository' => 'someone/else']), ''));
        $this->expectRefusal(403, fn () => $this->parser->parse($this->request(['repository' => ['not', 'a', 'path']]), ''));
    }

    public function testAMalformedSecretIsRefusedBeforeTheBodyIsRead(): void
    {
        $this->forge->link($this->access->shop, secret: $this->secret);
        $request = Request::create('/webhook/deployment', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer wrong', 'CONTENT_TYPE' => 'application/json'], content: '{not json');

        $this->expectRefusal(403, fn () => $this->parser->parse($request, ''));
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[TestWith([['environment' => '']])]
    #[TestWith([['environment' => ['a']]])]
    #[TestWith([['sha' => '']])]
    #[TestWith([['sha' => 'main']])]
    #[TestWith([['sha' => 'abc1234; rm -rf /']])]
    public function testAnEnvironmentAndACommitAreRequired(array $fields): void
    {
        $this->forge->link($this->access->shop, secret: $this->secret);

        $this->expectRefusal(400, fn () => $this->parser->parse($this->request($fields), ''));
    }

    public function testWhatTheCiSendsIsTamedNotTrusted(): void
    {
        $this->forge->link($this->access->shop, secret: $this->secret);

        $events = $this->events($this->request(['url' => 'javascript:alert(1)', 'environment' => "prod\0uction", 'commits' => str_repeat('x', 200000)]));

        self::assertSame('', $events[0]->url, 'an address of the web only');
        self::assertSame('production', $events[0]->environment);
        self::assertSame(100000, \strlen($events[0]->commits));
    }

    public function testAnotherMethodOrNoAuthorizationDoesNotMatch(): void
    {
        $this->expectRefusal(406, fn () => $this->parser->parse(Request::create('/webhook/deployment', 'GET'), ''));
        $this->expectRefusal(406, fn () => $this->parser->parse(Request::create('/webhook/deployment', 'POST', ['repository' => 'a/b']), ''));
    }

    /**
     * @return list<DeploymentReceived>
     */
    private function events(Request $request): array
    {
        $events = $this->parser->parse($request, '');
        self::assertIsArray($events);
        self::assertContainsOnlyInstancesOf(DeploymentReceived::class, $events);

        return array_values($events);
    }

    private function expectRefusal(int $status, callable $call): void
    {
        try {
            $call();
            self::fail('The delivery was not refused.');
        } catch (RejectWebhookException $e) {
            self::assertSame($status, $e->getStatusCode());
        }
    }
}
