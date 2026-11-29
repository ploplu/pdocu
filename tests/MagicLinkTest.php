<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Auth\MagicLinkStore;
use Pdocu\Auth\Role;
use Pdocu\Auth\RoleConfig;
use Pdocu\Auth\RoleResolver;
use Pdocu\Auth\User;
use Pdocu\Site\Site;
use PHPUnit\Framework\TestCase;

final class MagicLinkTest extends TestCase
{
    use TempDirTrait;

    private function store(): MagicLinkStore
    {
        return new MagicLinkStore($this->makeTmp() . '/auth/magic-links.json');
    }

    public function testCreateFindRevoke(): void
    {
        $s = $this->store();
        $l = $s->create('docs', 'Helpdesk', '', 'guides/vpn', 'jdoe');
        self::assertTrue(MagicLinkStore::validToken($l['token']));
        self::assertSame($l['id'], $s->findByToken($l['token'])['id']);
        self::assertNull($s->findByToken(str_repeat('a', 32)));
        self::assertNull($s->findByToken('../../etc'));
        self::assertTrue(MagicLinkStore::isActive($l));

        $other = $s->create('erp', 'ERP', '', '', 'jdoe');
        self::assertSame([$l['id']], array_keys($s->all('docs')));
        self::assertCount(2, $s->all());

        $s->recordUse($l['id']);
        $s->recordUse($l['id']);
        $fresh = new MagicLinkStore($this->tmp . '/auth/magic-links.json');
        self::assertSame(2, $fresh->get($l['id'])['uses']);

        $fresh->revoke($l['id']);
        self::assertSame('revoked', MagicLinkStore::status($fresh->get($l['id'])));
        $fresh->delete($other['id']);
        self::assertNull($fresh->get($other['id']));
    }

    public function testExpiry(): void
    {
        $s = $this->store();
        $l = $s->create('docs', 'Until today', gmdate('Y-m-d'), '', 'jdoe');
        self::assertTrue(MagicLinkStore::isActive($l), 'valid through the whole day');
        self::assertFalse(MagicLinkStore::isActive($l, strtotime('+1 day 1 hour')));
        self::assertSame('expired', MagicLinkStore::status(['expires' => '2020-01-01T23:59:59Z', 'revoked_at' => '']));
    }

    public function testGrantGivesReaderOnItsSiteOnly(): void
    {
        $roles = new RoleConfig();
        $roles->default = Role::READER;
        $roles->anonymous = Role::PUBLIC;
        $roles->users = ['boss' => Role::ADMIN, 'ed' => Role::EDITOR];
        $r = new RoleResolver($roles);
        $docs = new Site('docs');
        $erp = new Site('erp');

        $guest = User::anonymous();
        $guest->grants = ['docs' => 'Helpdesk'];
        self::assertSame(Role::READER, $r->roleFor($guest, $docs));
        self::assertSame(Role::PUBLIC, $r->roleFor($guest, $erp), 'other site: no access');
        self::assertSame(Role::PUBLIC, $r->roleFor($guest), 'never a global role');
        self::assertFalse($guest->isGlobalAdmin());

        // signed-in users keep their own (higher) role; the link never lowers or raises it beyond reader
        $ed = new User('ed', source: 'server');
        $ed->grants = ['docs' => 'Helpdesk'];
        self::assertSame(Role::EDITOR, $r->roleFor($ed, $docs));
        $boss = new User('boss', source: 'server');
        $boss->grants = ['docs' => 'Helpdesk'];
        self::assertSame(Role::ADMIN, $r->roleFor($boss, $docs));
    }
}
