<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Membership;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\ProjectReferentRepository;

/**
 * Who a role answers through on a project: the member the project named
 * as its referent, among those who hold the role there, directly or
 * through its workspace. A referent is named project by project: nobody
 * is one by default, so a role may have none; what names one (the
 * automation rules) then does nothing. A name only holds while the
 * account is active and the role is still the one the person has on the
 * project: a referent given a broader role there is no longer the
 * referent of the first.
 */
final class Referents
{
    public function __construct(
        private readonly ProjectReferentRepository $named,
        private readonly AccessControl $access,
    ) {
    }

    public function of(Project $project, string $role): ?User
    {
        return $this->all($project)[$role] ?? null;
    }

    /**
     * Who is named as the referent of each role, whether the name still
     * holds or not: what explains a role without a referent when someone
     * was named (a deactivated account, another role since).
     *
     * @return array<string, User> by role id
     */
    public function marked(Project $project): array
    {
        return array_map(static fn (RoleReferent $referent): User => $referent->named(), $this->resolve($project));
    }

    /**
     * @return array<string, User> role id => its referent on the project
     */
    public function all(Project $project): array
    {
        return array_filter(array_map(static fn (RoleReferent $referent): ?User => $referent->user(), $this->resolve($project)));
    }

    /**
     * Whether the holder of a membership may answer for its role on the
     * project: an active account, whose role there is that very one. A
     * broader role, given by the project, by its workspace or by a team,
     * is the one they hold then. The one place that says so: who may be
     * named (SetReferent), and whether a name still holds.
     */
    public function canAnswer(Membership $membership, Project $project): bool
    {
        return $membership->getUser()->isActive() && $this->access->roleOn($membership->getUser(), $project) === $membership->getRole();
    }

    /**
     * The roles someone is named for on the project, and whether each
     * name holds: what the Access page of a project shows.
     *
     * @return array<string, RoleReferent> by role id
     */
    public function resolve(Project $project): array
    {
        $referents = [];
        foreach ($this->named->findOn($project) as $named) {
            $membership = $named->getMembership();
            $referents[$membership->getRole()] ??= new RoleReferent($membership, $this->canAnswer($membership, $project));
        }

        return $referents;
    }
}
