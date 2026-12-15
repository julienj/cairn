<?php

declare(strict_types=1);

namespace App\Tests\Webhook;

use App\Entity\Enum\Criticality;
use App\Entity\Enum\WebhookEvent;
use App\Entity\Webhook;
use App\Message\Command\Issue\AddComment;
use App\Message\Command\Issue\ApplyTransition;
use App\Message\Command\Issue\DeleteIssue;
use App\Message\Command\Issue\MoveIssue;
use App\Message\Command\Issue\UpdateIssue;
use App\Message\Command\Webhook\AddWebhook;
use App\Message\Command\Webhook\UpdateWebhook;
use App\Message\CommandBus;
use App\Message\Webhook\DeliverWebhook;
use App\Tests\KernelHelpers;
use App\Tests\MessageHandler\Command\Issue\IssueFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * What a command that changes an issue sends the webhooks of its project,
 * by the real commands: the events they are subscribed to, the category
 * they are limited to, and the summary each carries. Thomas manages the
 * shop, Nadia develops, Claire is the client; the `bug` workflow goes new,
 * in_progress, to_test, done.
 */
final class WebhookDispatcherTest extends KernelTestCase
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

    public function testAnActionTellsTheStepItLeftAndTheOneItReached(): void
    {
        $this->webhook([WebhookEvent::PlaceChanged]);
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        self::assertSame([], $this->sent(), 'the webhook is not called for what it did not ask');

        $this->commands->dispatch(new ApplyTransition((int) $this->fixtures->developer->getId(), $issue->getKey(), 'start'));

        $sent = $this->sent();
        self::assertCount(1, $sent);
        self::assertSame([WebhookEvent::PlaceChanged, $issue->getKey(), 1], [$sent[0]->event, $sent[0]->issueKey, $sent[0]->attempt]);
        $payload = $sent[0]->payload;
        self::assertSame('issue.place_changed', $payload['type']);
        self::assertSame(['id' => 'new', 'label' => 'New'], $payload['data']['change']['from']);
        self::assertSame(['id' => 'in_progress', 'label' => 'In progress'], $payload['data']['change']['to']);
        self::assertSame(['id' => 'start', 'label' => 'Start'], $payload['data']['change']['transition']);
        self::assertSame(['name' => $this->fixtures->developer->getFullName(), 'email' => 'nadia@agency.test'], $payload['data']['actor']);
        self::assertNull($payload['data']['rule']);
        self::assertSame($issue->getKey(), $payload['data']['issue']['key']);
        self::assertSame('In progress', $payload['data']['issue']['place']['label']);
        self::assertFalse($payload['data']['issue']['closed']);
        self::assertSame('Bug', $payload['data']['issue']['tracker']['name']);
        self::assertStringEndsWith('/issues/'.$issue->getNumber(), $payload['data']['issue']['url']);
        self::assertSame(36, \strlen($sent[0]->deliveryId));
    }

    public function testAFreeMoveIsAChangeOfStepWithoutAnAction(): void
    {
        $this->webhook([WebhookEvent::PlaceChanged]);
        $issue = $this->fixtures->createIssue($this->fixtures->client);

        $this->commands->dispatch(new MoveIssue((int) $this->fixtures->manager->getId(), $issue->getKey(), 'done'));

        $payload = $this->sent()[0]->payload;
        self::assertSame(['id' => 'done', 'label' => 'Closed'], $payload['data']['change']['to']);
        self::assertNull($payload['data']['change']['transition']);
        self::assertTrue($payload['data']['issue']['closed']);
    }

    public function testAnActionThatCameWithACommentIsAlsoAComment(): void
    {
        $this->webhook([WebhookEvent::PlaceChanged, WebhookEvent::CommentAdded]);
        $issue = $this->fixtures->createIssue($this->fixtures->client);

        $this->commands->dispatch(new ApplyTransition((int) $this->fixtures->developer->getId(), $issue->getKey(), 'start', 'On it.', true));

        $sent = $this->sent();
        self::assertSame([WebhookEvent::PlaceChanged, WebhookEvent::CommentAdded], array_map(static fn (DeliverWebhook $message): WebhookEvent => $message->event, $sent));
        self::assertSame(['private' => true], $sent[1]->payload['data']['comment'], 'whether it is private, and nothing of what it says');
        self::assertStringNotContainsString('On it.', json_encode($sent[1]->payload, \JSON_THROW_ON_ERROR));
    }

    public function testACreationACommentAndAChangeCarryTheirOwnSummary(): void
    {
        $this->webhook([WebhookEvent::IssueCreated, WebhookEvent::IssueUpdated, WebhookEvent::CommentAdded]);

        $issue = $this->fixtures->createIssue($this->fixtures->client, title: 'Empty CSV export');
        $this->commands->dispatch(new AddComment((int) $this->fixtures->client->getId(), $issue->getKey(), 'Still empty.'));
        $this->commands->dispatch(new UpdateIssue((int) $this->fixtures->manager->getId(), $issue->getKey(), title: 'Empty CSV file', criticality: Criticality::High, assigneeId: (int) $this->fixtures->developer->getId()));

        $sent = $this->sent();
        self::assertSame([WebhookEvent::IssueCreated, WebhookEvent::CommentAdded, WebhookEvent::IssueUpdated], array_map(static fn (DeliverWebhook $message): WebhookEvent => $message->event, $sent));
        self::assertSame('Empty CSV export', $sent[0]->payload['data']['issue']['title']);
        self::assertSame(['private' => false], $sent[1]->payload['data']['comment']);
        $changes = array_column($sent[2]->payload['data']['changes'], null, 'field');
        self::assertSame(['field' => 'title', 'from' => 'Empty CSV export', 'to' => 'Empty CSV file'], $changes['title']);
        self::assertSame('criticality', $changes['criticality']['field']);
        self::assertSame($this->fixtures->developer->getFullName(), $changes['assignee']['to']);
        self::assertSame('Empty CSV file', $sent[2]->payload['data']['issue']['title'], 'the state the change leaves');
        self::assertSame(['type' => 'user', 'name' => $this->fixtures->developer->getFullName(), 'email' => 'nadia@agency.test'], $sent[2]->payload['data']['issue']['assignee']);
        foreach ($sent as $message) {
            self::assertArrayNotHasKey('description', $message->payload['data']['issue'], 'a summary, never a text');
        }
    }

    public function testAnErasedIssueIsTold(): void
    {
        $this->webhook([WebhookEvent::IssueDeleted]);
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $key = $issue->getKey();

        $this->commands->dispatch(new DeleteIssue((int) $this->fixtures->manager->getId(), $key));

        $sent = $this->sent();
        self::assertCount(1, $sent);
        self::assertSame($key, $sent[0]->payload['data']['issue']['key']);
    }

    public function testOnlyTheActiveWebhooksThatListenToItAreCalled(): void
    {
        $listening = $this->webhook([WebhookEvent::PlaceChanged], 'https://hooks.example.com/one');
        $this->webhook([WebhookEvent::IssueCreated], 'https://hooks.example.com/other');
        $off = $this->webhook([WebhookEvent::PlaceChanged], 'https://hooks.example.com/off');
        $this->commands->dispatch(new UpdateWebhook((int) $this->fixtures->manager->getId(), (int) $off->getId(), active: false));
        $issue = $this->fixtures->createIssue($this->fixtures->client);
        $this->sent();

        $this->commands->dispatch(new MoveIssue((int) $this->fixtures->manager->getId(), $issue->getKey(), 'in_progress'));

        self::assertSame([$listening->getId()], array_map(static fn (DeliverWebhook $message): int => $message->webhookId, $this->sent()));
    }

    public function testAWebhookLimitedToACategoryIsCalledForItsIssuesOnly(): void
    {
        $this->webhook([WebhookEvent::IssueCreated], trackerId: (int) $this->fixtures->bugs->getId());

        $this->fixtures->createIssue($this->fixtures->manager, $this->fixtures->tasks, 'Update the server');
        self::assertSame([], $this->sent());

        $bug = $this->fixtures->createIssue($this->fixtures->client);
        self::assertSame([$bug->getKey()], array_map(static fn (DeliverWebhook $message): ?string => $message->issueKey, $this->sent()));
    }

    public function testAWebhookOfAnotherProjectHearsNothing(): void
    {
        $this->commands->dispatch(new AddWebhook((int) $this->fixtures->manager->getId(), (int) $this->fixtures->access->intranet->getId(), 'https://hooks.example.com/intranet', [WebhookEvent::IssueCreated]));

        $this->fixtures->createIssue($this->fixtures->client);

        self::assertSame([], $this->sent());
    }

    public function testNothingLeavesWhenTheCommandIsRefused(): void
    {
        $this->webhook([WebhookEvent::PlaceChanged]);
        $issue = $this->fixtures->createIssue($this->fixtures->client);

        try {
            $this->commands->dispatch(new MoveIssue((int) $this->fixtures->client->getId(), $issue->getKey(), 'done'));
            self::fail('A client does not move issues freely.');
        } catch (AccessDeniedException) {
        }

        self::assertSame([], $this->sent());
    }

    /**
     * @param list<WebhookEvent> $events
     */
    private function webhook(array $events, string $url = 'https://hooks.example.com/cairn', ?int $trackerId = null): Webhook
    {
        return $this->commands->dispatch(new AddWebhook((int) $this->fixtures->manager->getId(), (int) $this->fixtures->access->shop->getId(), $url, $events, $trackerId));
    }

    /**
     * What was sent since the last call.
     *
     * @phpstan-impure
     *
     * @return list<DeliverWebhook>
     */
    private function sent(): array
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        $messages = array_values(array_filter(array_map(static fn ($envelope): object => $envelope->getMessage(), $async->getSent()), static fn (object $message): bool => $message instanceof DeliverWebhook));
        $async->reset();

        return $messages;
    }
}
