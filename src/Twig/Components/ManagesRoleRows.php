<?php

declare(strict_types=1);

namespace App\Twig\Components;

/**
 * For the live components that list accesses, one row each: a row is
 * taken back by a button that asks again (`Ui:Confirm`, its label and
 * its question from `components/_revoke.html.twig`), a role is named by its label,
 * and what was done is said in a toast once the rows are read again
 * (`align()`). The component says how an access is taken back. Needs
 * ComponentToolsTrait, a `config` and a `translator`.
 */
trait ManagesRoleRows
{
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
