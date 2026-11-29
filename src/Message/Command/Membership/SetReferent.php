<?php

declare(strict_types=1);

namespace App\Message\Command\Membership;

/**
 * Makes the holder of a membership the referent of its role on a project,
 * or no longer: the membership is one of the project or of its workspace,
 * whichever gives the person that role there. One referent per role on a
 * project: naming one withdraws the other. Without an actor, the
 * administration decides; with one, the actor needs
 * `project.manage_members` on the project. Handled by SetReferentHandler.
 */
final readonly class SetReferent
{
    public function __construct(
        public int $projectId,
        public int $membershipId,
        public bool $referent = true,
        public ?int $actorId = null,
    ) {
    }
}
