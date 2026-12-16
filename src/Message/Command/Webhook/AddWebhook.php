<?php

declare(strict_types=1);

namespace App\Message\Command\Webhook;

use App\Entity\Enum\WebhookEvent;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Declares an address Cairn calls when something happens to the issues of
 * a project: the events it is subscribed to, and the category it is
 * limited to, when it is. It starts active, with a secret of its own. The
 * actor needs `webhook.manage`. Handled by AddWebhookHandler, which returns
 * the Webhook.
 */
final readonly class AddWebhook
{
    /**
     * @param list<WebhookEvent> $events
     */
    public function __construct(
        public int $actorId,
        public int $projectId,
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 500)]
        public string $url,
        #[Assert\Count(min: 1)]
        public array $events,
        public ?int $trackerId = null,
    ) {
    }
}
