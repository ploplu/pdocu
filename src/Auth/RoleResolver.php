<?php
declare(strict_types=1);

namespace Pdocu\Auth;

use Pdocu\Site\Site;

/**
 * Maps a user to a role (optionally within a site):
 *  0. superadmins (roles.xml, or a local account with role superadmin) are admin on every site
 *     and "superadmin" outside of sites
 *  1. the site's user entry
 *  2. legacy: a reader / editor entry in roles.xml, or the old role of a local account
 *  3. highest role of any matching directory group (the site's groups + legacy groups of roles.xml)
 *  4. the site default, else the global default for authenticated users
 * Anonymous visitors get the site's / global "anonymous" role (normally public).
 */
final class RoleResolver
{
    /** @var array<string,bool> */
    private array $superCache = [];

    public function __construct(
        private readonly RoleConfig $config,
        private readonly ?GroupProvider $groups = null,
    ) {
    }

    public function config(): RoleConfig
    {
        return $this->config;
    }

    /** Same directory lookups with another roles.xml (to check a change before saving it). */
    public function withConfig(RoleConfig $config): self
    {
        return new self($config, $this->groups);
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

    public function isSuperadmin(User $user): bool
    {
        if (!$user->isAuthenticated()) {
            return false;
        }
        $key = ($user->localRole !== null ? 'l:' . $user->localRole . ':' : 'd:') . $user->name;
        return $this->superCache[$key] ??= $this->checkSuperadmin($user);
    }

    private function checkSuperadmin(User $user): bool
    {
        // local accounts: only their own setting (roles.xml names belong to directory users)
        if ($user->localRole !== null) {
            return $user->localRole === Role::SUPERADMIN || $user->localRole === Role::ADMIN;
        }
        if (in_array($user->name, $this->config->superUsers, true) || ($this->config->users[$user->name] ?? null) === Role::ADMIN) {
            return true;
        }
        $patterns = $this->config->superGroups;
        foreach ($this->config->groups as $p => $r) {
            if ($r === Role::ADMIN) {
                $patterns[] = (string)$p;
            }
        }
        if ($patterns !== [] && $this->groups !== null) {
            foreach ($this->groups->groupsFor($user) as $dn) {
                foreach ($patterns as $p) {
                    if (self::groupMatches($dn, $p)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    private function baseRole(User $user, ?Site $site): string
    {
        $siteRoles = $site?->roles;
        if (!$user->isAuthenticated()) {
            return $siteRoles !== null && $siteRoles->anonymous !== '' ? $siteRoles->anonymous : $this->config->anonymous;
        }
        if ($this->isSuperadmin($user)) {
            return $site === null ? Role::SUPERADMIN : Role::ADMIN;
        }
        $default = $siteRoles !== null && $siteRoles->default !== '' ? $siteRoles->default : $this->config->default;
        if ($siteRoles !== null && isset($siteRoles->users[$user->name])) {
            return $siteRoles->users[$user->name];
        }
        // Local accounts: no roles.xml entries or directory groups (those belong to directory users).
        if ($user->localRole !== null) {
            return Role::isValid($user->localRole) ? $user->localRole : $default;
        }
        $legacy = $this->config->users[$user->name] ?? null;
        if ($legacy !== null) {
            return $legacy;
        }

        $patterns = [];
        foreach ($this->config->groups as $p => $r) {
            if ($r !== Role::ADMIN) {
                $patterns[$p] = $r;
            }
        }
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
        return $default;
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
