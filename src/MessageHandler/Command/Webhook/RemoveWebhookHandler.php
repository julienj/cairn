<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\Webhook;

use App\Message\Command\Webhook\RemoveWebhook;
use App\MessageHandler\Command\ProjectActor;
use App\Repository\WebhookRepository;
use App\Security\Permission;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The deliveries go with the webhook: the database removes them.
 */
#[AsMessageHandler(bus: 'command.bus')]
final class RemoveWebhookHandler
{
    public function __construct(
        private readonly WebhookRepository $webhooks,
        private readonly ProjectActor $actor,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(RemoveWebhook $command): void
    {
        $webhook = $this->webhooks->find($command->webhookId) ?? throw WebhookException::notFound('Webhook', $command->webhookId);
        $this->actor->denyUnlessGranted($command->actorId, Permission::WebhookManage, $webhook->getProject());

        $this->entityManager->remove($webhook);
    }
}
