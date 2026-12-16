<?php

declare(strict_types=1);

namespace App\Message\Webhook;

use App\Entity\Enum\WebhookEvent;

/**
 * Calls the address of a webhook with what happened. Dispatched by
 * Webhook/WebhookDispatcher once the change is committed, carried by the
 * `async` transport and handled by MessageHandler/Webhook/DeliverWebhookHandler
 * in a worker, which sends it again later, as many times as `maxAttempts`
 * allows. The body is built when the event happens, so that every attempt
 * says the same thing.
 */
final readonly class DeliverWebhook
{
    public const int MAX_ATTEMPTS = 6;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public int $webhookId,
        public string $deliveryId,
        public WebhookEvent $event,
        public ?string $issueKey,
        public array $payload,
        public int $attempt = 1,
        public int $maxAttempts = self::MAX_ATTEMPTS,
    ) {
    }

    public function nextAttempt(): self
    {
        return new self($this->webhookId, $this->deliveryId, $this->event, $this->issueKey, $this->payload, $this->attempt + 1, $this->maxAttempts);
    }

    public function isLast(): bool
    {
        return $this->attempt >= $this->maxAttempts;
    }
}
