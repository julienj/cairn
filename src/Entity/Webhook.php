<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\WebhookEvent;
use App\Repository\WebhookRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

use function Symfony\Component\Clock\now;

/**
 * An address Cairn calls when something happens to the issues of a
 * project: the events it is subscribed to, the category it is limited to
 * when it is, and the secret that signs what is sent. It is current
 * configuration, like a membership: removing it deletes it, and its
 * deliveries with it.
 */
#[ORM\Entity(repositoryClass: WebhookRepository::class)]
class Webhook
{
    public const int MAX_URL_LENGTH = 500;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Project $project;

    #[ORM\Column(length: self::MAX_URL_LENGTH)]
    private string $url;

    /** Kept as it is: it is the key of the signature, which cannot be computed from a hash. */
    #[ORM\Column(length: 64)]
    private string $secret;

    /** @var list<string> WebhookEvent values */
    #[ORM\Column(type: Types::JSON)]
    private array $events;

    /** The tracker the webhook is limited to; every tracker of the project when null. */
    #[ORM\ManyToOne]
    private ?Tracker $tracker;

    /** A deactivated webhook is called for nothing and keeps its history. */
    #[ORM\Column]
    private bool $active = true;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * @param list<WebhookEvent> $events
     */
    public function __construct(Project $project, string $url, array $events, ?Tracker $tracker, #[\SensitiveParameter] string $secret)
    {
        $this->project = $project;
        $this->url = trim($url);
        $this->events = self::values($events);
        $this->tracker = $tracker;
        $this->secret = $secret;
        $this->createdAt = now();
    }

    /**
     * An address a webhook may be sent to: the web, with no account in it.
     * Where it leads is the business of the network (`framework.webhook.no_private_network`).
     */
    public static function isValidUrl(string $url): bool
    {
        $url = trim($url);
        $parts = parse_url($url);

        return \strlen($url) <= self::MAX_URL_LENGTH
            && \is_array($parts)
            && \in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && '' !== ($parts['host'] ?? '')
            && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['fragment'])
            && 1 !== preg_match('/[\s\x00-\x1f]/', $url);
    }

    /**
     * In the form the Standard Webhooks libraries read a secret in
     * (`whsec_` and base64), so that a receiver verifies a delivery with
     * any of them.
     */
    public static function newSecret(): string
    {
        return 'whsec_'.base64_encode(random_bytes(24));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProject(): Project
    {
        return $this->project;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function getSecret(): string
    {
        return $this->secret;
    }

    public function regenerateSecret(#[\SensitiveParameter] string $secret): void
    {
        $this->secret = $secret;
    }

    /**
     * @return list<WebhookEvent>
     */
    public function getEvents(): array
    {
        return array_values(array_filter(array_map(WebhookEvent::tryFrom(...), $this->events)));
    }

    public function getTracker(): ?Tracker
    {
        return $this->tracker;
    }

    /**
     * What the webhook is called for and where, changed together.
     *
     * @param list<WebhookEvent> $events
     */
    public function change(string $url, array $events, ?Tracker $tracker): void
    {
        $this->url = trim($url);
        $this->events = self::values($events);
        $this->tracker = $tracker;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function activate(): void
    {
        $this->active = true;
    }

    public function deactivate(): void
    {
        $this->active = false;
    }

    /**
     * Whether the webhook is to be called for an event on an issue of a tracker.
     */
    public function listensTo(WebhookEvent $event, Tracker $tracker): bool
    {
        return $this->active
            && \in_array($event->value, $this->events, true)
            && (null === $this->tracker || $this->tracker->getId() === $tracker->getId());
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @param list<WebhookEvent> $events
     *
     * @return list<string>
     */
    private static function values(array $events): array
    {
        return array_values(array_unique(array_map(static fn (WebhookEvent $event): string => $event->value, $events)));
    }
}
