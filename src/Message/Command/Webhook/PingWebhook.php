<?php

declare(strict_types=1);

namespace App\Message\Command\Webhook;

/**
 * Sends a webhook a `ping`, once and without a retry, so that whoever set
 * it up sees its delivery on the page. The actor needs `webhook.manage`.
 * Handled by PingWebhookHandler.
 */
final readonly class PingWebhook
{
    public function __construct(
        public int $actorId,
        public int $webhookId,
    ) {
    }
}
