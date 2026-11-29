<?php

declare(strict_types=1);

namespace App\Twig\Components\Access;

use App\Automation\MissingReferents;
use App\Config\ConfigRegistry;
use App\Entity\Membership;
use App\Entity\Project;
use App\Entity\Team;
use App\Entity\TeamAccess;
use App\Entity\TeamMember;
use App\Entity\User;
use App\Entity\Workspace;
use App\Message\Command\Membership\GrantMembership;
use App\Message\Command\Membership\RevokeMembership;
use App\Message\Command\Membership\SetReferent;
use App\Message\Command\Team\GrantTeamAccess;
use App\Message\Command\Team\RevokeTeamAccess;
use App\Message\Command\User\InviteUser;
use App\Message\CommandBus;
use App\Message\QueryBus;
use App\Repository\AutomationRuleRepository;
use App\Repository\MembershipRepository;
use App\Repository\TeamAccessRepository;
use App\Repository\TeamMemberRepository;
use App\Repository\TeamRepository;
use App\Repository\UserRepository;
use App\Security\AccessControl;
use App\Security\Permission;
use App\Security\Referents;
use App\Security\RoleReferent;
use App\Security\Viewer;
use App\Twig\Components\DispatchesCommands;
use App\Twig\Components\ManagesRoleRows;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * The Access page of a project: who holds which role on it, people and
 * teams, laid out by role (`sections`). Under each role stands whoever
 * holds it there, whichever way it came (given on the project, inherited
 * from the workspace, through a team), since a person is asked what they
 * are here, once. The head of a role names its referent, chosen among
 * those who hold it (SetReferent), and the row of a person says it too.
 * A role is changed or widened from a menu on its row, for a team as for
 * a person, and what the project gave is taken back after a confirmation.
 * The rules are those of the commands; a refusal is shown in place.
 *
 * Whoever Cairn knows is added from the field closing the list
 * (AddsFromOneField); whoever has no account is invited from the dialog
 * beside it (Access:Invite), which tells this list when it is done
 * (`access:changed`). A member who has not chosen their password yet can
 * be invited again.
 *
 * The viewer acts, and the component lists accounts on demand, so it
 * checks who draws it each time (`guard()`), not only the page that
 * holds it.
 */
#[AsLiveComponent('Access:Project')]
final class OfProject
{
    use AddsFromOneField;
    use ComponentToolsTrait;
    use DefaultActionTrait;
    use DispatchesCommands;
    use ManagesRoleRows;

    #[LiveProp]
    public Project $project;

    /** @var list<Membership>|null read once per render, `align()` forgets it */
    private ?array $loadedMemberships = null;

    /** @var array<int, Membership>|null read once per render, `align()` forgets it */
    private ?array $loadedInherited = null;

    /** The access of a team whose removal waits for a confirmation. */
    #[LiveProp(writable: true)]
    public ?int $revokingTeam = null;

    /** @var array<string, list<Membership>>|null read once per render, `align()` forgets it */
    private ?array $loadedCandidates = null;

    /** @var array<int, string>|null read once per render, `align()` forgets it */
    private ?array $loadedWorkspaceTeamRoles = null;

    /** @var array<string, RoleReferent>|null read once per render, `align()` forgets it */
    private ?array $loadedReferents = null;

    /** @var array<int, list<TeamAccess>>|null what teams give to who has a row, by user id; read once per render, `align()` forgets it */
    private ?array $loadedTeamGrants = null;

    public function __construct(
        private readonly MembershipRepository $memberships,
        private readonly UserRepository $users,
        private readonly QueryBus $queries,
        private readonly ConfigRegistry $config,
        private readonly TranslatorInterface $translator,
        private readonly Viewer $viewer,
        private readonly Referents $referents,
        private readonly Security $security,
        private readonly TeamRepository $teams,
        private readonly TeamAccessRepository $teamAccesses,
        private readonly AccessControl $access,
        private readonly TeamMemberRepository $teamMembers,
        private readonly MissingReferents $missingReferents,
        private readonly AutomationRuleRepository $rules,
    ) {
    }

