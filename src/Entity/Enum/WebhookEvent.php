<?php

declare(strict_types=1);

namespace App\Entity\Enum;

use App\Event\CommentAdded;
use App\Event\IssueCreated;
use App\Event\IssueDeleted;
use App\Event\IssueEvent;
use App\Event\IssueMoved;
use App\Event\IssueTransitioned;
use App\Event\IssueUpdated;

/**
 * What a webhook of a project may be told about, by the name it carries in
 * the body and in the header of every delivery. A closed list: a new case
 * comes with its match in `of()` and its labels (`webhook.event.<value>`).
 */
enum WebhookEvent: string
{
    case IssueCreated = 'issue.created';
    /** A property of the issue changed: title, description, assignee, criticality, release, tags… */
    case IssueUpdated = 'issue.updated';
    /** The issue took another step, by an action of its workflow or not, by a person or by a rule. */
    case PlaceChanged = 'issue.place_changed';
    case CommentAdded = 'comment.added';
    case IssueDeleted = 'issue.deleted';
    /** Sent by the "Test" button of the settings page; nobody subscribes to it. */
    case Ping = 'ping';

    /**
     * The events a webhook may be subscribed to.
     *
     * @return list<self>
     */
    public static function subscribable(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $event): bool => self::Ping !== $event));
    }

    /**
     * What a domain event means for the webhooks: the one place that says
     * so. An action that came with a comment is both a change of step and
     * a comment, as for the rules (`TriggerType::CommentAdded`).
     *
     * @return list<self>
     */
    public static function of(IssueEvent $event): array
    {
        return match (true) {
            $event instanceof IssueCreated => [self::IssueCreated],
            $event instanceof IssueUpdated => [self::IssueUpdated],
            $event instanceof IssueTransitioned => null === $event->comment ? [self::PlaceChanged] : [self::PlaceChanged, self::CommentAdded],
            $event instanceof IssueMoved => [self::PlaceChanged],
            $event instanceof CommentAdded => [self::CommentAdded],
            $event instanceof IssueDeleted => [self::IssueDeleted],
            default => [],
        };
    }
}
