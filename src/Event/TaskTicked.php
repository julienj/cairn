<?php

declare(strict_types=1);

namespace App\Event;

/**
 * An item of the description was ticked, or its tick taken off. An event
 * of its own, and not an IssueUpdated, because it notifies nobody: a list
 * of ten items would be ten news.
 */
final readonly class TaskTicked extends IssueEvent
{
}
