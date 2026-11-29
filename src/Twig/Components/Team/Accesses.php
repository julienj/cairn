<?php

declare(strict_types=1);

namespace App\Twig\Components\Team;

use App\Config\ConfigRegistry;
use App\Entity\Project;
use App\Entity\Team;
use App\Entity\TeamAccess;
use App\Entity\Workspace;
use App\Message\Command\Team\GrantTeamAccess;
use App\Message\Command\Team\RevokeTeamAccess;
use App\Message\CommandBus;
use App\Message\Query\Project\ListProjects;
use App\Message\Query\Workspace\ListWorkspaces;
use App\Message\QueryBus;
use App\Repository\TeamAccessRepository;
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
 * The accesses of a team, on its page of the administration: where it
 * holds a role, one row per workspace or project. A role is granted on a
 * workspace or a project picked in a searchable list, changed, and taken
 * back after a confirmation in place. The rules are GrantTeamAccess's; a
 * refusal is shown in place. Which teams hold a role on a workspace or
 * on a project is on the Access page of each (Access:Workspace,
 * Access:Project).
 */
#[AsLiveComponent('Team:Accesses')]
final class Accesses
{
    use ComponentToolsTrait;
    use DefaultActionTrait;
    use DispatchesCommands;
    use ManagesRoleRows;

    /** @var array<int, string> access id => role, bound to the select of each row */
    #[LiveProp(writable: true)]
    public array $roles = [];

    #[LiveProp]
    public Team $team;

    /** Where the new role applies, `workspace-3` or `project-5`. */
    #[LiveProp(writable: true)]
    public string $newTarget = '';

    #[LiveProp(writable: true)]
    public string $newRole = '';

    /** @var list<TeamAccess>|null read once per render, `align()` forgets it */
    private ?array $loadedAccesses = null;

    /** @var list<array{workspace: Workspace, projects: list<Project>}>|null read once per render */
    private ?array $loadedTargets = null;

    public function __construct(
        private readonly TeamAccessRepository $accesses,
        private readonly QueryBus $queries,
        private readonly ConfigRegistry $config,
        private readonly TranslatorInterface $translator,
        private readonly Security $security,
    ) {
    }

    public function mount(Team $team): void
    {
        $this->team = $team;
        $this->align();
    }

    /**
     * Who draws the component, and calls its actions, each time: the
     * administration.
     */
    #[PostMount]
    #[PostHydrate]
    public function guard(): void
    {
        if (!$this->security->isGranted('ROLE_ADMIN')) {
            throw new AccessDeniedException('Managing the accesses of the teams is the administration\'s.');
        }
    }

    /**
     * @return list<TeamAccess>
     */
    public function getAccesses(): array
    {
        return $this->loadedAccesses ??= $this->accesses->findOfTeam($this->team);
    }

    /**
     * The workspaces, each with its projects.
     *
     * @return list<array{workspace: Workspace, projects: list<Project>}>
     */
    public function getTargets(): array
    {
        if (null === $this->loadedTargets) {
            $projects = [];
            foreach ($this->queries->ask(new ListProjects()) as $project) {
                $projects[(int) $project->getWorkspace()->getId()][] = $project;
            }
            $this->loadedTargets = [];
            foreach ($this->queries->ask(new ListWorkspaces()) as $workspace) {
                $this->loadedTargets[] = ['workspace' => $workspace, 'projects' => $projects[(int) $workspace->getId()] ?? []];
            }
        }

        return $this->loadedTargets;
    }

    /**
     * What the chosen target reads as, for the picker's button.
     */
    public function getTargetLabel(): ?string
    {
        [$kind, $id] = explode('-', $this->newTarget.'-', 3) + [1 => ''];
        foreach ($this->getTargets() as ['workspace' => $workspace, 'projects' => $projects]) {
            if ('workspace' === $kind && $workspace->getId() === (int) $id) {
                return $this->translator->trans('admin.access.whole_workspace', ['%name%' => $workspace->getName()]);
            }
            foreach ($projects as $project) {
                if ('project' === $kind && $project->getId() === (int) $id) {
                    return $project->getIssuePrefix().' · '.$project->getName();
                }
            }
        }

        return null;
    }

    /**
     * The roles a team may be given here: none of the internal-only ones
     * for an external team.
     *
     * @return array<string, string> role id => label
     */
    public function rolesFor(): array
    {
        return $this->config->definition()->rolesFor($this->team->isInternal());
    }

    #[LiveAction]
    public function chooseTarget(#[LiveArg] string $target): void
    {
        $this->newTarget = $target;
    }

    #[LiveAction]
    public function grant(CommandBus $commands): void
    {
        $this->error = null;
        [$kind, $id] = explode('-', $this->newTarget.'-', 3) + [1 => ''];
        $command = match ($kind) {
            'workspace' => new GrantTeamAccess((int) $this->team->getId(), (int) $id, null, $this->newRole),
            'project' => new GrantTeamAccess((int) $this->team->getId(), null, (int) $id, $this->newRole),
            default => null,
        };
        if (null === $command || '' === $this->newRole) {
            $this->error = $this->translator->trans('admin.team.access.incomplete');

            return;
        }
        if (!$this->tryCommand($commands, $command)) {
            return;
        }

        $this->newTarget = '';
        $this->newRole = '';
        $this->done('admin.access.granted');
    }

    #[LiveAction]
    public function changeRole(CommandBus $commands, #[LiveArg] int $access): void
    {
        $this->error = null;
        $current = $this->accesses->find($access);
        if (null === $current) {
            return;
        }
        $command = new GrantTeamAccess(
            (int) $current->getTeam()->getId(),
            $current->getWorkspace()?->getId(),
            $current->getProject()?->getId(),
            $this->roles[$access] ?? '',
        );
        if (!$this->tryCommand($commands, $command)) {
            $this->align();

            return;
        }

        $this->done('admin.access.changed');
    }

    #[LiveAction]
    public function revoke(CommandBus $commands): void
    {
        $this->error = null;
        if (null !== $this->revoking && $this->tryCommand($commands, new RevokeTeamAccess($this->revoking))) {
            $this->done('admin.access.revoked');
        }
        $this->revoking = null;
    }

    /**
     * Aligns the role of each row with the database, read again.
     */
    private function align(): void
    {
        $this->loadedAccesses = null;
        $this->roles = [];
        foreach ($this->getAccesses() as $access) {
            $this->roles[(int) $access->getId()] = $access->getRole();
        }
    }
}
