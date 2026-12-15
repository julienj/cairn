<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\Command\Webhook;

use App\Entity\Enum\WebhookEvent;
use App\Entity\Webhook;
use App\Message\Command\Tracker\DeleteTracker;
use App\Message\Command\Webhook\AddWebhook;
use App\Message\Command\Webhook\PingWebhook;
use App\Message\Command\Webhook\RemoveWebhook;
use App\Message\Command\Webhook\UpdateWebhook;
use App\Message\CommandBus;
use App\Message\Webhook\DeliverWebhook;
use App\MessageHandler\Command\Webhook\WebhookException;
use App\Repository\WebhookRepository;
use App\Tests\KernelHelpers;
use App\Tests\MessageHandler\Command\Issue\IssueFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\ValidationFailedException;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * AddWebhook, UpdateWebhook, RemoveWebhook and PingWebhook. Thomas manages
 * the shop and holds `webhook.manage`, Nadia develops on it and does not.
 */
final class WebhookHandlersTest extends KernelTestCase
{
    use KernelHelpers;

    private CommandBus $commands;
    private EntityManagerInterface $entityManager;
    private IssueFixtures $fixtures;

    protected function setUp(): void
    {
        self::bootKernel();
        self::applyConfiguration();
        $this->commands = self::commandBus();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->fixtures = new IssueFixtures($this->entityManager, $this->commands);
    }

    public function testAManagerDeclaresAWebhookThatStartsActiveWithASecretOfItsOwn(): void
    {
        $webhook = $this->add();
        $other = $this->add('https://hooks.example.com/other');

        self::assertSame('https://hooks.example.com/cairn', $webhook->getUrl());
        self::assertSame([WebhookEvent::PlaceChanged], $webhook->getEvents());
        self::assertTrue($webhook->isActive());
        self::assertNull($webhook->getTracker());
        self::assertSame($this->fixtures->access->shop, $webhook->getProject());
        self::assertStringStartsWith('whsec_', $webhook->getSecret());
        self::assertNotSame($webhook->getSecret(), $other->getSecret());
    }

