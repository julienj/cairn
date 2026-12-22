<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\Issue;

use App\Entity\JournalEntry;
use App\Event\ErrorReferenced;
use App\Message\Command\Issue\RemoveErrorReference;
use App\Repository\ErrorReferenceRepository;
use App\Security\AccessControl;
use App\Security\Permission;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final class RemoveErrorReferenceHandler
{
    public function __construct(
        private readonly IssueHandlerSupport $support,
        private readonly ErrorReferenceRepository $errors,
        private readonly AccessControl $access,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(RemoveErrorReference $command): void
    {
        $actor = $this->support->actor($command->actorId);
        $error = $this->errors->find($command->errorId);
        // An error of an issue the actor may not see does not exist for them.
        if (null === $error || !$actor->isInternal() || !$this->access->canSee($actor, $error->getIssue())) {
            throw ErrorReferenceException::notFound($command->errorId);
        }
        $issue = $error->getIssue();
        $this->support->denyUnless($this->access->isGranted($actor, Permission::IssueLinkErrors, $issue->getProject()), 'take errors off');

        $this->entityManager->remove($error);
        $this->support->record(new ErrorReferenced($issue, $actor, [JournalEntry::errorReferenced($issue, $actor, $error, removed: true)]));
    }
}
