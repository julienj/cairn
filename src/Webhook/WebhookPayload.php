<?php

declare(strict_types=1);

namespace App\Webhook;

use App\Entity\Enum\JournalEntryType;
use App\Entity\Enum\PlaceStatus;
use App\Entity\Enum\WebhookEvent;
use App\Entity\Issue;
use App\Entity\JournalEntry;
use App\Entity\Project;
use App\Event\CommentAdded;
use App\Event\IssueEvent;
use App\Event\IssueTransitioned;
use App\Workflow\WorkflowProvider;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What a webhook is told: a summary of the event, never a text. The
 * description and the comments are not in it, nor are the files: whoever
 * receives it asks the API for more, as the viewer they hold a token for.
 * Built when the event happens, from the state the change leaves, so that
 * every attempt to deliver it says the same thing. The labels are the ones
 * of the time, as the journal keeps them.
 */
final class WebhookPayload
{
    public function __construct(
        private readonly WorkflowProvider $workflows,
        private readonly UrlGeneratorInterface $urls,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function forEvent(IssueEvent $event, WebhookEvent $type): array
    {
        $data = [
            'project' => $this->project($event->issue->getProject()),
            'issue' => $this->issue($event->issue),
            'actor' => null === $event->actor ? null : ['name' => $event->actor->getFullName(), 'email' => $event->actor->getEmail()],
            'rule' => $event->rule,
        ];

        if (WebhookEvent::PlaceChanged === $type) {
            $data['change'] = $this->placeChange($event);
        }
        if (WebhookEvent::IssueUpdated === $type) {
            $data['changes'] = array_values(array_map(
                static fn (JournalEntry $entry): array => ['field' => $entry->text('field'), 'from' => $entry->getData()['from'] ?? null, 'to' => $entry->getData()['to'] ?? null],
                array_filter($event->entries, static fn (JournalEntry $entry): bool => JournalEntryType::Changed === $entry->getType()),
            ));
        }
        if (WebhookEvent::CommentAdded === $type) {
            $comment = $event instanceof CommentAdded || $event instanceof IssueTransitioned ? $event->comment : null;
            $data['comment'] = ['private' => $comment?->isPrivate() ?? false];
        }

        return $this->envelope($type, $data);
    }

    /**
     * @return array<string, mixed>
     */
    public function ping(Project $project): array
    {
        return $this->envelope(WebhookEvent::Ping, ['project' => $this->project($project)]);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function envelope(WebhookEvent $type, array $data): array
    {
        return ['type' => $type->value, 'timestamp' => $this->clock->now()->format(\DATE_ATOM), 'data' => $data];
    }

    /**
     * @return array{key: string, name: string}
     */
    private function project(Project $project): array
    {
        return ['key' => $project->getIssuePrefix(), 'name' => $project->getName()];
    }

    /**
     * @return array<string, mixed>
     */
    private function issue(Issue $issue): array
    {
        $place = $this->workflows->placeOf($issue);
        $project = $issue->getProject();
        $assignee = $issue->getAssignee();
        $team = $issue->getAssigneeTeam();

        return [
            'key' => $issue->getKey(),
            'title' => $issue->getTitle(),
            'url' => $this->urls->generate('app_issue_show', ['workspaceKey' => $project->getWorkspace()->getKey(), 'projectKey' => $project->getKey(), 'number' => $issue->getNumber()], UrlGeneratorInterface::ABSOLUTE_URL),
            'private' => $issue->isPrivate(),
            'tracker' => ['id' => $issue->getTracker()->getId(), 'name' => $issue->getTracker()->getName()],
            'place' => ['id' => $place->id, 'label' => $place->label],
            'closed' => PlaceStatus::Closed === $place->status,
            'criticality' => $issue->getCriticality()->value,
            'assignee' => match (true) {
                null !== $assignee => ['type' => 'user', 'name' => $assignee->getFullName(), 'email' => $assignee->getEmail()],
                null !== $team => ['type' => 'team', 'name' => $team->getName()],
                default => null,
            },
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function placeChange(IssueEvent $event): ?array
    {
        foreach ($event->entries as $entry) {
            if (!\in_array($entry->getType(), [JournalEntryType::Transitioned, JournalEntryType::Moved], true)) {
                continue;
            }
            $transition = $event instanceof IssueTransitioned && null !== $event->transitionId
                ? ['id' => $event->transitionId, 'label' => $entry->text('transition')]
                : null;

            return [
                'from' => ['id' => $entry->text('from_id'), 'label' => $entry->text('from')],
                'to' => ['id' => $entry->text('to_id'), 'label' => $entry->text('to')],
                'transition' => $transition,
            ];
        }

        return null;
    }
}
