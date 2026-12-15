<?php

declare(strict_types=1);

namespace App\MessageHandler\Webhook;

use App\Entity\Enum\DeliveryOutcome;
use App\Entity\Enum\WebhookEvent;
use App\Entity\WebhookDelivery;
use App\Message\Webhook\DeliverWebhook;
use App\Repository\WebhookDeliveryRepository;
use App\Repository\WebhookRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Server\TransportInterface;
use Symfony\Component\Webhook\Subscriber;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

/**
 * Calls the address of a webhook with a signed body (Standard Webhooks:
 * `Webhook-Id`, `Webhook-Timestamp`, `Webhook-Signature`) and keeps what
 * happened. An address that does not answer with a success is called
 * again later, by sending the message again with a delay, and the last
 * attempt only says it failed: nothing goes to the `failed` transport,
 * which would keep the body for good. A webhook removed or switched off
 * in the meantime is not called, unless it is a test.
 *
 * It runs in a worker, outside any transaction: each attempt is written
 * and flushed here.
 */
#[AsMessageHandler]
final class DeliverWebhookHandler
{
    /** Seconds to wait before the second attempt, the third… */
    private const array BACKOFF = [60, 300, 1800, 7200, 21600];

    public function __construct(
        private readonly WebhookRepository $webhooks,
        private readonly WebhookDeliveryRepository $deliveries,
        #[Autowire(service: 'webhook.transport')]
        private readonly TransportInterface $transport,
        private readonly MessageBusInterface $bus,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(DeliverWebhook $message): void
    {
        $webhook = $this->webhooks->find($message->webhookId);
        if (null === $webhook || (!$webhook->isActive() && WebhookEvent::Ping !== $message->event)) {
            return;
        }

        $statusCode = null;
        $error = null;
        try {
            $this->transport->send(
                new Subscriber($webhook->getUrl(), $webhook->getSecret()),
                new RemoteEvent($message->event->value, $message->deliveryId, $message->payload),
            );
        } catch (HttpExceptionInterface $e) {
            $statusCode = $e->getResponse()->getStatusCode();
            $error = \sprintf('HTTP %d', $statusCode);
        } catch (ExceptionInterface $e) {
            $error = $e->getMessage();
        }

        $retry = null !== $error && !$message->isLast();
        $outcome = match (true) {
            null === $error => DeliveryOutcome::Delivered,
            $retry => DeliveryOutcome::Retrying,
            default => DeliveryOutcome::Failed,
        };
        $this->entityManager->persist(new WebhookDelivery($webhook, $message->deliveryId, $message->event, $message->issueKey, $message->attempt, $outcome, $statusCode, $error));
        $this->entityManager->flush();
        $this->deliveries->prune($webhook);

        if ($retry) {
            $this->bus->dispatch($message->nextAttempt(), [new DelayStamp(self::BACKOFF[min($message->attempt, \count(self::BACKOFF)) - 1] * 1000)]);
        }
    }
}
