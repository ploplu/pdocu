<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Auth\LocalUser;
use Pdocu\Auth\LocalUserStore;
use Pdocu\Auth\LoginThrottle;
use Pdocu\Auth\Role;
use Pdocu\Auth\RoleConfig;
use Pdocu\Auth\RoleResolver;
use Pdocu\Auth\User;
use Pdocu\Site\SiteRegistry;
use PHPUnit\Framework\TestCase;

final class LocalUsersTest extends TestCase
{
    use TempDirTrait;

    public function testStoreAndVerify(): void
    {
        $file = $this->makeTmp() . '/auth/users.json';
        $store = new LocalUserStore($file);
        $u = new LocalUser('alice');
        $u->role = Role::EDITOR;
        $store->setPassword($u, 'Correct-Horse-9');
        $store->save($u);

        $raw = (string)file_get_contents($file);
        self::assertStringNotContainsString('Correct-Horse-9', $raw, 'never stored in plain text');
        self::assertMatchesRegularExpression('/\$(argon2id|2y)\$/', $raw);

        $again = new LocalUserStore($file);
        self::assertNotNull($again->verify('alice', 'Correct-Horse-9'));
        self::assertNotNull($again->verify('ALICE', 'Correct-Horse-9'), 'user names are case-insensitive');
        self::assertNull($again->verify('alice', 'wrong'));
        self::assertNull($again->verify('nobody', 'Correct-Horse-9'));

        $alice = $again->get('alice');
        $before = $alice->sessionVersion();
        $alice->active = false;
        $again->save($alice);
        self::assertNull($again->verify('alice', 'Correct-Horse-9'), 'disabled accounts cannot sign in');
        self::assertNotSame($before, $alice->sessionVersion(), 'disabling invalidates sessions');

        $again->delete('alice');
        self::assertNull((new LocalUserStore($file))->get('alice'));
    }

    public function testNamesAndPolicy(): void
    {
        self::assertTrue(LocalUserStore::validName('j.doe-2'));
        self::assertFalse(LocalUserStore::validName('../x'));
        self::assertFalse(LocalUserStore::validName('a'));
        self::assertFalse(LocalUserStore::validName('Jdoe'));

        $store = new LocalUserStore($this->makeTmp() . '/u.json', ['min_password_length' => 10, 'min_char_classes' => 3]);
        self::assertSame([], $store->checkPolicy('Blue-Sky-42x', 'jdoe'));
        self::assertContains('pw_too_short', $store->checkPolicy('Ab1!', 'jdoe'));
        self::assertContains('pw_contains_name', $store->checkPolicy('Xjdoe-12345', 'jdoe'));
        self::assertContains('pw_too_simple', $store->checkPolicy('abcdefghijkl', 'jdoe'));
        for ($i = 0; $i < 20; $i++) {
            self::assertSame([], $store->checkPolicy(LocalUserStore::generatePassword(), 'jdoe'), 'generated passwords satisfy the policy');
        }
    }

    public function testThrottle(): void
    {
        $now = 10_000;
        $t = new LoginThrottle($this->makeTmp() . '/t.json', 3, 60, 100, function () use (&$now) { return $now; });
        self::assertSame(0, $t->blockedFor('bob', '1.2.3.4'));
        $t->failure('bob', '1.2.3.4');
        $t->failure('bob', '1.2.3.4');
        self::assertSame(0, $t->blockedFor('bob', '1.2.3.4'));
        $t->failure('bob', '1.2.3.4');
        self::assertSame(60, $t->blockedFor('bob', '1.2.3.4'), 'locked after 3 failures');
        self::assertSame(0, $t->blockedFor('bob', '5.6.7.8'), 'other IPs are not affected');
        $now += 61;
        self::assertSame(0, $t->blockedFor('bob', '1.2.3.4'));
        for ($i = 0; $i < 3; $i++) {
            $t->failure('bob', '1.2.3.4');
        }
        self::assertSame(120, $t->blockedFor('bob', '1.2.3.4'), 'repeated lockouts grow');
        $now += 121;
        $t->success('bob', '1.2.3.4');
        self::assertSame(0, $t->blockedFor('bob', '1.2.3.4'));
    }

    public function testLocalRoles(): void
    {
        $global = new RoleConfig();
        $global->users = ['carol' => Role::ADMIN];
        $global->groups = ['Everyone' => Role::EDITOR];
        $file = $this->makeTmp() . '/sites.xml';
        file_put_contents($file, '<sites><site id="erp"><roles><user name="carol" role="reader"/><user name="dan" role="editor"/></roles></site></sites>');
        $erp = (new SiteRegistry($file))->get('erp');
        $groups = new class implements \Pdocu\Auth\GroupProvider {
            public function groupsFor(User $user): array
            {
                return ['CN=Everyone,DC=x'];
            }
        };
        $r = new RoleResolver($global, $groups);

        $local = fn(string $name, string $role) => new User($name, '', $name, 'local', localRole: $role);
        self::assertSame(Role::READER, $r->roleFor($local('carol', Role::READER)),
            'roles.xml entries for a directory user of the same name do not apply to local accounts');
        self::assertSame(Role::READER, $r->roleFor($local('eve', Role::READER)), 'directory groups do not apply');
        self::assertSame(Role::EDITOR, $r->roleFor($local('dan', Role::READER), $erp), 'site user entry applies');
        self::assertSame(Role::ADMIN, $r->roleFor($local('root', Role::ADMIN), $erp), 'local admin is global admin');
    }
}
