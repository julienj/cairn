<?php

declare(strict_types=1);

namespace App\Automation;

use App\Automation\Definition\Target;
use App\Config\ConfigRegistry;
use App\Entity\AutomationRule;
use App\Entity\Project;
use App\Security\Referents;
use App\Security\RoleReferent;

/**
 * The roles the active rules of a project aim at through their referent
 * while the project has none that answers: nobody is designated, or who
 * is has a deactivated account or another role since. What those rules
 * say they will do is skipped until then, which the page of the rules
 * says, with the reason, before an execution does.
 */
final class MissingReferents
{
    public function __construct(
        private readonly Referents $referents,
        private readonly ConfigRegistry $config,
    ) {
    }

    /**
     * @param list<AutomationRule>             $rules
     * @param array<string, RoleReferent>|null $referents who the project named, when the caller resolved them already
     *
     * @return array<string, array{label: string, reason: string, name: string}> role id => its label, why it has no referent (`none`: nobody is designated; `deactivated`: the account of who is; `other_role`: who is holds another role on the project now) and the name of who is designated, '' for nobody
     */
    public function of(Project $project, array $rules, ?array $referents = null): array
    {
        $referents ??= $this->referents->resolve($project);
        $definition = $this->config->definition();
        $missing = [];
        foreach ($rules as $rule) {
            if (!$rule->isActive()) {
                continue;
            }
            try {
                $actions = $rule->getDefinition()->actions;
            } catch (AutomationException) {
                continue;
            }
            foreach ($actions as $action) {
                $target = Target::parse($action->params['target'] ?? null);
                if (Target::REFERENT !== $target?->kind || null !== ($referents[$target->argument] ?? null)?->user()) {
                    continue;
                }
                $holder = ($referents[$target->argument] ?? null)?->named();
                $missing[$target->argument] = [
                    'label' => $definition->role($target->argument)->label,
                    'reason' => match (true) {
                        null === $holder => 'none',
                        !$holder->isActive() => 'deactivated',
                        default => 'other_role',
                    },
                    'name' => (string) $holder?->getFullName(),
                ];
            }
        }

        return $missing;
    }
}
