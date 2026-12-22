<?php

declare(strict_types=1);

namespace App\Message\Query\Issue;

use App\Entity\Issue;
use App\Entity\User;
use App\Message\Query\Query;

/**
 * The people an issue may be given to, the closest to it first: its
 * author, whoever commented or acted on it, whoever follows it, then the
 * other members of its project, each by name. The issue itself is the
 * caller's to check.
 *
 * @implements Query<list<User>>
 */
final readonly class ListAssignees implements Query
{
    public function __construct(
        public User $viewer,
        public Issue $issue,
    ) {
    }
}
