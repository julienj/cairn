<?php

declare(strict_types=1);

namespace App\Automation\Definition;

/**
 * What starts a rule: something that happened to an issue (a domain
 * event, matched by RuleEngine inside the command's transaction), what a
 * forge reported about it, or nothing happening to it for a while
 * (TimeRuleRunner). A closed list:
 * a new case comes with its match in RuleEngine and its labels
 * (`automation.trigger.<value>`).
 */
enum TriggerType: string
{
    case IssueCreated = 'issue_created';
    /** A comment was written, alone or with an action. */
    case CommentAdded = 'comment_added';
    /** A given action of the workflow was applied. */
    case TransitionApplied = 'transition_applied';
    /** The issue took another place, by an action or not; a given one, or any. */
    case PlaceChanged = 'place_changed';
    case CriticalityChanged = 'criticality_changed';
    /** Nobody acted on the issue for a number of days. */
    case InactiveFor = 'inactive_for';
    /** A push carried commits mentioning the issue; on a given branch, or any. */
    case CommitsPushed = 'commits_pushed';
    /** A merge request mentioning the issue was opened, or opened again. */
    case MergeRequestOpened = 'merge_request_opened';
    case MergeRequestMerged = 'merge_request_merged';
    /** A merge request mentioning the issue was closed without being merged. */
    case MergeRequestClosed = 'merge_request_closed';
    /** A deployment shipped commits mentioning the issue; to a given environment, or any. */
    case Deployed = 'deployed';

    /**
     * @return list<Parameter>
     */
    public function parameters(): array
    {
        return match ($this) {
            self::TransitionApplied => [new Parameter('transition', ParameterKind::Transition)],
            self::PlaceChanged => [new Parameter('place', ParameterKind::Place, required: false)],
            self::InactiveFor => [new Parameter('days', ParameterKind::Days)],
            self::CommitsPushed => [new Parameter('branch', ParameterKind::Text, required: false)],
            self::Deployed => [new Parameter('environment', ParameterKind::Environment, required: false)],
            default => [],
        };
    }

    /**
     * Whether the rule waits for time to pass instead of an event.
     */
    public function isTimed(): bool
    {
        return self::InactiveFor === $this;
    }

    /** Whether a forge reported it, through CodeReferenced. */
    public function isCode(): bool
    {
        return match ($this) {
            self::CommitsPushed, self::MergeRequestOpened, self::MergeRequestMerged, self::MergeRequestClosed, self::Deployed => true,
            default => false,
        };
    }

    /**
     * Whether a person did what started the rule: when nobody did (time
     * passed, a forge reported), nothing can be asked about one.
     */
    public function hasActor(): bool
    {
        return !$this->isTimed() && !$this->isCode();
    }
}
