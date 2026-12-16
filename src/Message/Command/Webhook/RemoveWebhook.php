<?php

declare(strict_types=1);

namespace App\Message\Command\Webhook;

/**
 * Removes a webhook, with its deliveries: what is queued for it is dropped.
 * The actor needs `webhook.manage`. Handled by RemoveWebhookHandler.
 */
final readonly class RemoveWebhook
{
    public function __construct(
        public int $actorId,
        public int $webhookId,
    ) {
    }
}
