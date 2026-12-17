<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\ErrorTracker;

use App\Message\Command\ErrorTracker\RemoveErrorTracker;
use App\MessageHandler\Command\ProjectActor;
use App\Repository\ErrorTrackerRepository;
use App\Security\Permission;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final class RemoveErrorTrackerHandler
{
    public function __construct(
        private readonly ErrorTrackerRepository $trackers,
        private readonly ProjectActor $actor,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(RemoveErrorTracker $command): void
    {
        $tracker = $this->trackers->find($command->trackerId) ?? throw ErrorTrackerException::notFound('Tracker', $command->trackerId);
        $this->actor->denyUnlessGranted($command->actorId, Permission::ErrorTrackerManage, $tracker->getProject());

        $this->entityManager->remove($tracker);
    }
}
