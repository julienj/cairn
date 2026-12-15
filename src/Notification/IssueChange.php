<?php

declare(strict_types=1);

namespace App\Notification;

use App\Entity\Comment;
use App\Entity\JournalEntry;
use App\Entity\User;

/**
 * What one command did to an issue, as one recipient may read it: the
 * journal lines it wrote and the comment that came with it.
 */
final readonly class IssueChange
{
    /**
     * @param list<JournalEntry> $entries
     * @param ?string            $name    who wrote an imported comment, when they have no account: neither a person here nor a rule
     */
    public function __construct(
        public ?User $actor,
        public \DateTimeImmutable $at,
        public array $entries,
        public ?Comment $comment,
        public ?string $rule = null,
        public ?string $name = null,
    ) {
    }

    /**
     * A comment that reaches a reader with no line of the journal (shown
     * to external users, or posted): it reads as written by its author,
     * whoever let them read it.
     */
    public static function ofComment(Comment $comment, \DateTimeImmutable $at): self
    {
        return new self($comment->getAuthor(), $at, [], $comment, $comment->getSignature(), null === $comment->getAuthor() && !$comment->isByRule() ? $comment->getAuthorName() : null);
    }

    /** Who the change reads as made by: the person, the name an import kept, or the automation rule. */
    public function by(): string
    {
        return $this->actor?->getFullName() ?? $this->name ?? (string) $this->rule;
    }

    /** Whether an automation rule acted: nobody did, and no name stands for someone. */
    public function isByRule(): bool
    {
        return null === $this->actor && null === $this->name;
    }

    /** What tells whether two changes in a row were made by the same person, or the same rule: the mail names them once. */
    public function authorKey(): string
    {
        return match (true) {
            null !== $this->actor => 'user-'.$this->actor->getId(),
            null !== $this->name => 'name-'.$this->name,
            default => 'rule-'.$this->rule,
        };
    }
}