    /**
     * Who draws the component, and calls its actions, each time: whoever
     * manages the members of the project. It lists the accounts of the
     * instance, which the address of the page alone must not give.
     */
    #[PostMount]
    #[PostHydrate]
    public function guard(): void
    {
        if (!$this->security->isGranted(Permission::ProjectManageMembers->value, $this->project)) {
            throw new AccessDeniedException('Managing these accesses needs project.manage_members on the project.');
        }
    }

    /**
     * @return list<Membership>
     */
    public function getMemberships(): array
    {
        return $this->loadedMemberships ??= $this->loadMemberships();
    }

    /**
     * The roles inherited from its workspace, by user id.
     *
     * @return array<int, Membership>
     */
    public function getInherited(): array
    {
        return $this->loadedInherited ??= $this->loadInherited();
    }

    /**
     * The page: one section per role someone holds there,
     * in the order of the configuration, each with who holds it, people
     * then teams, whichever way it came, and its referent. A person
     * stands under the role they have on the project (the broadest of
     * what they were given, a team included), once; `source` says which
     * way it came: `project` (given here), `workspace` (inherited) or
     * `team`. Whoever holds a role through a team only is read in the
     * row of that team.
     *
     * @return list<array{role: string, label: string, referent: User|null, note: string|null, name: string, named: Membership|null, candidates: list<Membership>, rows: list<array<string, mixed>>}>
     */
    public function getSections(): array
    {
        $rows = [];
        $direct = [];
        foreach ($this->getMemberships() as $membership) {
            $direct[(int) $membership->getUser()->getId()] = $membership;
        }
        $inherited = $this->getInherited();
        // every row asks what its person holds: read for all of them at once
        $this->access->warm($this->getPeople());
        $resolved = $this->getResolved();
        $candidates = $this->getCandidatesByRole();
        foreach (array_keys($direct + $inherited) as $userId) {
            $own = $direct[$userId] ?? null;
            $fromWorkspace = $inherited[$userId] ?? null;
            $user = ($own ?? $fromWorkspace)?->getUser() ?? throw new \LogicException('A row has a membership.');
            $role = $this->access->roleOn($user, $this->project) ?? throw new \LogicException('A member holds a role.');
            $source = match ($role) {
                $own?->getRole() => 'project',
                $fromWorkspace?->getRole() => 'workspace',
                default => 'team',
            };
            $carrier = match ($source) {
                'project' => $own,
                'workspace' => $fromWorkspace,
                default => null,
            };
            $referent = $resolved[$role] ?? null;
            $rows[$role][] = [
                'kind' => 'person',
                'user' => $user,
                'source' => $source,
                'membership' => $carrier,
                // an access given here that a broader role, come from elsewhere, leaves without effect
                'idle' => 'project' !== $source ? $own : null,
                'underLabel' => 'project' === $source && null !== $fromWorkspace ? $this->roleLabel($fromWorkspace->getRole()) : null,
                'idleLabel' => 'project' !== $source && null !== $own ? $this->roleLabel($own->getRole()) : null,
                'teams' => 'team' === $source ? $this->teamsGiving($user, $role) : '',
                // what the project gives them is theirs to change, whichever way their role came
                'roles' => $user->isActive() ? $this->rolesFor($user) : [],
                'referent' => null !== $referent && $referent->holds && $referent->named()->getId() === $user->getId(),
                'candidate' => null !== $carrier && \in_array($carrier, $candidates[$role] ?? [], true),
            ];
        }

        $definition = $this->config->definition();
        $workspaceAccesses = [];
        foreach ($this->teamAccesses->findOnWorkspace($this->project->getWorkspace()) as $access) {
            $workspaceAccesses[(int) $access->getTeam()->getId()] = $access;
        }
        $projectAccesses = $this->teamAccesses->findOnProject($this->project);
        $members = $this->teamMembers->findOfTeams(array_map(static fn (TeamAccess $access): Team => $access->getTeam(), [...array_values($workspaceAccesses), ...$projectAccesses]));
        $membersOf = static fn (Team $team): string => implode(', ', array_map(static fn (TeamMember $member): string => $member->getUser()->getFullName(), $members[(int) $team->getId()] ?? []));
        foreach ($projectAccesses as $access) {
            $team = $access->getTeam();
            $under = $workspaceAccesses[(int) $team->getId()] ?? null;
            unset($workspaceAccesses[(int) $team->getId()]);
            // what the project gave stands unless the workspace gives as much since: it is then without effect, as for a person
            $effective = null === $under || $definition->roleRank($access->getRole()) < $definition->roleRank($under->getRole());
            $rows[$effective ? $access->getRole() : $under->getRole()][] = [
                'kind' => 'team',
                'team' => $team,
                'source' => $effective ? 'project' : 'workspace',
                'own' => $access,
                'underLabel' => $effective && null !== $under ? $this->roleLabel($under->getRole()) : null,
                'idleLabel' => $effective ? null : $this->roleLabel($access->getRole()),
                'members' => $membersOf($team),
                'roles' => $this->teamRolesFor($team),
            ];
        }
        foreach ($workspaceAccesses as $access) {
            $team = $access->getTeam();
            $rows[$access->getRole()][] = ['kind' => 'team', 'team' => $team, 'source' => 'workspace', 'own' => null, 'underLabel' => null, 'idleLabel' => null, 'members' => $membersOf($team), 'roles' => $this->teamRolesFor($team)];
        }

        $sections = [];
        foreach ($definition->roles as $role) {
            $referent = $resolved[$role->id] ?? null;
            if (!isset($rows[$role->id]) && null === $referent) {
                continue;
            }
            $sections[] = [
                'role' => $role->id,
                'label' => $role->label,
                'referent' => $referent?->user(),
                'note' => match (true) {
                    null === $referent => 'none',
                    !$referent->holds => 'idle',
                    default => null,
                },
                'name' => (string) $referent?->named()->getFullName(),
                'named' => $referent?->membership,
                'candidates' => $candidates[$role->id] ?? [],
                'rows' => $rows[$role->id] ?? [],
            ];
        }

        return $sections;
    }

