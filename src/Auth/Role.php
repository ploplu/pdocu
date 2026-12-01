<?php
declare(strict_types=1);

namespace Pdocu\Auth;

/**
 * Ordered roles: public < reader < editor < admin (per site), and superadmin above all.
 *
 * Site roles (ALL) are what site role mappings, ACLs and local accounts per site use.
 * SUPERADMIN is never mapped per site: it is granted in roles.xml (or on a local account)
 * and makes someone admin on every site and the manager of the whole installation.
 */
final class Role
{
    public const PUBLIC = 'public';
    public const READER = 'reader';
    public const EDITOR = 'editor';
    public const ADMIN = 'admin';
    public const SUPERADMIN = 'superadmin';

    public const ALL = [self::PUBLIC, self::READER, self::EDITOR, self::ADMIN];

    public static function rank(?string $role): int
    {
        if ($role === self::SUPERADMIN) {
            return count(self::ALL);
        }
        $i = array_search($role, self::ALL, true);
        return $i === false ? 0 : $i;
    }

    public static function isValid(?string $role): bool
    {
        return in_array($role, self::ALL, true);
    }

    public static function atLeast(string $role, string $required): bool
    {
        return self::rank($role) >= self::rank($required);
    }

    public static function max(string ...$roles): string
    {
        $best = self::PUBLIC;
        foreach ($roles as $r) {
            if (self::isValid($r) && self::rank($r) > self::rank($best)) {
                $best = $r;
            }
        }
        return $best;
    }
}
