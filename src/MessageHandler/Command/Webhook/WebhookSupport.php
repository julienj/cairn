<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\Webhook;

use App\Entity\Enum\WebhookEvent;
use App\Entity\Project;
use App\Entity\Tracker;
use App\Entity\Webhook;
use App\Repository\TrackerRepository;

/**
 * What the handlers that write a webhook check the same way.
 */
final class WebhookSupport
{
    public function __construct(
        private readonly TrackerRepository $trackers,
    ) {
    }

    public function checkUrl(string $url): void
    {
        if (!Webhook::isValidUrl($url)) {
            throw WebhookException::invalidUrl(trim($url));
        }
    }

    /**
     * @param array<WebhookEvent> $events
     *
     * @return non-empty-list<WebhookEvent>
     */
    public function events(array $events): array
    {
        $events = array_values($events);
        if ([] === $events) {
            throw WebhookException::noEvent();
        }
        foreach ($events as $event) {
            if (WebhookEvent::Ping === $event) {
                throw WebhookException::notSubscribable($event->value);
            }
        }

        return $events;
    }

    /**
     * The category a webhook is limited to, which is one of its project; null for every category.
     */
    public function tracker(Project $project, ?int $trackerId): ?Tracker
    {
        if (null === $trackerId || 0 === $trackerId) {
            return null;
        }
        $tracker = $this->trackers->find($trackerId);
        if (null === $tracker || $tracker->getProject()->getId() !== $project->getId()) {
            throw WebhookException::foreignTracker();
        }

        return $tracker;
    }
}