    /**
     * The roles its active rules aim at through a referent
     * nobody answers as, which the page says first (Automation\MissingReferents).
     *
     * @return array<string, array{label: string, reason: string, name: string}>
     */
    public function getMissingReferents(): array
    {
        return $this->missingReferents->of($this->project, $this->rules->findByProject($this->project), $this->getResolved());
    }

    /**
     * The teams that give someone a role on the project, by name.
     */
    private function teamsGiving(User $user, string $role): string
    {
        $this->loadedTeamGrants ??= $this->teamAccesses->findByMembers($this->getPeople());
        $names = [];
        foreach ($this->loadedTeamGrants[(int) $user->getId()] ?? [] as $access) {
            if ($access->appliesTo($this->project) && $access->getRole() === $role) {
                $names[] = $access->getTeam()->getName();
            }
        }

        return implode(', ', array_unique($names));
    }

    /**
     * Whoever has a row on the page: a membership on the project or on
     * its workspace.
     *
     * @return list<User>
     */
    private function getPeople(): array
    {
        $people = [];
        foreach ([...$this->getMemberships(), ...array_values($this->getInherited())] as $membership) {
            $people[(int) $membership->getUser()->getId()] = $membership->getUser();
        }

        return array_values($people);
    }

    /**
     * Who the project named for each role, read once per render: every
     * row asks.
     *
     * @return array<string, RoleReferent>
     */
    private function getResolved(): array
    {
        return $this->loadedReferents ??= $this->referents->resolve($this->project);
    }

    /**
     * Who may answer for each role on the project: the active accounts
     * whose role there is that one, by a direct membership or by the one
     * of the workspace. Someone given a broader role, by the project, by
     * the workspace since, or by a team, holds that one and answers for
     * no other.
     *
     * @return array<string, list<Membership>> by role id, the members of the project first
     */
    private function getCandidatesByRole(): array
    {
        if (null !== $this->loadedCandidates) {
            return $this->loadedCandidates;
        }
        $candidates = [];
        $seen = [];
        // the access of the project first: who holds the same role both ways is offered once
        foreach ([...$this->getMemberships(), ...array_values($this->getInherited())] as $membership) {
            $userId = (int) $membership->getUser()->getId();
            if (!isset($seen[$userId]) && $this->referents->canAnswer($membership, $this->project)) {
                $seen[$userId] = true;
                $candidates[$membership->getRole()][] = $membership;
            }
        }

        return $this->loadedCandidates = $candidates;
    }

