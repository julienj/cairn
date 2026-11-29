<?php

declare(strict_types=1);

namespace App\Twig\Components\Access;

use App\Config\ConfigRegistry;
use App\Entity\Project;
use App\Message\Command\Membership\GrantMembership;
use App\Message\Command\User\CreateUser;
use App\Message\Command\User\InviteUser;
use App\Message\CommandBus;
use App\Repository\UserRepository;
use App\Security\Permission;
use App\Security\Viewer;
use App\Twig\Components\DispatchesCommands;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * The dialog of the Access page of a project that invites whoever has no
 * account in Cairn yet: an external account, a role on the project and an
 * invitation, each its own command. The page opens it (`adding`, from
 * `?add=1` or its button); once done it tells the list beside it
 * (`access:changed`, Access:Project) and closes. Whoever has an account
 * is added from the field under the list, which a refusal here says.
 * The viewer acts, and the component is asked for by its own address, so
 * it checks who draws it each time (`guard()`).
 */
#[AsLiveComponent('Access:Invite')]
final class Invite
{
    use ComponentToolsTrait;
    use DefaultActionTrait;
    use DispatchesCommands;

    #[LiveProp]
    public Project $project;

    /** Whether the dialog inviting someone is open; the page opens it when its address says `?add=1`. */
    #[LiveProp(writable: true)]
    public bool $adding = false;

    /** The address of whoever is invited, and the account to create. */
    #[LiveProp(writable: true, onUpdated: 'onEmailChanged')]
    public string $email = '';

    #[LiveProp(writable: true)]
    public string $firstName = '';

    #[LiveProp(writable: true)]
    public string $lastName = '';

    #[LiveProp(writable: true)]
    public string $company = '';

    #[LiveProp(writable: true)]
    public string $newRole = '';

    public function __construct(
        private readonly UserRepository $users,
        private readonly ConfigRegistry $config,
        private readonly TranslatorInterface $translator,
        private readonly Viewer $viewer,
        private readonly ValidatorInterface $validator,
        private readonly Security $security,
    ) {
    }

    /**
     * Who draws the component, and calls its actions, each time: whoever
     * manages the members of the project.
     */
    #[PostMount]
    #[PostHydrate]
    public function guard(): void
    {
        if (!$this->security->isGranted(Permission::ProjectManageMembers->value, $this->project)) {
            throw new AccessDeniedException('Inviting someone needs project.manage_members on the project.');
        }
    }

    /**
     * The roles an invited account may get: it is external.
     *
     * @return array<string, string> role id => label
     */
    public function getRoles(): array
    {
        return $this->config->definition()->rolesFor(false);
    }

    /**
     * The companies already known, suggested when creating an account.
     *
     * @return list<string>
     */
    public function getCompanies(): array
    {
        return $this->users->findCompanies();
    }

    /**
     * An address of the shape `first.last@…` gives the name to check, as long as none was typed.
     */
    public function onEmailChanged(): void
    {
        $this->error = null;
        if ('' === $this->firstName && '' === $this->lastName) {
            [$this->firstName, $this->lastName] = self::guessName($this->email);
        }
    }

    /**
     * The first and last name an address of the shape `first.last@…` gives,
     * for an account to create: the person adding only checks them.
     *
     * @return array{string, string}
     */
    private static function guessName(string $email): array
    {
        $local = strstr(trim($email), '@', true);
        $parts = false === $local ? [] : explode('.', $local);
        if (2 !== \count($parts) || '' === $parts[0] || '' === $parts[1] || 1 === preg_match('/\d/', $local)) {
            return ['', ''];
        }
        $word = static fn (string $part): string => implode('-', array_map(static fn (string $piece): string => mb_convert_case($piece, \MB_CASE_TITLE), explode('-', $part)));

        return [$word($parts[0]), $word($parts[1])];
    }

    /**
     * Whether the address of the dialog may get an account,
     * one no account uses yet.
     */
    private function canInvite(): bool
    {
        $email = trim($this->email);

        // what `CreateUser` would refuse is not offered: one rule says what an address is
        return '' !== $email
            && 0 === \count($this->validator->validatePropertyValue(CreateUser::class, 'email', $email))
            && null === $this->users->loadUserByIdentifier($email);
    }

    /**
     * Opens the dialog inviting someone.
     */
    #[LiveAction]
    public function open(): void
    {
        $this->reset();
        $this->error = null;
        $this->adding = true;
    }

    /**
     * Closes the dialog inviting someone, forgetting what it held.
     */
    #[LiveAction]
    public function close(): void
    {
        $this->reset();
        $this->error = null;
        $this->adding = false;
    }

    /**
     * For an address no account uses: the external account, its
     * role, then its invitation, each its own command. A refusal stops
     * there and is shown; what went through stays.
     */
    #[LiveAction]
    public function invite(CommandBus $commands): void
    {
        $this->error = null;
        if (!$this->adding) {
            return;
        }
        $email = trim($this->email);
        if ('' !== $email && null !== $this->users->loadUserByIdentifier($email)) {
            $this->error = $this->translator->trans('project.access.known_account');

            return;
        }
        if (!$this->canInvite() || '' === $this->newRole) {
            $this->error = $this->translator->trans('project.access.invite_incomplete');

            return;
        }

        $create = new CreateUser($email, $this->firstName, $this->lastName, company: $this->company, actorId: (int) $this->viewer->get()->getId(), projectId: $this->project->getId());
        if (!$this->tryCommand($commands, $create, $this->translator->trans('project.access.invalid_account'))) {
            return;
        }
        // the account exists from here on: refused further, it is found under the list like any other
        $userId = (int) $this->users->loadUserByIdentifier($email)?->getId();

        if (!$this->tryCommand($commands, new GrantMembership($userId, null, $this->project->getId(), $this->newRole, (int) $this->viewer->get()->getId()))) {
            return;
        }
        if (!$this->tryCommand($commands, new InviteUser($userId, (int) $this->viewer->get()->getId(), $this->project->getId()))) {
            return;
        }

        $this->reset();
        $this->adding = false;
        // the list of the page is another component's to draw
        $this->emit('access:changed');
        $this->dispatchBrowserEvent('toast:show', ['message' => $this->translator->trans('project.access.invited')]);
    }

    private function reset(): void
    {
        $this->email = '';
        $this->firstName = '';
        $this->lastName = '';
        $this->company = '';
        $this->newRole = '';
    }
}
