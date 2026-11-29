<?php
declare(strict_types=1);

namespace Pdocu\Auth;

use Pdocu\Site\Site;

/**
 * Maps a user to a role (optionally within a site):
 *  0. global admins (roles.xml user entry "admin") are admin on every site
 *  1. explicit user entry of the site
 *  2. explicit user entry in roles.xml
 *  3. highest role of any matching directory group (site groups + global groups)
 *  4. the site default, else the global default for authenticated users
 * Anonymous visitors get the site's / global "anonymous" role (normally public).
 */
final class RoleResolver
{
    public function __construct(
        private readonly RoleConfig $config,
        private readonly ?GroupProvider $groups = null,
    ) {
    }

    public function roleFor(User $user, ?Site $site = null): string
    {
        $role = $this->baseRole($user, $site);
        // magic link (guest access) on this site: raises to reader, never higher; no effect without a site
        if ($site !== null && isset($user->grants[$site->id]) && Role::rank($role) < Role::rank(MagicLinkStore::ROLE)) {
            return MagicLinkStore::ROLE;
        }
        return $role;
    }

    private function baseRole(User $user, ?Site $site): string
    {
        $siteRoles = $site?->roles;
        if (!$user->isAuthenticated()) {
            return $siteRoles !== null && $siteRoles->anonymous !== '' ? $siteRoles->anonymous : $this->config->anonymous;
        }
        // Local accounts carry their own role; only a site user entry can change it
        // (directory groups and roles.xml entries do not apply to them).
        if ($user->localRole !== null) {
            if ($user->localRole === Role::ADMIN) {
                return Role::ADMIN;
            }
            return $siteRoles?->users[$user->name] ?? $user->localRole;
        }
        $global = $this->config->users[$user->name] ?? null;
        if ($global === Role::ADMIN) {
            return Role::ADMIN;
        }
        if ($siteRoles !== null && isset($siteRoles->users[$user->name])) {
            return $siteRoles->users[$user->name];
        }
        if ($global !== null) {
            return $global;
        }

        $patterns = $this->config->groups;
        foreach ($siteRoles?->groups ?? [] as $p => $r) {
            $patterns[$p] = isset($patterns[$p]) ? Role::max($patterns[$p], $r) : $r;
        }
        if ($this->groups !== null && $patterns !== []) {
            $matched = [];
            foreach ($this->groups->groupsFor($user) as $dn) {
                foreach ($patterns as $pattern => $role) {
                    if (self::groupMatches($dn, (string)$pattern)) {
                        $matched[] = $role;
                    }
                }
            }
            if ($matched !== []) {
                return Role::max(...$matched);
            }
        }
        return $siteRoles !== null && $siteRoles->default !== '' ? $siteRoles->default : $this->config->default;
    }

    /** Pattern may be a full DN or just the group CN ("Docs-Editors"). */
    public static function groupMatches(string $dn, string $pattern): bool
    {
        if (strcasecmp($dn, $pattern) === 0) {
            return true;
        }
        if (!str_contains($pattern, '=') && preg_match('/^CN=((?:\\\\,|[^,])+)/i', $dn, $m)) {
            return strcasecmp(str_replace('\\,', ',', $m[1]), $pattern) === 0;
        }
        return false;
    }
}
