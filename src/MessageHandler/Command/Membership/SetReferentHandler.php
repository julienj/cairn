<?php

declare(strict_types=1);

namespace App\MessageHandler\Command\Membership;

use App\Config\ConfigRegistry;
use App\Entity\ProjectReferent;
use App\Message\Command\Membership\SetReferent;
use App\MessageHandler\Command\ProjectActor;
use App\Repository\MembershipRepository;
use App\Repository\ProjectReferentRepository;
use App\Repository\ProjectRepository;
use App\Security\Permission;
use App\Security\Referents;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final class SetReferentHandler
{
    public function __construct(
        private readonly MembershipRepository $memberships,
        private readonly ProjectRepository $projects,
        private readonly ProjectReferentRepository $named,
        private readonly EntityManagerInterface $entityManager,
        private readonly ProjectActor $actor,
        private readonly Referents $referents,
        private readonly ConfigRegistry $config,
    ) {
    }

    public function __invoke(SetReferent $command): void
    {
        $project = $this->projects->find($command->projectId) ?? throw MembershipException::notFound('Project', $command->projectId);
        $this->actor->denyUnlessGranted($command->actorId, Permission::ProjectManageMembers, $project);
        $membership = $this->memberships->find($command->membershipId);
        if (null === $membership || !$membership->appliesTo($project)) {
            throw MembershipException::notFound('Membership', $command->membershipId);
        }

        $named = array_filter($this->named->findOn($project), static fn (ProjectReferent $named): bool => $named->getMembership()->getRole() === $membership->getRole());
        if (!$command->referent) {
            foreach ($named as $name) {
                if ($name->getMembership() === $membership) {
                    $this->entityManager->remove($name);
                }
            }

            return;
        }
        // only who would answer is named
        if (!$this->referents->canAnswer($membership, $project)) {
            throw MembershipException::cannotAnswer($membership->getUser()->getFullName(), $this->config->definition()->role($membership->getRole())->label);
        }
        // one referent per role and project: whoever else is named for this role gives way, however many there are
        $already = false;
        foreach ($named as $name) {
            if ($name->getMembership() === $membership) {
                $already = true;
            } else {
                $this->entityManager->remove($name);
            }
        }
        if (!$already) {
            $this->entityManager->persist(new ProjectReferent($project, $membership));
        }
    }
}
