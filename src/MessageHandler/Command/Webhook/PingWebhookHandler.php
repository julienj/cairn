<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\Webhook;

use App\Entity\Enum\WebhookEvent;
use App\Message\Command\Webhook\PingWebhook;
use App\Message\Webhook\DeliverWebhook;
use App\MessageHandler\Command\ProjectActor;
use App\Repository\WebhookRepository;
use App\Security\Permission;
use App\Webhook\WebhookPayload;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler(bus: 'command.bus')]
final class PingWebhookHandler
{
    public function __construct(
        private readonly WebhookRepository $webhooks,
        private readonly ProjectActor $actor,
        private readonly WebhookPayload $payloads,
        private readonly MessageBusInterface $bus,
    ) {
    }

    public function __invoke(PingWebhook $command): void
    {
        $webhook = $this->webhooks->find($command->webhookId) ?? throw WebhookException::notFound('Webhook', $command->webhookId);
        $project = $webhook->getProject();
        $this->actor->denyUnlessGranted($command->actorId, Permission::WebhookManage, $project);

        $this->bus->dispatch(
            new DeliverWebhook((int) $webhook->getId(), Uuid::v7()->toRfc4122(), WebhookEvent::Ping, null, $this->payloads->ping($project), maxAttempts: 1),
            [new DispatchAfterCurrentBusStamp()],
        );
    }
}
