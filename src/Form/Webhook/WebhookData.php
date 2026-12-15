<?php

declare(strict_types=1);

namespace App\Form\Webhook;

use App\Entity\Enum\WebhookEvent;
use App\Entity\Webhook;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * What the form of a webhook collects: where to call, for what, and the
 * category it is limited to. The controller turns it into AddWebhook or
 * UpdateWebhook.
 */
final class WebhookData
{
    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: Webhook::MAX_URL_LENGTH)]
    #[Assert\Callback([self::class, 'validateUrl'])]
    public ?string $url = null;

    /** @var list<WebhookEvent> */
    #[Assert\Count(min: 1, minMessage: 'webhook.events_required')]
    public array $events = [WebhookEvent::PlaceChanged];

    /** The id of the category the webhook is limited to; null for every category. */
    public ?int $tracker = null;

    public static function of(Webhook $webhook): self
    {
        $data = new self();
        $data->url = $webhook->getUrl();
        $data->events = $webhook->getEvents();
        $data->tracker = $webhook->getTracker()?->getId();

        return $data;
    }

    public static function validateUrl(?string $url, ExecutionContextInterface $context): void
    {
        if (null !== $url && '' !== trim($url) && !Webhook::isValidUrl($url)) {
            $context->buildViolation('webhook.url_invalid')->addViolation();
        }
    }
}
