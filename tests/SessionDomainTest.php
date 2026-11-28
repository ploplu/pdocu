<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Http\SessionMiddleware;
use Pdocu\Site\SiteRegistry;
use PHPUnit\Framework\TestCase;

final class SessionDomainTest extends TestCase
{
    use TempDirTrait;

    public function testSharedDomain(): void
    {
        $hosts = ['admin.docs.corp.example.com', 'erp.docs.corp.example.com'];
        self::assertSame('docs.corp.example.com', SessionMiddleware::sharedDomain('erp.docs.corp.example.com', $hosts));
        self::assertSame('docs.corp.example.com', SessionMiddleware::sharedDomain('admin.docs.corp.example.com', $hosts));
        self::assertSame('docs.corp.example.com', SessionMiddleware::sharedDomain('docs.corp.example.com', $hosts), 'main host shares too');
        self::assertSame('', SessionMiddleware::sharedDomain('other.example.org', $hosts), 'unrelated host stays host-only');
        self::assertSame('', SessionMiddleware::sharedDomain('127.0.0.1', $hosts));
        self::assertSame('', SessionMiddleware::sharedDomain('localhost', $hosts));
        self::assertSame('', SessionMiddleware::sharedDomain('a.co.uk', ['b.co.uk']), 'never a public suffix');
        self::assertSame('', SessionMiddleware::sharedDomain('erp.docs.corp.example.com', ['erp.docs.corp.example.com']), 'single host: host-only');
    }

    public function testModes(): void
    {
        $hosts = ['a.docs.example.com', 'b.docs.example.com'];
        self::assertSame('docs.example.com', (new SessionMiddleware('', null, 'auto', 1, 1, $hosts))->domainFor('a.docs.example.com:8443'));
        self::assertSame('', (new SessionMiddleware('', null, null, 1, 1, $hosts))->domainFor('a.docs.example.com'));
        $explicit = new SessionMiddleware('', null, '.docs.example.com', 1, 1);
        self::assertSame('docs.example.com', $explicit->domainFor('x.docs.example.com'));
        self::assertSame('', $explicit->domainFor('evil.example.net'), 'explicit domain only used where it applies');
    }

    public function testHostsFromRegistry(): void
    {
        $file = $this->makeTmp() . '/sites.xml';
        file_put_contents($file, '<sites><host-pattern>{site}.kb.example.com</host-pattern><site id="a"><host>a.example.com</host><host>a.*</host></site><site id="b"/></sites>');
        $hosts = (new SiteRegistry($file))->concreteHosts();
        self::assertSame(['a.example.com', 'site.kb.example.com'], $hosts);
        self::assertSame('example.com', SessionMiddleware::sharedDomain('b.kb.example.com', $hosts), 'covers all site hosts');
        self::assertSame('kb.example.com', SessionMiddleware::sharedDomain('b.kb.example.com', ['site.kb.example.com']));
    }
}
