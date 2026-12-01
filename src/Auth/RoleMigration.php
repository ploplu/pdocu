<?php
declare(strict_types=1);

namespace Pdocu\Auth;

use Pdocu\Site\SiteRegistry;

/**
 * Older installations mapped users and groups to reader / editor in roles.xml (for every site)
 * and gave local accounts a reader / editor role of their own. Roles are now set per site:
 * this copies those mappings into every site's role mapping, so access stays the same, and
 * removes them from roles.xml and the accounts. Superadmins are not touched.
 */
final class RoleMigration
{
    /** @return array{users:int,groups:int,local:int} what was still applying to every site */
    public static function pending(RoleConfig $global, LocalUserStore $local): array
    {
        $n = 0;
        foreach ($local->all() as $a) {
            if (Role::isValid($a->role)) {
                $n++;
            }
        }
        return ['users' => count($global->users), 'groups' => count($global->groups), 'local' => $n];
    }

    /**
     * @return array{users:int,groups:int,local:int,sites:int}
     */
    public static function moveToSites(string $rolesFile, SiteRegistry $registry, LocalUserStore $local): array
    {
        $global = RoleConfig::load($rolesFile);
        $accounts = [];
        foreach ($local->all() as $a) {
            if (Role::isValid($a->role)) {
                $accounts[$a->username] = $a;
            }
        }
        $sites = $registry->all();
        foreach ($sites as $site) {
            // same precedence as before: a site's own user entry won over the global one
            foreach ($global->users as $name => $role) {
                $site->roles->users[$name] ??= $role;
            }
            foreach ($accounts as $name => $a) {
                $site->roles->users[$name] ??= $a->role;
            }
            // site and global groups were combined; the higher role applied
            foreach ($global->groups as $pattern => $role) {
                $site->roles->groups[$pattern] = isset($site->roles->groups[$pattern])
                    ? Role::max($site->roles->groups[$pattern], $role) : $role;
            }
            $registry->put($site);
        }
        $result = ['users' => count($global->users), 'groups' => count($global->groups), 'local' => count($accounts), 'sites' => count($sites)];
        if ($result['users'] + $result['groups'] + $result['local'] === 0) {
            return $result;
        }
        $registry->save();
        $global->users = [];
        $global->groups = [];
        $global->save($rolesFile);
        foreach ($accounts as $a) {
            $a->role = '';
            $local->save($a);
        }
        return $result;
    }
}
