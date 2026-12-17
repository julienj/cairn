<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\Issue;

use App\Entity\ErrorReference;
use App\Entity\JournalEntry;
use App\Event\ErrorReferenced;
use App\Message\Command\Issue\AddErrorReference;
use App\Repository\ErrorReferenceRepository;
use App\Security\AccessControl;
use App\Security\Permission;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final class AddErrorReferenceHandler
{
    public function __construct(
        private readonly IssueHandlerSupport $support,
        private readonly ErrorReferenceRepository $errors,
        private readonly AccessControl $access,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(AddErrorReference $command): ErrorReference
    {
        $actor = $this->support->actor($command->actorId);
        $issue = $this->support->visibleIssue($actor, $command->issueKey);
        $this->support->denyUnless($actor->isInternal() && $this->access->isGranted($actor, Permission::IssueLinkErrors, $issue->getProject()), 'attach errors');

        $url = trim($command->url);
        if (null !== $this->errors->findOne($issue, $url)) {
            throw ErrorReferenceException::alreadyAttached($issue->getKey(), $url);
        }

        $title = trim((string) $command->title);
        $error = new ErrorReference($issue, $url, '' === $title ? null : $title, $actor);
        $this->entityManager->persist($error);
        $this->support->record(new ErrorReferenced($issue, $actor, [JournalEntry::errorReferenced($issue, $actor, $error)]));

        return $error;
    }
}
