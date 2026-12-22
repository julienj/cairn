<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\ErrorTracker;

use App\Entity\ErrorTracker;
use App\Message\Command\ErrorTracker\AddErrorTracker;
use App\MessageHandler\Command\ProjectActor;
use App\Repository\ErrorTrackerRepository;
use App\Repository\ProjectRepository;
use App\Security\Permission;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final class AddErrorTrackerHandler
{
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly ErrorTrackerRepository $trackers,
        private readonly ProjectActor $actor,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(AddErrorTracker $command): ErrorTracker
    {
        $project = $this->projects->find($command->projectId) ?? throw ErrorTrackerException::notFound('Project', $command->projectId);
        $this->actor->denyUnlessGranted($command->actorId, Permission::ErrorTrackerManage, $project);
        $origin = ErrorTracker::originOf($command->address) ?? throw ErrorTrackerException::notAnOrigin(trim($command->address));
        // Lock the project row so that the same tracker declared twice at once is refused once.
        $this->entityManager->lock($project, LockMode::PESSIMISTIC_WRITE);
        if (null !== $this->trackers->findOneByOrigin($project, $origin)) {
            throw ErrorTrackerException::taken($origin);
        }

        $tracker = new ErrorTracker($project, $origin, trim($command->token));
        $this->entityManager->persist($tracker);

        return $tracker;
    }
}
