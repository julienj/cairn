<?php

declare(strict_types=1);

namespace App\Message\Command\Webhook;

use App\Entity\Enum\WebhookEvent;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Changes a webhook, PATCH style: a null property keeps its value, and
 * `ANY_TRACKER` takes it off its category. `regenerateSecret` gives it a
 * new secret, which the receiver must be given. The actor needs
 * `webhook.manage`. Handled by UpdateWebhookHandler.
 */
final readonly class UpdateWebhook
{
    public const int ANY_TRACKER = 0;

    /**
     * @param list<WebhookEvent>|null $events
     */
    public function __construct(
        public int $actorId,
        public int $webhookId,
        #[Assert\Length(max: 500)]
        public ?string $url = null,
        #[Assert\Count(min: 1)]
        public ?array $events = null,
        public ?int $trackerId = null,
        public ?bool $active = null,
        public bool $regenerateSecret = false,
    ) {
    }
}
