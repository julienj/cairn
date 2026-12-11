<?php

declare(strict_types=1);

namespace App\Tests\Forge;

use App\Entity\Enum\JournalEntryType;
use App\Entity\JournalEntry;
use App\Tests\MessageHandler\Command\Forge\ForgeTestSupport;
use App\Tests\Scene\ShopScene;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * A deployment reported by a CI, end to end: the webhook answers at once,
 * the worker journals it on the issues the commits mention.
 */
final class DeploymentWebhookTest extends WebTestCase
{
    private const string SECRET = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2';
    private const string SHA = 'da1560886d4f094c3e6c9ef40349f7d38b5d27d7';

    private KernelBrowser $client;
    private ShopScene $scene;
    private EntityManagerInterface $entityManager;
    private InMemoryTransport $async;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->scene = ShopScene::load(self::getContainer());
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        (new ForgeTestSupport($this->entityManager))->link($this->scene->shop, secret: self::SECRET);
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        $this->async = $async;
        $this->async->reset();
    }

    /**
     * @param array<string, string> $fields
     */
    private function report(array $fields = [], string $token = self::SECRET): void
    {
        $fields += ['repository' => 'maison-dupont/shop', 'environment' => 'production', 'sha' => self::SHA, 'commits' => "fix(export): paginate (MD-SPT-4)\n\nCloses MD-SPT-1 and mentions NC-CAT-3."];
        $this->client->request('POST', '/webhook/deployment', $fields, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
    }

    private function work(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        foreach ($this->async->getSent() as $envelope) {
            $bus->dispatch($envelope->with(new ReceivedStamp('async')));
        }
        $this->async->reset();
    }

    private function deployments(string $key): int
    {
        return \count(array_filter(
            $this->entityManager->getRepository(JournalEntry::class)->findBy(['issue' => $this->scene->issue($key)]),
            static fn (JournalEntry $entry): bool => JournalEntryType::Deployed === $entry->getType(),
        ));
    }

    public function testADeploymentIsAcceptedAtOnceAndJournaledByTheWorker(): void
    {
        $this->report();

        self::assertResponseStatusCodeSame(202);
        self::assertSame([], $this->client->getResponse()->headers->getCookies(), 'no session for a CI');
        self::assertSame(0, $this->deployments('MD-SPT-4'), 'nothing written yet');

        $this->work();

        self::assertSame(1, $this->deployments('MD-SPT-4'));
        self::assertSame(1, $this->deployments('MD-SPT-1'));

        $this->report();
        $this->work();
        self::assertSame(1, $this->deployments('MD-SPT-4'), 'a job run twice');
    }

    public function testAWrongSecretAnUnlinkedRepositoryOrAnIncompleteReportIsRefused(): void
    {
        $this->report(token: str_repeat('0', 40));
        self::assertResponseStatusCodeSame(403);

        $this->report(['repository' => 'someone/else']);
        self::assertResponseStatusCodeSame(403);

        $this->report(['environment' => '']);
        self::assertResponseStatusCodeSame(400);

        $this->client->request('POST', '/webhook/deployment');
        self::assertResponseStatusCodeSame(406);
        self::assertSame([], $this->async->getSent());
    }
}
