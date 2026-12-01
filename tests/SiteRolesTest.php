<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Auth\GroupProvider;
use Pdocu\Auth\LocalUser;
use Pdocu\Auth\LocalUserStore;
use Pdocu\Auth\Role;
use Pdocu\Auth\RoleConfig;
use Pdocu\Auth\RoleMigration;
use Pdocu\Auth\RoleResolver;
use Pdocu\Auth\User;
use Pdocu\Site\SiteRegistry;
use PHPUnit\Framework\TestCase;

/** Superadmins in roles.xml, everything else mapped per site. */
final class SiteRolesTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/pdocu-siteroles-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/auth', 0777, true);
    }

    protected function tearDown(): void
    {
        \Pdocu\Util\AtomicFile::removeTree($this->tmp);
    }

    private function directory(): GroupProvider
    {
        return new class implements GroupProvider {
            public function groupsFor(User $user): array
            {
                return match ($user->name) {
                    'gina' => ['CN=Docs-Admins,OU=G,DC=corp'],
                    'carl' => ['CN=ERP-Team,OU=G,DC=corp'],
                    default => [],
                };
            }
        };
    }

    public function testRolesXmlHoldsSuperadmins(): void
    {
        $file = $this->tmp . '/roles.xml';
        file_put_contents($file, '<roles default="reader" anonymous="public"><user name="Root" role="superadmin"/>'
            . '<user name="old" role="admin"/><group name="Docs-Admins" role="superadmin"/></roles>');
        $rc = RoleConfig::load($file);
        self::assertSame(['root', 'old'], $rc->superUsers);
        self::assertSame(['Docs-Admins'], $rc->superGroups);
        self::assertFalse($rc->hasLegacyMappings());
        $rc->save($file);
        self::assertStringContainsString('<user name="old" role="superadmin"/>', (string)file_get_contents($file), 'admin is written back as superadmin');

        $sites = $this->tmp . '/sites.xml';
        file_put_contents($sites, '<sites><site id="erp"><roles><user name="root" role="reader"/></roles></site></sites>');
        $erp = (new SiteRegistry($sites))->get('erp');
        $r = new RoleResolver(RoleConfig::load($file), $this->directory());
        self::assertSame(Role::SUPERADMIN, $r->roleFor(new User('root')));
        self::assertSame(Role::ADMIN, $r->roleFor(new User('root'), $erp), 'a site mapping cannot demote a superadmin');
        self::assertSame(Role::ADMIN, $r->roleFor(new User('gina'), $erp), 'superadmin through a group');
        self::assertTrue($r->isSuperadmin(new User('gina')));
        self::assertFalse($r->isSuperadmin(new User('carl')));
        self::assertTrue(Role::atLeast(Role::SUPERADMIN, Role::ADMIN));
        self::assertFalse(Role::isValid(Role::SUPERADMIN), 'not a site role');
    }

    public function testRolesPerSite(): void
    {
        $sites = $this->tmp . '/sites.xml';
        file_put_contents($sites, '<sites>'
            . '<site id="erp"><roles default="public"><user name="ann" role="admin"/><group name="ERP-Team" role="editor"/><user name="lou" role="editor"/></roles></site>'
            . '<site id="hr"><roles><user name="ann" role="reader"/></roles></site></sites>');
        $reg = new SiteRegistry($sites);
        $erp = $reg->get('erp');
        $hr = $reg->get('hr');
        $r = new RoleResolver(new RoleConfig(), $this->directory());

        self::assertSame(Role::ADMIN, $r->roleFor(new User('ann'), $erp), 'site admin');
        self::assertSame(Role::READER, $r->roleFor(new User('ann'), $hr), '… only there');
        self::assertSame(Role::READER, $r->roleFor(new User('ann')), 'no installation-wide role');
        self::assertSame(Role::EDITOR, $r->roleFor(new User('carl'), $erp), 'site group');
        self::assertSame(Role::READER, $r->roleFor(new User('carl'), $hr));
        self::assertSame(Role::PUBLIC, $r->roleFor(new User('zoe'), $erp), 'site default');

        $local = fn(string $n, string $role) => new User($n, '', $n, 'local', localRole: $role);
        self::assertSame(Role::EDITOR, $r->roleFor($local('lou', ''), $erp), 'local account: site user entry');
        self::assertSame(Role::READER, $r->roleFor($local('lou', ''), $hr), 'local account: global default');
        self::assertSame(Role::PUBLIC, $r->roleFor($local('max', ''), $erp), 'local account: site default');
        self::assertSame(Role::ADMIN, $r->roleFor($local('sue', Role::SUPERADMIN), $hr), 'local superadmin');
        self::assertSame(Role::SUPERADMIN, $r->roleFor($local('sue', Role::SUPERADMIN)));
        self::assertSame(Role::PUBLIC, $r->roleFor($local('carl', ''), $erp), 'groups never apply to local accounts (site default)');
    }

    public function testLocalAccountRoles(): void
    {
        self::assertSame(Role::SUPERADMIN, LocalUser::normalizeRole('admin'), 'older local admins manage everything');
        self::assertSame(Role::SUPERADMIN, LocalUser::normalizeRole('superadmin'));
        self::assertSame(Role::EDITOR, LocalUser::normalizeRole('editor'), 'kept until moved into the sites');
        self::assertSame('', LocalUser::normalizeRole('public'));
        self::assertSame('', LocalUser::normalizeRole(null));
    }

    public function testMoveOlderMappingsIntoSites(): void
    {
        $rolesFile = $this->tmp . '/roles.xml';
        file_put_contents($rolesFile, '<roles default="reader" anonymous="public"><user name="boss" role="admin"/>'
            . '<user name="ed" role="editor"/><user name="ann" role="reader"/><group name="ERP-Team" role="editor"/><group name="Staff" role="reader"/></roles>');
        $sitesFile = $this->tmp . '/sites.xml';
        file_put_contents($sitesFile, '<sites>'
            . '<site id="erp"><roles><user name="ann" role="admin"/><group name="Staff" role="editor"/></roles></site>'
            . '<site id="hr"/></sites>');
        $store = new LocalUserStore($this->tmp . '/auth/users.json');
        $lisa = new LocalUser('lisa');
        $lisa->role = Role::EDITOR;
        $store->setPassword($lisa, 'Some-Password-1');
        $store->save($lisa);
        $sam = new LocalUser('sam');
        $sam->role = Role::SUPERADMIN;
        $store->setPassword($sam, 'Some-Password-1');
        $store->save($sam);

        // before: effective roles
        $before = function (string $site) use ($rolesFile, $sitesFile, $store): array {
            $r = new RoleResolver(RoleConfig::load($rolesFile), $this->directory());
            $s = (new SiteRegistry($sitesFile))->get($site);
            $out = [];
            foreach (['boss', 'ed', 'ann', 'carl', 'zoe'] as $n) {
                $out[$n] = $r->roleFor(new User($n), $s);
            }
            foreach (['lisa', 'sam'] as $n) {
                $out[$n] = $r->roleFor(new User($n, '', $n, 'local', localRole: $store->get($n)->role), $s);
            }
            return $out;
        };
        $erp = $before('erp');
        $hr = $before('hr');
        self::assertSame(['users' => 2, 'groups' => 2, 'local' => 1], RoleMigration::pending(RoleConfig::load($rolesFile), $store));

        $res = RoleMigration::moveToSites($rolesFile, new SiteRegistry($sitesFile), $store);
        self::assertSame(['users' => 2, 'groups' => 2, 'local' => 1, 'sites' => 2], $res);

        self::assertSame($erp, $before('erp'), 'access on erp unchanged');
        self::assertSame($hr, $before('hr'), 'access on hr unchanged');
        $rc = RoleConfig::load($rolesFile);
        self::assertFalse($rc->hasLegacyMappings());
        self::assertSame(['boss'], $rc->superUsers);
        self::assertSame('', $store->get('lisa')->role);
        self::assertSame(Role::SUPERADMIN, $store->get('sam')->role);
        $site = (new SiteRegistry($sitesFile))->get('erp');
        self::assertSame(Role::ADMIN, $site->roles->users['ann'], 'the site entry stays');
        self::assertSame(Role::EDITOR, $site->roles->groups['Staff'], 'higher group role kept');
        self::assertSame(['users' => 0, 'groups' => 0, 'local' => 0], RoleMigration::pending($rc, $store));
    }
}