    /**
     * The roles that may go to the user here: no internal-only role for
     * an external one, and only those wider than the role they inherit
     * from the workspace.
     *
     * @return array<string, string> role id => label
     */
    public function rolesFor(User $user): array
    {
        return $this->config->definition()->rolesFor($user->isInternal(), ($this->getInherited()[(int) $user->getId()] ?? null)?->getRole());
    }

    /**
     * What a team may be given there, as `stateOf()` says
     * it of an account: it shows either way, with the reason when it
     * cannot be chosen.
     */
    public function teamStateOf(Team $team): string
    {
        if (null !== $this->teamAccesses->findOne($team, $this->project)) {
            return self::MEMBER;
        }

        return [] === $this->teamRolesFor($team) ? self::CEILING : self::EXISTING;
    }

    /**
     * The roles a team may be given on the project: no internal-only role
     * for an external team, and only what widens the role it holds on the
     * workspace (the rules of GrantTeamAccess).
     *
     * @return array<string, string> role id => label
     */
    public function teamRolesFor(Team $team): array
    {
        return $this->config->definition()->rolesFor($team->isInternal(), $this->getWorkspaceTeamAccesses()[(int) $team->getId()] ?? null);
    }

    /**
     * The roles the workspace gives to teams, read once per render.
     *
     * @return array<int, string> team id => role
     */
    private function getWorkspaceTeamAccesses(): array
    {
        if (null === $this->loadedWorkspaceTeamRoles) {
            $this->loadedWorkspaceTeamRoles = [];
            foreach ($this->teamAccesses->findOnWorkspace($this->project->getWorkspace()) as $access) {
                $this->loadedWorkspaceTeamRoles[(int) $access->getTeam()->getId()] = $access->getRole();
            }
        }

        return $this->loadedWorkspaceTeamRoles;
    }

    /**
     * What an account may be given there, one of the
     * constants. Only `existing` is chosen.
     */
    public function stateOf(User $user): string
    {
        if (!$user->isActive()) {
            return self::DEACTIVATED;
        }
        foreach ($this->getMemberships() as $membership) {
            if ($membership->getUser()->getId() === $user->getId()) {
                return self::MEMBER;
            }
        }

        return [] === $this->rolesFor($user) ? self::CEILING : self::EXISTING;
    }

    #[LiveAction]
    public function grant(CommandBus $commands): void
    {
        $this->error = null;
        $chosen = $this->getChosen();
        $team = $this->getChosenTeam();
        $command = match (true) {
            null !== $chosen => new GrantMembership((int) $chosen->getId(), null, $this->project->getId(), $this->newRole, $this->actorId()),
            null !== $team => new GrantTeamAccess((int) $team->getId(), null, $this->project->getId(), $this->newRole, $this->actorId()),
            default => null,
        };
        if (null === $command || '' === $this->newRole) {
            $this->error = $this->translator->trans('admin.access.incomplete');

            return;
        }
        if (!$this->tryCommand($commands, $command)) {
            return;
        }

        $this->reset();
        $this->done('admin.access.granted');
    }

