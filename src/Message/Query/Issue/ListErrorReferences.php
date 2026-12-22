<?php

declare(strict_types=1);

namespace App\Message\Query\Issue;

use App\Entity\ErrorReference;
use App\Entity\Issue;
use App\Entity\User;
use App\Message\Query\Query;

/**
 * The errors of an error tracker attached to an issue, the latest first.
 * Internal users only: an external viewer gets nothing, whatever the
 * template does.
 *
 * @implements Query<list<ErrorReference>>
 */
final readonly class ListErrorReferences implements Query
{
    public function __construct(
        public User $viewer,
        public Issue $issue,
    ) {
    }
}
