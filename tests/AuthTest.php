<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Auth\Acl;
use Pdocu\Auth\GroupProvider;
use Pdocu\Auth\Role;
use Pdocu\Auth\RoleConfig;
use Pdocu\Auth\RoleResolver;
use Pdocu\Auth\User;
use Pdocu\Auth\UserResolver;
use Pdocu\Content\Descriptor;
use Pdocu\Content\FolderMeta;
use Pdocu\Content\Page;
use Pdocu\Content\PageRepository;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class AuthTest extends TestCase
{
    use TempDirTrait;

    public function testUsernameNormalization(): void
    {
        $r = new UserResolver(['strip_domain' => true]);
        self::assertSame('jdoe', $r->normalize('CORP\\JDoe', 'server')->name);
        self::assertSame('CORP', $r->normalize('CORP\\JDoe', 'server')->domain);
        self::assertSame('jdoe', $r->normalize('jdoe@CORP.EXAMPLE', 'server')->name);
        $keep = new UserResolver(['strip_domain' => false]);
        self::assertSame('corp\\jdoe', $keep->normalize('CORP\\JDoe', 'server')->name);
    }

    public function testDetectsIisAndProxyUsers(): void
    {
        $f = new ServerRequestFactory();
        $r = new UserResolver(['sources' => ['server', 'proxy'], 'proxy_header' => 'X-Remote-User', 'trusted_proxies' => ['10.0.0.1']]);

        $iis = $f->createServerRequest('GET', '/', ['AUTH_USER' => 'CORP\\jdoe']);
        self::assertSame('jdoe', $r->resolve($iis)->name);

        $proxied = $f->createServerRequest('GET', '/', ['REMOTE_ADDR' => '10.0.0.1'])->withHeader('X-Remote-User', 'alice');
        self::assertSame('alice', $r->resolve($proxied)->name);

        $spoofed = $f->createServerRequest('GET', '/', ['REMOTE_ADDR' => '6.6.6.6'])->withHeader('X-Remote-User', 'admin');
        self::assertFalse($r->resolve($spoofed)->isAuthenticated(), 'header ignored from untrusted address');
    }

    public function testRoleResolution(): void
    {
        $file = $this->makeTmp() . '/roles.xml';
        $rc = new RoleConfig();
        $rc->default = Role::READER;
        $rc->users = ['boss' => Role::ADMIN, 'intern' => Role::READER];
        $rc->groups = ['CN=Docs-Editors,OU=G,DC=corp' => Role::EDITOR, 'Docs-Admins' => Role::ADMIN];
        $rc->save($file);
        $rc = RoleConfig::load($file);

        $groups = new class implements GroupProvider {
            public function groupsFor(User $user): array
            {
                return match ($user->name) {
                    'ed' => ['CN=Docs-Editors,OU=G,DC=corp'],
                    'both' => ['cn=docs-editors,ou=g,dc=corp', 'CN=Docs-Admins,OU=Other,DC=corp'],
                    'intern' => ['CN=Docs-Admins,OU=Other,DC=corp'],
                    default => [],
                };
            }
        };
        $resolver = new RoleResolver($rc, $groups);
        $u = fn(string $n) => new User($n);
        self::assertSame(Role::PUBLIC, $resolver->roleFor(User::anonymous()));
        // "admin" in roles.xml (older files) = superadmin
        self::assertSame(Role::SUPERADMIN, $resolver->roleFor($u('boss')));
        self::assertSame(['boss'], $rc->superUsers);
        self::assertSame(Role::EDITOR, $resolver->roleFor($u('ed')));
        self::assertSame(Role::SUPERADMIN, $resolver->roleFor($u('both')), 'superadmin group, CN match');
        self::assertSame(Role::SUPERADMIN, $resolver->roleFor($u('intern')), 'a superadmin group wins over any mapping');
        self::assertSame(Role::READER, $resolver->roleFor($u('nobody')), 'default role');
    }

    public function testAclInheritance(): void
    {
        $repo = new PageRepository($this->makeTmp());
        $internal = new FolderMeta();
        $internal->aclRead = Role::READER;
        $repo->createFolder('internal', $internal);
        $repo->createFolder('internal/hr', new FolderMeta());
        $repo->save(new Page('internal/hr/policy', 'x', new Descriptor()));
        $draft = new Descriptor();
        $draft->status = 'draft';
        $repo->save(new Page('internal/hr/wip', 'x', $draft));

        $acl = new Acl($repo);
        $anon = User::anonymous();
        $reader = new User('r', role: Role::READER);
        $editor = new User('e', role: Role::EDITOR);

        self::assertTrue($acl->canReadFolder($anon, ''));
        self::assertFalse($acl->canRead($anon, 'internal/hr/policy'), 'inherited from parent folder');
        self::assertTrue($acl->canRead($reader, 'internal/hr/policy'));
        self::assertFalse($acl->canEdit($reader, 'internal/hr/policy'));
        self::assertTrue($acl->canEdit($editor, 'internal/hr/policy'));
        self::assertFalse($acl->canRead($reader, 'internal/hr/wip'), 'drafts need editor');
        self::assertTrue($acl->canRead($editor, 'internal/hr/wip'));
    }
}
