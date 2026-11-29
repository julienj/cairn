<?php

declare(strict_types=1);

namespace App\Twig\Components\Access;

use App\Config\ConfigRegistry;
use App\Entity\Membership;
use App\Entity\Team;
use App\Entity\TeamAccess;
use App\Entity\TeamMember;
use App\Entity\User;
use App\Entity\Workspace;
use App\Message\Command\Membership\GrantMembership;
use App\Message\Command\Membership\RevokeMembership;
use App\Message\Command\Team\GrantTeamAccess;
use App\Message\Command\Team\RevokeTeamAccess;
use App\Message\Command\User\InviteUser;
use App\Message\CommandBus;
use App\Message\QueryBus;
use App\Repository\MembershipRepository;
use App\Repository\TeamAccessRepository;
use App\Repository\TeamMemberRepository;
use App\Repository\TeamRepository;
use App\Repository\UserRepository;
use App\Security\AccessControl;
use App\Twig\Components\DispatchesCommands;
use App\Twig\Components\ManagesRoleRows;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * The Access page of a workspace, in the administration: who holds which
 * role on it, people and teams, laid out by role as the page of a
 * project is (`sections`, Access:Project), without what a project adds
 * to it: nothing is inherited here, and no referent is named. A person
 * stands under the role they have on the workspace, once; a team may
 * give them a broader one than their own access, which the row says. A
 * role is changed from a menu on its row and taken back after a
 * confirmation; a person or a team is added from the field closing the
 * list (AddsFromOneField). The rules are those of the commands; a
 * refusal is shown in place. The administration acts, without an actor.
 */
#[AsLiveComponent('Access:Workspace')]
final class OfWorkspace
{
    use AddsFromOneField;
    use ComponentToolsTrait;
    use DefaultActionTrait;
    use DispatchesCommands;
    use ManagesRoleRows;

    #[LiveProp]
    public Workspace $workspace;

    /** The access of a team whose removal waits for a confirmation. */
    #[LiveProp(writable: true)]
    public ?int $revokingTeam = null;

    /** @var list<Membership>|null read once per render, `align()` forgets it */
    private ?array $loadedMemberships = null;

    public function __construct(
        private readonly MembershipRepository $memberships,
        private readonly UserRepository $users,
        private readonly TeamRepository $teams,
        private readonly TeamAccessRepository $teamAccesses,
        private readonly TeamMemberRepository $teamMembers,
        private readonly QueryBus $queries,
        private readonly ConfigRegistry $config,
        private readonly TranslatorInterface $translator,
        private readonly AccessControl $access,
        private readonly Security $security,
    ) {
    }

    /**
     * Who draws the component, and calls its actions, each time: the
     * administration. It lists the accounts of the instance.
     */
    #[PostMount]
    #[PostHydrate]
    public function guard(): void
    {
        if (!$this->security->isGranted('ROLE_ADMIN')) {
            throw new AccessDeniedException('The accesses of a workspace are the administration\'s.');
        }
    }

    /**
     * One section per role someone holds on the workspace, in the order
     * of the configuration, each with who holds it, people then teams.
     * `source` says which way the role of a person came: `workspace`
     * (their own access) or `team`.
     *
     * @return list<array{role: string, label: string, rows: list<array<string, mixed>>}>
     */
    public function getSections(): array
    {
        $rows = [];
        $people = array_map(static fn (Membership $membership): User => $membership->getUser(), $this->getMemberships());
        // every row asks what its person holds: read for all of them at once
        $this->access->warm($people);
        $teamGrants = $this->teamAccesses->findByMembers($people);
        foreach ($this->getMemberships() as $membership) {
            $user = $membership->getUser();
            $role = $this->access->roleOn($user, $this->workspace) ?? $membership->getRole();
            $own = $role === $membership->getRole();
            $rows[$role][] = [
                'kind' => 'person',
                'user' => $user,
                'source' => $own ? 'workspace' : 'team',
                'membership' => $membership,
                'teams' => $own ? '' : $this->teamsGiving($teamGrants[(int) $user->getId()] ?? [], $role),
                'ownLabel' => $this->roleLabel($membership->getRole()),
                // the role of the access is changed by its menu, whichever way the one they hold came
                'roles' => $this->rolesFor($user),
            ];
        }
        $accesses = $this->teamAccesses->findOnWorkspace($this->workspace);
        $members = $this->teamMembers->findOfTeams(array_map(static fn (TeamAccess $access): Team => $access->getTeam(), $accesses));
        foreach ($accesses as $access) {
            $team = $access->getTeam();
            $names = implode(', ', array_map(static fn (TeamMember $member): string => $member->getUser()->getFullName(), $members[(int) $team->getId()] ?? []));
            $rows[$access->getRole()][] = ['kind' => 'team', 'team' => $team, 'access' => $access, 'members' => $names, 'roles' => $this->teamRolesFor($team)];
        }

        $sections = [];
        foreach ($this->config->definition()->roles as $role) {
            if (isset($rows[$role->id])) {
                $sections[] = ['role' => $role->id, 'label' => $role->label, 'rows' => $rows[$role->id]];
            }
        }

        return $sections;
    }

