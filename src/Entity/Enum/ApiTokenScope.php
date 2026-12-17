<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/**
 * What an API token lets its bearer do, within what its user may do:
 * reading only, or reading and writing.
 */
enum ApiTokenScope: string
{
    case Read = 'read';
    case Write = 'write';

    public function allows(self $scope): bool
    {
        return self::Write === $this || $scope === $this;
    }

    /**
     * The scopes of OAuth the case stands for, as a token response names them.
     */
    public function names(): string
    {
        return self::Write === $this ? 'read write' : 'read';
    }

    /**
     * The case a `scope` parameter of OAuth asks for, the broadest of
     * what it names; null when it names something else.
     */
    public static function ofNames(string $names): ?self
    {
        $asked = array_filter(explode(' ', $names), static fn (string $name): bool => '' !== $name);
        if ([] === $asked || [] !== array_diff($asked, array_column(self::cases(), 'value'))) {
            return null;
        }

        return \in_array(self::Write->value, $asked, true) ? self::Write : self::Read;
    }
}
