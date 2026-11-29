<?php

declare(strict_types=1);

namespace App\Twig\Components;

use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

/**
 * For the live components that list accesses, one row each: a row is
 * taken back after a confirmation in place (`revoking`, drawn by
 * `components/_revoke_confirm.html.twig`), a role is named by its label,
 * and what was done is said in a toast once the rows are read again
 * (`align()`). The component says how an access is taken back. Needs
 * ComponentToolsTrait, a `config` and a `translator`.
 */
trait ManagesRoleRows
{
    /** The access whose removal waits for a confirmation. */
    #[LiveProp(writable: true)]
    public ?int $revoking = null;

    #[LiveAction]
    public function confirmRevoke(#[LiveArg] int $access): void
    {
        $this->revoking = $access;
    }

    #[LiveAction]
    public function cancelRevoke(): void
    {
        $this->revoking = null;
    }

    /**
     * The label of a role, or its id when the configuration dropped it.
     */
    public function roleLabel(string $role): string
    {
        $definition = $this->config->definition();

        return $definition->hasRole($role) ? $definition->role($role)->label : $role;
    }

    /**
     * Reads the rows again after a command.
     */
    abstract private function align(): void;

    private function done(string $message): void
    {
        $this->align();
        $this->dispatchBrowserEvent('toast:show', ['message' => $this->translator->trans($message)]);
    }
}