    /**
     * The roles that may go to the user: an external one gets no
     * internal-only role.
     *
     * @return array<string, string> role id => label
     */
    public function rolesFor(User $user): array
    {
        return $this->config->definition()->rolesFor($user->isInternal());
    }

    /**
     * The same for a team: no internal-only role for an external one.
     *
     * @return array<string, string> role id => label
     */
    public function teamRolesFor(Team $team): array
    {
        return $this->config->definition()->rolesFor($team->isInternal());
    }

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

        return self::EXISTING;
    }

    public function teamStateOf(Team $team): string
    {
        return null !== $this->teamAccesses->findOne($team, $this->workspace) ? self::MEMBER : self::EXISTING;
    }

    /**
     * Gives the role to whoever was chosen in the field, a person or a team.
     */
    #[LiveAction]
    public function grant(CommandBus $commands): void
    {
        $this->error = null;
        $chosen = $this->getChosen();
        $team = $this->getChosenTeam();
        $command = match (true) {
            null !== $chosen => new GrantMembership((int) $chosen->getId(), $this->workspace->getId(), null, $this->newRole),
            null !== $team => new GrantTeamAccess((int) $team->getId(), $this->workspace->getId(), null, $this->newRole),
            default => null,
        };
        if (null === $command || '' === $this->newRole) {
            $this->error = $this->translator->trans('admin.access.incomplete');

            return;
        }
        if (!$this->tryCommand($commands, $command)) {
            return;
        }

        $this->search = '';
        $this->onSearchChanged();
        $this->done('admin.access.granted');
    }

    #[LiveAction]
    public function setRole(CommandBus $commands, #[LiveArg] int $user, #[LiveArg] string $role): void
    {
        $this->error = null;
        // only for who has a row on the page: the field adds the others
        if (null === array_find($this->getMemberships(), static fn (Membership $membership): bool => $membership->getUser()->getId() === $user)) {
            return;
        }
        if ($this->tryCommand($commands, new GrantMembership($user, $this->workspace->getId(), null, $role))) {
            $this->done('admin.access.changed');
        }
    }

    #[LiveAction]
    public function setTeamRole(CommandBus $commands, #[LiveArg] int $team, #[LiveArg] string $role): void
    {
        $this->error = null;
        if ($this->tryCommand($commands, new GrantTeamAccess($team, $this->workspace->getId(), null, $role))) {
            $this->done('admin.access.changed');
        }
    }

    #[LiveAction]
    public function revoke(CommandBus $commands): void
    {
        $this->error = null;
        $membership = null !== $this->revoking ? $this->memberships->find($this->revoking) : null;
        // only an access of this workspace is taken back from its page
        if (null !== $membership && $membership->isOn($this->workspace) && $this->tryCommand($commands, new RevokeMembership((int) $this->revoking))) {
            $this->done('admin.access.revoked');
        }
        $this->revoking = null;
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

    #[LiveAction]
    public function revokeTeam(CommandBus $commands): void
    {
        $this->error = null;
        $access = null !== $this->revokingTeam ? $this->teamAccesses->find($this->revokingTeam) : null;
        if (null !== $access && $access->getWorkspace()?->getId() === $this->workspace->getId() && $this->tryCommand($commands, new RevokeTeamAccess((int) $this->revokingTeam))) {
            $this->done('admin.access.revoked');
        }
        $this->revokingTeam = null;
    }

    /**
     * Sends a member their invitation again.
     */
    #[LiveAction]
    public function resend(CommandBus $commands, #[LiveArg] int $user): void
    {
        $this->error = null;
        if ($this->tryCommand($commands, new InviteUser($user))) {
            $this->done('project.access.resent');
        }
    }

    /**
     * @return list<Membership>
     */
    private function getMemberships(): array
    {
        return $this->loadedMemberships ??= $this->memberships->findOnWorkspace($this->workspace);
    }

    /**
     * @param list<TeamAccess> $accesses what the teams of someone hold
     */
    private function teamsGiving(array $accesses, string $role): string
    {
        $names = [];
        foreach ($accesses as $access) {
            if ($access->isOn($this->workspace) && $access->getRole() === $role) {
                $names[] = $access->getTeam()->getName();
            }
        }

        return implode(', ', array_unique($names));
    }

    private function align(): void
    {
        $this->loadedMemberships = null;
    }
}
