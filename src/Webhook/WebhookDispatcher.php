<?php

declare(strict_types=1);

namespace App\Webhook;

use App\Entity\Enum\WebhookEvent;
use App\Event\CommentAdded;
use App\Event\IssueCreated;
use App\Event\IssueDeleted;
use App\Event\IssueEvent;
use App\Event\IssueMoved;
use App\Event\IssueTransitioned;
use App\Event\IssueUpdated;
use App\Message\Webhook\DeliverWebhook;
use App\Repository\WebhookRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Turns the domain events the webhooks may be told about into
 * DeliverWebhook messages, one per webhook of the project that listens to
 * it (`Webhook::listensTo()`). As NotificationDispatcher does, it hears
 * the events inside the command's transaction and lets the messages leave
 * at Doctrine's postFlush with DispatchAfterCurrentBusStamp: after the
 * commit, and dropped with it when it fails. The listed events are the
 * whole policy, `WebhookEvent::of()` says which one each is.
 *
 * Webhooks only tell: nothing a receiver answers changes an issue, and a
 * rule is never started by a delivery.
 */
#[AsDoctrineListener(event: Events::postFlush)]
final class WebhookDispatcher implements ResetInterface
{
    /** @var list<DeliverWebhook> */
    private array $pending = [];

    public function __construct(
        private readonly WebhookRepository $webhooks,
        private readonly WebhookPayload $payloads,
        private readonly MessageBusInterface $bus,
    ) {
    }

    #[AsEventListener(event: IssueCreated::class, priority: -50)]
    #[AsEventListener(event: IssueUpdated::class, priority: -50)]
    #[AsEventListener(event: IssueTransitioned::class, priority: -50)]
    #[AsEventListener(event: IssueMoved::class, priority: -50)]
    #[AsEventListener(event: CommentAdded::class, priority: -50)]
    #[AsEventListener(event: IssueDeleted::class, priority: -50)]
    public function collect(IssueEvent $event): void
    {
        $issue = $event->issue;
        $webhooks = $this->webhooks->findActive($issue->getProject());
        if ([] === $webhooks) {
            return;
        }

        foreach (WebhookEvent::of($event) as $type) {
            $payload = null;
            foreach ($webhooks as $webhook) {
                if ($webhook->listensTo($type, $issue->getTracker())) {
                    $payload ??= $this->payloads->forEvent($event, $type);
                    $this->pending[] = new DeliverWebhook((int) $webhook->getId(), Uuid::v7()->toRfc4122(), $type, $issue->getKey(), $payload);
                }
            }
        }
    }

    public function postFlush(): void
    {
        $messages = $this->pending;
        $this->pending = [];
        foreach ($messages as $message) {
            $this->bus->dispatch($message, [new DispatchAfterCurrentBusStamp()]);
        }
    }

    public function reset(): void
    {
        $this->pending = [];
    }
}
