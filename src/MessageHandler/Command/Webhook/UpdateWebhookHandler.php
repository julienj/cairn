<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\Webhook;

use App\Message\Command\Webhook\UpdateWebhook;
use App\MessageHandler\Command\ProjectActor;
use App\Repository\WebhookRepository;
use App\Security\Permission;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Every change is checked before any is applied.
 */
#[AsMessageHandler(bus: 'command.bus')]
final class UpdateWebhookHandler
{
    public function __construct(
        private readonly WebhookRepository $webhooks,
        private readonly WebhookSupport $support,
        private readonly ProjectActor $actor,
    ) {
    }

    public function __invoke(UpdateWebhook $command): void
    {
        $webhook = $this->webhooks->find($command->webhookId) ?? throw WebhookException::notFound('Webhook', $command->webhookId);
        $project = $webhook->getProject();
        $this->actor->denyUnlessGranted($command->actorId, Permission::WebhookManage, $project);

        $url = $webhook->getUrl();
        if (null !== $command->url) {
            $this->support->checkUrl($command->url);
            $url = $command->url;
        }
        $events = null === $command->events ? $webhook->getEvents() : $this->support->events($command->events);
        $tracker = null === $command->trackerId ? $webhook->getTracker() : $this->support->tracker($project, $command->trackerId);

        $webhook->change($url, $events, $tracker);
        if (null !== $command->active) {
            $command->active ? $webhook->activate() : $webhook->deactivate();
        }
        if ($command->regenerateSecret) {
            $webhook->regenerateSecret($webhook::newSecret());
        }
    }
}
