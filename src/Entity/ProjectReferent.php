<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ProjectReferentRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * The referent a project names for a role: the membership of who answers,
 * its own or one of its workspace, since the role may be held either way.
 * A referent is named project by project, and nowhere else. It follows
 * the membership: gone with it, with the project, or when its role
 * changes (see Security\Referents). One per role and project, which
 * SetReferentHandler sees to.
 */
#[ORM\Entity(repositoryClass: ProjectReferentRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_project_referent', columns: ['project_id', 'membership_id'])]
class ProjectReferent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Project $project,

        /** A membership of the project, or of its workspace. */
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Membership $membership,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMembership(): Membership
    {
        return $this->membership;
    }
}
