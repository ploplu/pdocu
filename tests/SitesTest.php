<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Auth\Role;
use Pdocu\Auth\RoleConfig;
use Pdocu\Auth\RoleResolver;
use Pdocu\Auth\User;
use Pdocu\Site\SiteContext;
use Pdocu\Site\SiteMiddleware;
use Pdocu\Site\SiteRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class SitesTest extends TestCase
{
    use TempDirTrait;

    private const XML = <<<XML
<?xml version="1.0"?>
<sites default="docs">
  <host-pattern>{site}.docs.example.com</host-pattern>
  <site id="docs" title="Docs" order="1"><host>docs.example.com</host></site>
  <site id="erp" title="ERP" lang="de" read="reader" order="2">
    <host>erp.example.com</host>
    <host>erp.*</host>
    <roles default="editor"><user name="bob" role="admin"/><group name="ERP-Team" role="editor"/></roles>
  </site>
  <site id="crm" title="CRM" order="3"/>
  <site id="../evil" title="x"/>
</sites>
XML;

    private function registry(?string $xml = self::XML): SiteRegistry
    {
        $file = $this->makeTmp() . '/sites.xml';
        if ($xml !== null) {
            file_put_contents($file, $xml);
        }
        return new SiteRegistry($file);
    }

    public function testParsingAndHostMatching(): void
    {
        $r = $this->registry();
        self::assertSame(['docs', 'erp', 'crm'], array_keys($r->all()), 'invalid ids are skipped');
        self::assertSame('docs', $r->default()->id);
        self::assertSame('erp', $r->byHost('erp.example.com')->id);
        self::assertSame('erp', $r->byHost('ERP.intranet:8080')->id, 'wildcard, case and port');
        self::assertSame('crm', $r->byHost('crm.docs.example.com')->id, 'host pattern');
        self::assertNull($r->byHost('unknown.docs.example.com'));
        self::assertNull($r->byHost('example.org'));
        self::assertSame('crm.docs.example.com', $r->hostFor($r->get('crm')));

        $erp = $r->get('erp');
        self::assertSame(['de', Role::READER], [$erp->lang, $erp->readRole]);
        self::assertSame(['bob' => 'admin'], $erp->roles->users);
        self::assertStringEndsWith('/sites/erp', $erp->dataDir('/data'));
    }

    public function testSaveRoundTrip(): void
    {
        $r = $this->registry();
        $r->get('crm')->description = 'Customer <stuff>';
        $r->save();
        $again = new SiteRegistry($this->tmp . '/sites.xml');
        self::assertSame('Customer <stuff>', $again->get('crm')->description);
        self::assertSame(['erp.example.com', 'erp.*'], $again->get('erp')->hosts);
        self::assertSame('editor', $again->get('erp')->roles->default);
        self::assertSame(['{site}.docs.example.com'], $again->hostPatterns);
        self::assertSame('docs', $again->defaultId());
    }

    public function testImplicitSiteWithoutConfig(): void
    {
        $r = $this->registry(null);
        self::assertTrue($r->isImplicit());
        self::assertSame('default', $r->default()->id);
        self::assertSame('/data', $r->default()->dataDir('/data'), 'legacy layout: data directly in data_dir');
    }

    public function testSiteRoles(): void
    {
        $global = new RoleConfig();
        $global->users = ['root' => Role::ADMIN, 'alice' => Role::READER];
        $global->groups = ['Staff' => Role::READER];
        $erp = $this->registry()->get('erp');
        $groups = new class implements \Pdocu\Auth\GroupProvider {
            public function groupsFor(User $user): array
            {
                return $user->name === 'carol' ? ['CN=ERP-Team,DC=x', 'CN=Staff,DC=x'] : [];
            }
        };
        $resolver = new RoleResolver($global, $groups);
        $u = fn(string $n) => new User($n);

        self::assertSame(Role::ADMIN, $resolver->roleFor($u('root'), $erp), 'global admin everywhere');
        self::assertSame(Role::ADMIN, $resolver->roleFor($u('bob'), $erp), 'site user entry');
        self::assertSame(Role::READER, $resolver->roleFor($u('bob')), 'site entry does not leak');
        self::assertSame(Role::READER, $resolver->roleFor($u('alice'), $erp), 'global user entry');
        self::assertSame(Role::EDITOR, $resolver->roleFor($u('carol'), $erp), 'site group');
        self::assertSame(Role::READER, $resolver->roleFor($u('carol')), 'site group only on its site');
        self::assertSame(Role::EDITOR, $resolver->roleFor($u('dave'), $erp), 'site default');
        self::assertSame(Role::READER, $resolver->roleFor($u('dave')), 'global default');
    }

    /** @return array{0:SiteContext,1:?ServerRequestInterface,2:ResponseInterface} */
    private function dispatch(SiteRegistry $r, string $url, string $base = ''): array
    {
        $ctx = new SiteContext($r, $base);
        $mw = new SiteMiddleware($ctx, new ResponseFactory());
        $handler = new class implements RequestHandlerInterface {
            public ?ServerRequestInterface $seen = null;
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->seen = $request;
                return (new ResponseFactory())->createResponse(200);
            }
        };
        $res = $mw->process((new ServerRequestFactory())->createServerRequest('GET', $url), $handler);
        return [$ctx, $handler->seen, $res];
    }

    public function testMiddlewareResolution(): void
    {
        $r = $this->registry();

        [$ctx, $req] = $this->dispatch($r, 'http://main.example.org/docs-app/s/erp/p/guide?x=1', '/docs-app');
        self::assertSame('erp', $ctx->site()->id);
        self::assertSame('/docs-app/p/guide', $req->getUri()->getPath(), 'prefix stripped');
        self::assertSame('/docs-app/s/erp', $ctx->linkBase());
        self::assertSame('/docs-app/s/erp/p/guide?x=1', $ctx->originalUri());

        [$ctx, $req] = $this->dispatch($r, 'http://erp.example.com/p/guide');
        self::assertSame('erp', $ctx->site()->id);
        self::assertSame('', $ctx->linkBase(), 'host mapped: no prefix');
        self::assertSame('http://crm.docs.example.com/', $ctx->urlFor($r->get('crm'), 'erp.example.com'));
        self::assertSame('/', $ctx->urlFor($r->get('erp'), 'erp.example.com'));

        [$ctx] = $this->dispatch($r, 'http://other.example.org/');
        self::assertSame('docs', $ctx->site()->id, 'default site');

        [, , $res] = $this->dispatch($r, 'http://x/s/erp');
        self::assertSame(301, $res->getStatusCode());
        self::assertSame('/s/erp/', $res->getHeaderLine('Location'));

        $this->expectException(HttpNotFoundException::class);
        $this->dispatch($r, 'http://x/s/nope/');
    }

    public function testNoDefaultShowsOverview(): void
    {
        $r = $this->registry(str_replace(' default="docs"', '', self::XML));
        [$ctx, $req, $res] = $this->dispatch($r, 'http://other.example.org/p/x');
        self::assertSame(302, $res->getStatusCode());
        self::assertSame('/start', $res->getHeaderLine('Location'));

        [$ctx, $req, $res] = $this->dispatch($r, 'http://other.example.org/start');
        self::assertSame(200, $res->getStatusCode());
        self::assertFalse($ctx->isResolved());
    }
}
