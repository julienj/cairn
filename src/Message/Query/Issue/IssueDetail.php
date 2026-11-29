<?php

declare(strict_types=1);

namespace App\Message\Query\Issue;

use App\Config\Definition\PlaceDefinition;
use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Issue;

/**
 * The issue page: the entity itself, plus what no entity carries, computed
 * for the viewer.
 */
final readonly class IssueDetail
{
    /**
     * @param PlaceDefinition      $place       the current place
     * @param list<TimelineEntry>  $timeline    comments and journal entries the viewer may see, oldest first; a comment that came with an action appears once, with its entry
     * @param list<Attachment>     $attachments the files of the issue and of the comments the viewer may see, oldest first
     * @param array<string, Issue> $linked      the issues its history names as linked or unlinked, by key, those the viewer may see only: the journal keeps a key, which says nothing of who may follow it
     */
    public function __construct(
        public Issue $issue,
        public PlaceDefinition $place,
        public array $timeline,
        public array $attachments = [],
        public array $linked = [],
    ) {
    }

    /**
     * The files of the issue itself, its Files block.
     *
     * @return list<Attachment>
     */
    public function issueAttachments(): array
    {
        return array_values(array_filter($this->attachments, static fn (Attachment $attachment): bool => null === $attachment->getComment()));
    }

    /**
     * The files that came with a comment, shown under it.
     *
     * @return list<Attachment>
     */
    public function commentAttachments(Comment $comment): array
    {
        return array_values(array_filter($this->attachments, static fn (Attachment $attachment): bool => $attachment->getComment() === $comment));
    }
}
