<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\Issue;

use App\Entity\JournalEntry;
use App\Event\TaskTicked;
use App\Markdown\MarkdownRenderer;
use App\Markdown\TaskBoxes;
use App\Message\Command\Issue\TickTask;
use App\Security\AccessControl;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Only the box changes: the description is read again under a lock, so
 * that two people ticking at once lose neither tick, and what someone
 * else wrote in between stays.
 */
#[AsMessageHandler(bus: 'command.bus')]
final class TickTaskHandler
{
    public function __construct(
        private readonly IssueHandlerSupport $support,
        private readonly AccessControl $access,
        private readonly MarkdownRenderer $markdown,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(TickTask $command): void
    {
        $actor = $this->support->actor($command->actorId);
        $issue = $this->support->visibleIssue($actor, $command->issueKey);
        $this->support->denyUnless($this->access->canEditIssue($actor, $issue), 'edit an issue written by someone else');

        $this->entityManager->refresh($issue, LockMode::PESSIMISTIC_WRITE);
        $task = array_find($this->markdown->tasks($issue->getDescription()), static fn ($task): bool => $task->line === $command->line);
        if (null === $task || $task->text !== $command->text) {
            throw IssueTaskException::changed($command->line);
        }
        // Someone else was faster: nothing changed, nothing to tell.
        if ($task->done === $command->done) {
            return;
        }

        $issue->describe(TaskBoxes::tick($issue->getDescription(), $task->line, $command->done));
        $this->support->record(new TaskTicked($issue, $actor, [JournalEntry::taskTicked($issue, $actor, $task->text, $command->done)]));
    }
}
