<?php

declare(strict_types=1);

namespace App\Twig\Components\Issue;

use App\Entity\ErrorReference;
use App\Entity\Issue;
use App\Message\Command\Issue\AddErrorReference;
use App\Message\Command\Issue\RefreshErrorReference;
use App\Message\Command\Issue\RemoveErrorReference;
use App\Message\CommandBus;
use App\Message\Query\Issue\ListErrorReferences;
use App\Message\QueryBus;
use App\Security\AccessControl;
use App\Security\Permission;
use App\Security\Viewer;
use App\Twig\Components\DispatchesCommands;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * The errors of an error tracker attached to an issue, a card of its side
 * panel, for internal users. Whoever holds `issue.link_errors` sees it even
 * empty, to attach the first one by its address; everyone else sees it
 * only when it holds something, and external users never.
 */
#[AsLiveComponent('Issue:ErrorReferences')]
final class ErrorReferences
{
    use ComponentToolsTrait;
    use DefaultActionTrait;
    use DispatchesCommands;
    use GuardsIssue;

    #[LiveProp]
    public Issue $issue;

    #[LiveProp(writable: true)]
    public bool $adding = false;

    #[LiveProp(writable: true)]
    public string $url = '';

    #[LiveProp(writable: true)]
    public string $title = '';

    /** The error whose removal waits for a confirmation. */
    #[LiveProp(writable: true)]
    public ?int $removingId = null;

    /** @var list<ErrorReference>|null read once per render */
    private ?array $errors = null;

    public function __construct(
        private readonly QueryBus $queries,
        private readonly AccessControl $access,
        private readonly Viewer $viewer,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function canLink(): bool
    {
        $viewer = $this->viewer->get();

        return $viewer->isInternal() && $this->access->isGranted($viewer, Permission::IssueLinkErrors, $this->issue->getProject());
    }

    /**
     * @return list<ErrorReference>
     */
    public function getErrors(): array
    {
        return $this->errors ??= $this->queries->ask(new ListErrorReferences($this->viewer->get(), $this->issue));
    }

    #[LiveAction]
    public function open(): void
    {
        $this->adding = true;
        $this->url = '';
        $this->title = '';
        $this->error = null;
    }

    #[LiveAction]
    public function close(): void
    {
        $this->adding = false;
        $this->error = null;
    }

    #[LiveAction]
    public function add(CommandBus $commands): void
    {
        $command = new AddErrorReference((int) $this->viewer->get()->getId(), $this->issue->getKey(), $this->url, $this->title);
        if ($this->tryCommand($commands, $command, $this->translator->trans('issue.errors.invalid'))) {
            $this->adding = false;
            $this->errors = null;
            $this->announce($this->translator->trans('issue.errors.added'));
        }
    }

    /**
     * Reads the error again from its tracker.
     */
    #[LiveAction]
    public function refreshError(CommandBus $commands, #[LiveArg] int $id): void
    {
        if ($this->tryCommand($commands, new RefreshErrorReference((int) $this->viewer->get()->getId(), $id))) {
            $this->errors = null;
            $this->announce($this->translator->trans('issue.errors.refreshed'));
        }
    }

    #[LiveAction]
    public function confirmRemove(#[LiveArg] int $id): void
    {
        $this->removingId = $id;
    }

    #[LiveAction]
    public function cancelRemove(): void
    {
        $this->removingId = null;
    }

    #[LiveAction]
    public function remove(CommandBus $commands): void
    {
        if (null === $this->removingId) {
            return;
        }
        $removed = $this->tryCommand($commands, new RemoveErrorReference((int) $this->viewer->get()->getId(), $this->removingId));
        $this->removingId = null;
        if ($removed) {
            $this->errors = null;
            $this->announce($this->translator->trans('issue.errors.removed'));
        }
    }

    #[LiveListener('issue:changed')]
    public function refresh(): void
    {
        $this->errors = null;
    }
}
