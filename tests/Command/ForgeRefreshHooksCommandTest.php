<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\CodeRepository;
use App\Entity\Project;
use App\Forge\GitLab\GitLabApi;
use App\Tests\MessageHandler\Command\Forge\ForgeTestSupport;
use App\Tests\Security\AccessFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class ForgeRefreshHooksCommandTest extends KernelTestCase
{
    private CommandTester $tester;
    private EntityManagerInterface $entityManager;
    private ForgeTestSupport $forge;
    private AccessFixtures $access;
    /** @var list<MockResponse> */
    private array $responses = [];
    private MockHttpClient $client;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->forge = new ForgeTestSupport($this->entityManager);
        $this->access = new AccessFixtures($this->entityManager);
        $this->tester = new CommandTester((new Application($kernel))->find('app:forge:refresh-hooks'));
    }

    private function gitlab(string $token, MockResponse ...$responses): void
    {
        $this->responses = array_values($responses);
        $this->client = new MockHttpClient($this->responses);
        self::getContainer()->set(GitLabApi::class, new GitLabApi($this->client, self::getContainer()->get(UrlGeneratorInterface::class), 'https://gitlab.test/', $token, 'https://cairn.test'));
    }

    private function installed(string $path, string $hookId, Project $project): CodeRepository
    {
        $repository = $this->forge->link($project, $path, secret: str_repeat('ab', 20));
        $repository->markInstalled($hookId);
        $this->entityManager->flush();

        return $repository;
    }

    public function testEachHookInstalledByCairnIsWrittenAgainWithItsSecret(): void
    {
        $this->installed('maison-dupont/shop', '42', $this->access->shop);
        $this->forge->link($this->access->intranet, 'maison-dupont/intranet');
        $this->gitlab('glpat-test', new MockResponse('{}'));

        $exitCode = $this->tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode, $this->tester->getDisplay());
        self::assertSame(1, $this->client->getRequestsCount(), 'the hook added by hand is left alone');
        self::assertSame('PUT', $this->responses[0]->getRequestMethod());
        self::assertSame('https://gitlab.test/api/v4/projects/maison-dupont%2Fshop/hooks/42', $this->responses[0]->getRequestUrl());
        $body = json_decode((string) $this->responses[0]->getRequestOptions()['body'], true);
        self::assertTrue($body['deployment_events']);
        self::assertSame(str_repeat('ab', 20), $body['token']);
        self::assertStringContainsString('1 webhook(s) rewritten', $this->tester->getDisplay());
    }

    public function testWithoutAnInstanceTokenNothingIsCalled(): void
    {
        $this->installed('maison-dupont/shop', '42', $this->access->shop);
        $this->gitlab('');

        self::assertSame(Command::SUCCESS, $this->tester->execute([]));
        self::assertSame(0, $this->client->getRequestsCount());
        self::assertStringContainsString('1 skipped', $this->tester->getDisplay());
    }

    public function testARefusalFailsTheCommandAndTheOthersAreStillWritten(): void
    {
        $this->installed('maison-dupont/shop', '42', $this->access->shop);
        $this->installed('maison-dupont/intranet', '43', $this->access->intranet);
        $this->gitlab('glpat-test', new MockResponse('{"message":"403"}', ['http_code' => 403]), new MockResponse('{}'));

        self::assertSame(Command::FAILURE, $this->tester->execute([]));
        self::assertStringContainsString('1 webhook(s) rewritten', $this->tester->getDisplay());
        self::assertStringContainsString('maison-dupont/intranet', $this->tester->getDisplay(), 'the refusal names the repository');
    }
}
