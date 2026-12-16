<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\DeliveryOutcome;
use App\Entity\Enum\WebhookEvent;
use App\Repository\WebhookDeliveryRepository;
use Doctrine\ORM\Mapping as ORM;

use function Symfony\Component\Clock\now;

/**
 * One attempt to deliver a webhook, kept so that whoever set it up can
 * tell why nothing arrived. A diagnostic, not history: only the latest
 * attempts of each webhook are kept (`WebhookDeliveryRepository::prune()`),
 * and they go with it.
 */
#[ORM\Entity(repositoryClass: WebhookDeliveryRepository::class)]
#[ORM\Index(name: 'idx_webhook_delivery_webhook', columns: ['webhook_id', 'id'])]
class WebhookDelivery
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Webhook $webhook;

    /** The `Webhook-Id` the receiver sees: the same for every attempt of one delivery, so that it can tell a repeat. */
    #[ORM\Column(length: 36)]
    private string $deliveryId;

    #[ORM\Column(length: 30, enumType: WebhookEvent::class)]
    private WebhookEvent $event;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $issueKey;

    #[ORM\Column]
    private int $attempt;

    #[ORM\Column]
    private \DateTimeImmutable $at;

    #[ORM\Column(nullable: true)]
    private ?int $statusCode;

    /** What went wrong when there is no answer to show for it. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $error;

    #[ORM\Column(length: 20, enumType: DeliveryOutcome::class)]
    private DeliveryOutcome $outcome;

    public function __construct(Webhook $webhook, string $deliveryId, WebhookEvent $event, ?string $issueKey, int $attempt, DeliveryOutcome $outcome, ?int $statusCode, ?string $error)
    {
        $this->webhook = $webhook;
        $this->deliveryId = $deliveryId;
        $this->event = $event;
        $this->issueKey = $issueKey;
        $this->attempt = $attempt;
        $this->outcome = $outcome;
        $this->statusCode = $statusCode;
        $this->error = null === $error ? null : mb_substr($error, 0, 255);
        $this->at = now();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDeliveryId(): string
    {
        return $this->deliveryId;
    }

    public function getEvent(): WebhookEvent
    {
        return $this->event;
    }

    public function getIssueKey(): ?string
    {
        return $this->issueKey;
    }

    public function getAttempt(): int
    {
        return $this->attempt;
    }

    public function getAt(): \DateTimeImmutable
    {
        return $this->at;
    }

    public function getStatusCode(): ?int
    {
        return $this->statusCode;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function getOutcome(): DeliveryOutcome
    {
        return $this->outcome;
    }
}
