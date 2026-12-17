<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\Issue;

use App\Entity\ErrorTracker;
use App\ErrorTracker\IssueReader;
use App\Message\Command\Issue\RefreshErrorReference;
use App\MessageHandler\Command\ErrorTracker\ErrorTrackerException;
use App\Repository\ErrorReferenceRepository;
use App\Repository\ErrorTrackerRepository;
use App\Security\AccessControl;
use App\Security\Permission;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final class RefreshErrorReferenceHandler
{
    public function __construct(
        private readonly IssueHandlerSupport $support,
        private readonly ErrorReferenceRepository $errors,
        private readonly ErrorTrackerRepository $trackers,
        private readonly IssueReader $reader,
        private readonly AccessControl $access,
    ) {
    }

    public function __invoke(RefreshErrorReference $command): void
    {
        $actor = $this->support->actor($command->actorId);
        $error = $this->errors->find($command->errorId);
        if (null === $error || !$actor->isInternal() || !$this->access->canSee($actor, $error->getIssue())) {
            throw ErrorReferenceException::notFound($command->errorId);
        }
        $issue = $error->getIssue();
        $this->support->denyUnless($this->access->isGranted($actor, Permission::IssueLinkErrors, $issue->getProject()), 'read errors again');

        $origin = ErrorTracker::originOf($error->getUrl());
        $tracker = null === $origin ? null : $this->trackers->findOneByOrigin($issue->getProject(), $origin);
        if (null === $tracker) {
            throw ErrorTrackerException::unknownTracker();
        }
        $snapshot = $this->reader->read($tracker, $error->getUrl()) ?? throw ErrorTrackerException::unreadable();
        $error->read($snapshot);
    }
}