    /**
     * Gives someone a role there, the one they hold on it
     * changed or the one they inherit widened; the rules are
     * GrantMembership's.
     */
    #[LiveAction]
    public function setRole(CommandBus $commands, #[LiveArg] int $user, #[LiveArg] string $role): void
    {
        $this->error = null;
        // only for who has a row on the page, and may still be given a role: the field adds the others
        $holder = array_find([...$this->getMemberships(), ...array_values($this->getInherited())], static fn (Membership $membership): bool => $membership->getUser()->getId() === $user)?->getUser();
        if (null === $holder || !$holder->isActive()) {
            return;
        }
        if ($this->tryCommand($commands, new GrantMembership($user, null, $this->project->getId(), $role, $this->actorId()))) {
            $this->done('admin.access.changed');
        }
    }

    /**
     * The same for a team (GrantTeamAccess).
     */
    #[LiveAction]
    public function setTeamRole(CommandBus $commands, #[LiveArg] int $team, #[LiveArg] string $role): void
    {
        $this->error = null;
        if ($this->tryCommand($commands, new GrantTeamAccess($team, null, $this->project->getId(), $role, $this->actorId()))) {
            $this->done('admin.access.changed');
        }
    }

    #[LiveAction]
    public function confirmRevokeTeam(#[LiveArg] int $access): void
    {
        $this->revokingTeam = $access;
    }

    #[LiveAction]
    public function cancelRevokeTeam(): void
    {
        $this->revokingTeam = null;
    }

    /**
     * Takes back the role it gave a team, confirmed in place.
     */
    #[LiveAction]
    public function revokeTeam(CommandBus $commands): void
    {
        $this->error = null;
        $access = null !== $this->revokingTeam ? $this->teamAccesses->find($this->revokingTeam) : null;
        // only what the project gave is taken back from its page
        if (null !== $access && $access->getProject()?->getId() === $this->project->getId() && $this->tryCommand($commands, new RevokeTeamAccess($this->revokingTeam, $this->actorId()))) {
            $this->done('admin.access.revoked');
        }
        $this->revokingTeam = null;
    }

    /**
     * Someone was invited from the dialog of the page: the list is read again.
     */
    #[LiveListener('access:changed')]
    public function refresh(): void
    {
        $this->align();
    }

    /**
     * Sends a member their invitation again.
     */
    #[LiveAction]
    public function resend(CommandBus $commands, #[LiveArg] int $user): void
    {
        $this->error = null;
        if ($this->tryCommand($commands, new InviteUser($user, $this->actorId(), $this->project->getId()))) {
            $this->done('project.access.resent');
        }
    }

    /**
     * Makes the member of a row the referent of their role, or no longer.
     */
    #[LiveAction]
    public function setReferent(CommandBus $commands, #[LiveArg] int $membership, #[LiveArg] int $referent): void
    {
        $this->error = null;
        if ($this->tryCommand($commands, new SetReferent((int) $this->project->getId(), $membership, 1 === $referent, $this->actorId()))) {
            $this->done(1 === $referent ? 'admin.access.referent_designated' : 'admin.access.referent_withdrawn');
        }
    }

    #[LiveAction]
    public function revoke(CommandBus $commands): void
    {
        $this->error = null;
        $membership = null !== $this->revoking ? $this->memberships->find($this->revoking) : null;
        // only what the project gave is taken back from its page
        if (null !== $membership && $membership->getProject()?->getId() === $this->project->getId() && $this->tryCommand($commands, new RevokeMembership((int) $this->revoking, $this->actorId()))) {
            $this->done('admin.access.revoked');
        }
        $this->revoking = null;
    }

    private function actorId(): ?int
    {
        return $this->viewer->get()->getId();
    }

    private function reset(): void
    {
        $this->newRole = '';
        $this->search = '';
        $this->chosenId = null;
        $this->chosenTeamId = null;
        $this->loadedSuggestions = null;
    }

    /**
     * Reads the page again after a command.
     */
    private function align(): void
    {
        $this->loadedMemberships = null;
        $this->loadedInherited = null;
        $this->loadedCandidates = null;
        $this->loadedReferents = null;
        $this->loadedTeamGrants = null;
        $this->loadedWorkspaceTeamRoles = null;
    }

    /**
     * @return list<Membership>
     */
    private function loadMemberships(): array
    {
        return $this->memberships->findOnProject($this->project);
    }

    /**
     * @return array<int, Membership>
     */
    private function loadInherited(): array
    {
        $inherited = [];
        foreach ($this->memberships->findOnWorkspace($this->project->getWorkspace()) as $membership) {
            $inherited[(int) $membership->getUser()->getId()] = $membership;
        }

        return $inherited;
    }
}
