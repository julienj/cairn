<?php

declare(strict_types=1);

namespace App\Twig\Components\Membership;

use App\Config\ConfigRegistry;
use App\Entity\Membership;
use App\Entity\Project;
use App\Entity\User;
use App\Entity\Workspace;
use App\Message\Command\Membership\GrantMembership;
use App\Message\Command\Membership\RevokeMembership;
use App\Message\CommandBus;
use App\Message\Query\Project\ListProjects;
use App\Message\Query\Workspace\ListWorkspaces;
use App\Message\QueryBus;
use App\Repository\MembershipRepository;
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
 * The accesses of a user, on their page of the administration: where
 * they hold a role, one row per workspace or project. A role is granted
 * on a workspace or a project picked in a searchable list, changed, and
 * taken back after a confirmation. The rules are GrantMembership's; a
 * refusal is shown in place. The administration acts, without an actor.
 * Who holds a role on a workspace or on a project is on the Access page
 * of each (Access:Workspace, Access:Project).
 */
#[AsLiveComponent('Membership:Grants')]
final class Grants
{
    use ComponentToolsTrait;
    use DefaultActionTrait;
    use DispatchesCommands;
    use ManagesRoleRows;

    /** @var array<int, string> membership id => role, bound to the select of each row */
    #[LiveProp(writable: true)]
    public array $roles = [];

    #[LiveProp]
    public User $user;

    /** Where the new role applies, `workspace-3` or `project-5`. */
    #[LiveProp(writable: true)]
    public string $newTarget = '';

    #[LiveProp(writable: true)]
    public string $newRole = '';

    /** @var list<Membership>|null read once per render, `align()` forgets it */
    private ?array $loadedMemberships = null;

    /** @var list<array{workspace: Workspace, projects: list<Project>}>|null read once per render */
    private ?array $loadedTargets = null;

    public function __construct(
        private readonly MembershipRepository $memberships,
        private readonly QueryBus $queries,
        private readonly ConfigRegistry $config,
        private readonly TranslatorInterface $translator,
        private readonly Security $security,
    ) {
    }

    public function mount(User $user): void
    {
        $this->user = $user;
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
            throw new AccessDeniedException('The accesses of a user are the administration\'s.');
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
     * The roles that may go to the user: an external one gets no
     * internal-only role.
     *
     * @return array<string, string> role id => label
     */
    public function rolesFor(): array
    {
        return $this->config->definition()->rolesFor($this->user->isInternal());
    }

    /**
     * The workspaces, each with its projects.
     *
     * @return list<array{workspace: Workspace, projects: list<Project>}>
     */
    public function getTargets(): array
    {
        return $this->loadedTargets ??= $this->loadTargets();
    }

    /**
     * @return list<array{workspace: Workspace, projects: list<Project>}>
     */
    private function loadTargets(): array
    {
        $projects = [];
        foreach ($this->queries->ask(new ListProjects()) as $project) {
            $projects[(int) $project->getWorkspace()->getId()][] = $project;
        }
        $targets = [];
        foreach ($this->queries->ask(new ListWorkspaces()) as $workspace) {
            $targets[] = ['workspace' => $workspace, 'projects' => $projects[(int) $workspace->getId()] ?? []];
        }

        return $targets;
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
            'workspace' => new GrantMembership((int) $this->user->getId(), (int) $id, null, $this->newRole),
            'project' => new GrantMembership((int) $this->user->getId(), null, (int) $id, $this->newRole),
            default => null,
        };
        if (null === $command || '' === $this->newRole) {
            $this->error = $this->translator->trans('admin.access.incomplete');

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
    public function changeRole(CommandBus $commands, #[LiveArg] int $membership): void
    {
        $this->error = null;
        $current = $this->memberships->find($membership);
        if (null === $current) {
            return;
        }
        $command = new GrantMembership(
            (int) $current->getUser()->getId(),
            $current->getWorkspace()?->getId(),
            $current->getProject()?->getId(),
            $this->roles[$membership] ?? '',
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
        if (null !== $this->revoking && $this->tryCommand($commands, new RevokeMembership($this->revoking))) {
            $this->done('admin.access.revoked');
        }
        $this->revoking = null;
    }

    /**
     * Aligns the role of each row with the database, read again.
     */
    private function align(): void
    {
        $this->loadedMemberships = null;
        $this->roles = [];
        foreach ($this->getMemberships() as $membership) {
            $this->roles[(int) $membership->getId()] = $membership->getRole();
        }
    }

    /**
     * @return list<Membership>
     */
    private function loadMemberships(): array
    {
        return $this->memberships->findOfUser($this->user);
    }
}
