<?php

declare(strict_types=1);

namespace App\Message\Command\Issue;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Rewrites a comment, or shows it to external users or hides it from
 * them (`private`, null keeps it). Both versions of the text go to the
 * journal. Handled by EditCommentHandler.
 */
final readonly class EditComment
{
    /**
     * @param list<string> $attachments uuids of the actor's pending files sent with the new version
     */
    public function __construct(
        public int $actorId,
        public int $commentId,
        #[Assert\NotBlank(normalizer: 'trim')]
        public string $body,
        public array $attachments = [],
        public ?bool $private = null,
    ) {
    }
}
