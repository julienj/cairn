<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\Tracker;

use App\Message\Command\Tracker\DeleteTracker;
use App\MessageHandler\Command\ProjectActor;
use App\Repository\AutomationRuleRepository;
use App\Repository\IssueRepository;
use App\Repository\ListViewRepository;
use App\Repository\TrackerRepository;
use App\Repository\WebhookRepository;
use App\Security\Permission;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Deletes the tracker for good, which only an empty one allows: nothing
 * was ever written in it, or everything was moved elsewhere. The rules
 * and the webhooks limited to it go with it (the executions of the rules
 * stay, without them), as do the views people kept of its list; the
 * others close ranks.
 */
#[AsMessageHandler(bus: 'command.bus')]
final class DeleteTrackerHandler
{
    public function __construct(
        private readonly TrackerRepository $trackers,
        private readonly IssueRepository $issues,
        private readonly AutomationRuleRepository $rules,
        private readonly WebhookRepository $webhooks,
        private readonly ListViewRepository $views,
        private readonly ProjectActor $actor,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(DeleteTracker $command): void
    {
        $tracker = $this->trackers->find($command->trackerId) ?? throw TrackerException::notFound('Tracker', $command->trackerId);
        $project = $tracker->getProject();
        $this->actor->denyUnlessGranted($command->actorId, Permission::TrackerManage, $project);
        $issues = $this->issues->count(['tracker' => $tracker]);
        if ($issues > 0) {
            throw TrackerException::hasIssues($tracker->getName(), $issues);
        }

        foreach ([...$this->rules->findBy(['tracker' => $tracker]), ...$this->webhooks->findBy(['tracker' => $tracker])] as $limited) {
            $this->entityManager->remove($limited);
        }
        $this->views->forget(\sprintf('/%s/%s/issues/tracker/%d', $project->getWorkspace()->getKey(), $project->getKey(), $tracker->getId()));
        ListOrder::close($tracker, $this->trackers->findByProject($project, includeArchived: true));
        $this->entityManager->remove($tracker);
    }
}