    public function testItIsLimitedToACategoryOfTheProjectAndOnlyOfIt(): void
    {
        $webhook = $this->add(trackerId: (int) $this->fixtures->bugs->getId());
        self::assertSame($this->fixtures->bugs, $webhook->getTracker());

        $this->expectException(WebhookException::class);
        $this->add(trackerId: 999999);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badUrls(): iterable
    {
        yield 'no scheme' => ['hooks.example.com/cairn'];
        yield 'not the web' => ['ftp://hooks.example.com/cairn'];
        yield 'an account in it' => ['https://user:secret@hooks.example.com/cairn'];
        yield 'a fragment' => ['https://hooks.example.com/cairn#top'];
        yield 'a space' => ['https://hooks.example.com/a b'];
        yield 'no host' => ['https:///cairn'];
    }

    #[DataProvider('badUrls')]
    public function testAnAddressThatIsNotOneOfTheWebIsRefused(string $url): void
    {
        $this->expectException(WebhookException::class);
        $this->add($url);
    }

    public function testItNeedsAnEventSomeoneSubscribesTo(): void
    {
        foreach ([[], [WebhookEvent::Ping]] as $events) {
            try {
                $this->add(events: $events);
                self::fail('Nobody subscribes to nothing, nor to the test.');
            } catch (WebhookException|ValidationFailedException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testOnlyWhoHoldsThePermissionManagesTheWebhooks(): void
    {
        $webhook = $this->add();
        $developer = (int) $this->fixtures->developer->getId();

        foreach ([
            new AddWebhook($developer, (int) $this->fixtures->access->shop->getId(), 'https://hooks.example.com/x', [WebhookEvent::IssueCreated]),
            new UpdateWebhook($developer, (int) $webhook->getId(), active: false),
            new PingWebhook($developer, (int) $webhook->getId()),
            new RemoveWebhook($developer, (int) $webhook->getId()),
        ] as $command) {
            try {
                $this->commands->dispatch($command);
                self::fail($command::class.' needs webhook.manage.');
            } catch (AccessDeniedException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertTrue($webhook->isActive());
    }

    public function testAnUpdateChangesWhatItNamesAndKeepsTheRest(): void
    {
        $webhook = $this->add(trackerId: (int) $this->fixtures->bugs->getId());
        $secret = $webhook->getSecret();

        $this->update($webhook, active: false);
        self::assertFalse($webhook->isActive());
        self::assertSame('https://hooks.example.com/cairn', $webhook->getUrl(), 'a property left null keeps its value');
        self::assertSame($this->fixtures->bugs, $webhook->getTracker());

        $this->update($webhook, url: ' https://hooks.example.com/v2 ', events: [WebhookEvent::IssueCreated, WebhookEvent::CommentAdded], trackerId: UpdateWebhook::ANY_TRACKER, active: true);
        self::assertSame('https://hooks.example.com/v2', $webhook->getUrl());
        self::assertSame([WebhookEvent::IssueCreated, WebhookEvent::CommentAdded], $webhook->getEvents());
        self::assertNull($webhook->getTracker(), 'ANY_TRACKER takes it off its category');
        self::assertTrue($webhook->isActive());
        self::assertSame($secret, $webhook->getSecret());
    }

    public function testEveryChangeIsCheckedBeforeAnyIsApplied(): void
    {
        $webhook = $this->add();

        try {
            $this->update($webhook, url: 'https://hooks.example.com/v2', trackerId: 999999, active: false);
            self::fail('A category of nowhere is refused.');
        } catch (WebhookException) {
        }
        self::assertSame('https://hooks.example.com/cairn', $webhook->getUrl());
        self::assertTrue($webhook->isActive());
    }

    public function testTheSecretIsRegeneratedOnRequestOnly(): void
    {
        $webhook = $this->add();
        $secret = $webhook->getSecret();

        $this->update($webhook, active: true);
        self::assertSame($secret, $webhook->getSecret());

        $this->update($webhook, regenerateSecret: true);
        self::assertNotSame($secret, $webhook->getSecret());
        self::assertStringStartsWith('whsec_', $webhook->getSecret());
    }

    public function testARemovedWebhookIsGone(): void
    {
        $webhook = $this->add();
        $id = (int) $webhook->getId();

        $this->commands->dispatch(new RemoveWebhook((int) $this->fixtures->manager->getId(), $id));

        self::assertNull(self::getContainer()->get(WebhookRepository::class)->find($id));
    }

    public function testAPingIsQueuedOnceAndNeverRetried(): void
    {
        $webhook = $this->add();
        $this->update($webhook, active: false);

        $this->commands->dispatch(new PingWebhook((int) $this->fixtures->manager->getId(), (int) $webhook->getId()));

        $sent = $this->delivered();
        self::assertCount(1, $sent, 'a test goes to a webhook that is switched off too');
        self::assertSame(WebhookEvent::Ping, $sent[0]->event);
        self::assertSame(1, $sent[0]->maxAttempts);
        self::assertSame('ping', $sent[0]->payload['type']);
        self::assertSame($this->fixtures->access->shop->getIssuePrefix(), $sent[0]->payload['data']['project']['key']);
    }

    public function testDeletingACategoryTakesTheWebhooksLimitedToItWithIt(): void
    {
        $limited = $this->add(trackerId: (int) $this->fixtures->bugs->getId());
        $everywhere = $this->add('https://hooks.example.com/all');
        $limitedId = (int) $limited->getId();

        $this->commands->dispatch(new DeleteTracker((int) $this->fixtures->manager->getId(), (int) $this->fixtures->bugs->getId()));

        $webhooks = self::getContainer()->get(WebhookRepository::class);
        self::assertNull($webhooks->find($limitedId));
        self::assertNotNull($webhooks->find($everywhere->getId()));
    }

    /**
     * @param list<WebhookEvent> $events
     */
    private function add(string $url = 'https://hooks.example.com/cairn', array $events = [WebhookEvent::PlaceChanged], ?int $trackerId = null): Webhook
    {
        return $this->commands->dispatch(new AddWebhook((int) $this->fixtures->manager->getId(), (int) $this->fixtures->access->shop->getId(), $url, $events, $trackerId));
    }

    /**
     * @param list<WebhookEvent>|null $events
     */
    private function update(Webhook $webhook, ?string $url = null, ?array $events = null, ?int $trackerId = null, ?bool $active = null, bool $regenerateSecret = false): void
    {
        $this->commands->dispatch(new UpdateWebhook((int) $this->fixtures->manager->getId(), (int) $webhook->getId(), $url, $events, $trackerId, $active, $regenerateSecret));
    }

    /**
     * @return list<DeliverWebhook>
     */
    private function delivered(): array
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);

        return array_values(array_filter(array_map(static fn ($envelope): object => $envelope->getMessage(), $async->getSent()), static fn (object $message): bool => $message instanceof DeliverWebhook));
    }
}
