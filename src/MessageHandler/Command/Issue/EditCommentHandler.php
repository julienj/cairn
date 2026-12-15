<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\Issue;

use App\Entity\JournalEntry;
use App\Event\CommentEdited;
use App\Message\Command\Issue\EditComment;
use App\Repository\JournalEntryRepository;
use App\Security\AccessControl;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A comment shown to external users, or hidden from them
 * (AccessControl::canChangeCommentVisibility()), takes along the entry of
 * the action it came with, private as long as it is, and its files, which
 * follow it anyway. A rewriting is always journaled privately
 * (JournalEntry::commentEdited()), so nothing of a comment that is hidden
 * stays in the sight of external users.
 */
#[AsMessageHandler(bus: 'command.bus')]
final class EditCommentHandler
{
    public function __construct(
        private readonly IssueHandlerSupport $support,
        private readonly AccessControl $access,
        private readonly JournalEntryRepository $journal,
    ) {
    }

    public function __invoke(EditComment $command): void
    {
        $actor = $this->support->actor($command->actorId);
        $comment = $this->support->editableComment($actor, $command->commentId);
        $issue = $comment->getIssue();

        $previous = $comment->getBody();
        // An imported body keeps the blanks around it: sent back as it is with another visibility, it is not rewritten.
        $rewritten = trim($previous) !== trim($command->body);
        $hide = true === $command->private && !$comment->isPrivate();
        $show = false === $command->private && $comment->isPrivate();
        if ($hide || $show) {
            $this->support->denyUnless($this->access->canChangeCommentVisibility($actor, $comment), 'change the visibility of this comment');
        }

        $entries = [];
        if ($hide) {
            $comment->makePrivate();
        }
        if ($rewritten) {
            $comment->edit($command->body);
            $entries[] = JournalEntry::commentEdited($issue, $actor, $comment, $previous, $comment->getBody());
        }
        if ($show) {
            $comment->makePublic();
        }
        if ($hide || $show) {
            $entries[] = JournalEntry::commentVisibilityChanged($issue, $actor, $comment);
            foreach ($this->journal->findByComment($comment) as $linked) {
                $linked->followComment();
            }
        }

        $this->support->claimAttachments($actor, $issue, $command->attachments, $comment->getBody(), $comment);
        if ([] !== $entries) {
            $this->support->record(new CommentEdited($issue, $actor, $entries, $comment));
        } else {
            $issue->touch();
        }
    }
}
