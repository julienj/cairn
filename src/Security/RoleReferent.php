<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Membership;
use App\Entity\User;

/**
 * Who a project named for one role, and whether that still holds: an
 * active account, and the same role on the project. A name that no longer
 * holds counts as none, so the role answers through nobody until someone
 * else is named; it is kept to say why.
 */
final readonly class RoleReferent
{
    public function __construct(
        public Membership $membership,
        public bool $holds,
    ) {
    }

    /**
     * Who the role answers through, null for nobody.
     */
    public function user(): ?User
    {
        return $this->holds ? $this->membership->getUser() : null;
    }

    /**
     * Who was named, whether it holds or not.
     */
    public function named(): User
    {
        return $this->membership->getUser();
    }
}
