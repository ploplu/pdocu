<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Content\Descriptor;
use Pdocu\Export\PdfExporter;
use Pdocu\Export\PdfLayout;
use Pdocu\Export\PdfLayoutStore;
use Pdocu\Http\SecurityMiddleware;
use Pdocu\Settings\Settings;
use Pdocu\Site\SiteContext;
use Pdocu\Site\SiteMiddleware;
use Pdocu\Site\SiteRegistry;
use Pdocu\Util\Xml;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class SecurityTest extends TestCase
{
    use TempDirTrait;

    public function testXmlRejectsDoctypeAndEntities(): void
    {
        $bomb = '<?xml version="1.0"?><!DOCTYPE lolz [<!ENTITY lol "lol"><!ENTITY lol2 "&lol;&lol;">]><page><title>&lol2;</title></page>';
        self::assertNull(Xml::load($bomb));
        $xxe = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><page><title>&e;</title></page>';
        self::assertSame('', Descriptor::fromXml($xxe)->title);
        self::assertNotNull(Xml::load('<page><title>ok</title></page>'));
        self::assertNull(Xml::load('<broken'));
    }

    public function testPdfTemplateSanitizing(): void
    {
        $html = '<div onclick="x()" class="a">{title}<script>bad()</script><iframe src="//e"></iframe>'
            . '<img src="https://tracker/x.png"><a href="javascript:alert(1)">l</a><svg onload="x"></svg></div>';
        $out = PdfExporter::fill($html, ['title' => '&lt;b&gt;']);
        self::assertStringNotContainsString('onclick', $out);
        self::assertStringNotContainsString('script', $out);
        self::assertStringNotContainsString('bad()', $out);
        self::assertStringNotContainsString('iframe', $out);
        self::assertStringNotContainsString('https:', $out);
        self::assertStringNotContainsString('javascript:', $out);
        self::assertStringNotContainsString('<svg', $out);
        self::assertStringContainsString('&lt;b&gt;', $out, 'placeholder value stays escaped');
        self::assertStringContainsString('class="a"', $out);

        $css = PdfExporter::cleanCss("@import url(http://evil);\nh1 { background: url('file:///etc/passwd'); color: red }</style><script>");
        self::assertStringNotContainsString('@import', $css);
        self::assertStringNotContainsString('url(', $css);
        self::assertStringNotContainsString('</style', $css);
        self::assertStringContainsString('color: red', $css);
    }

    public function testPlaceholdersAreEscaped(): void
    {
        $d = new Descriptor();
        $d->modifiedBy = '<img src=x onerror=alert(1)>';
        $v = PdfExporter::placeholders(PdfLayout::standard(), 'T & <C>', 'p', $d, ['app' => '<b>', 'site' => '"s"'], null);
        self::assertSame('T &amp; &lt;C&gt;', $v['title']);
        self::assertStringNotContainsString('<img', $v['author']);
        self::assertSame('&lt;b&gt;', $v['app']);
        self::assertSame('', $v['logo']);
    }

    public function testLayoutStoreRoundTrip(): void
    {
        $dir = $this->makeTmp();
        $store = new PdfLayoutStore($dir . '/layouts.xml', $dir . '/assets');
        self::assertSame(['standard', 'minimal'], array_keys($store->all()), 'defaults without config file');
        $l = new PdfLayout('corp');
        $l->title = 'Corp';
        $l->header = '<b>{title}</b> ]]> tricky';
        $l->marginTop = 40;
        $l->orientation = 'landscape';
        $store->put($l, true);
        $store->save();

        $again = new PdfLayoutStore($dir . '/layouts.xml', $dir . '/assets');
        self::assertSame('corp', $again->defaultId());
        self::assertSame('<b>{title}</b> ]]> tricky', $again->get('corp')->header, 'CDATA terminator survives');
        self::assertSame([40, 'landscape'], [$again->get('corp')->marginTop, $again->get('corp')->orientation]);
        self::assertSame('minimal', $again->resolve('minimal', 'corp')->id);
        self::assertSame('corp', $again->resolve('nope', '')->id);
        self::assertSame(80, PdfLayoutStore::clampMargin(999));
        self::assertFalse(PdfLayoutStore::validId('../x'));
    }

    public function testSettingsValidation(): void
    {
        $file = $this->makeTmp() . '/settings.json';
        $s = new Settings($file, ['app_name' => 'pdocu']);
        self::assertSame('pdocu', $s->appName());
        $s->save(['app_name' => "  ACME\x00 Docs  ", 'accent_color' => 'red;}body{display:none', 'tagline' => str_repeat('x', 500)]);
        $again = new Settings($file, []);
        self::assertSame('ACME Docs', $again->appName());
        self::assertSame('#2563eb', $again->get('accent_color'), 'invalid colour rejected (CSS injection)');
        self::assertSame(200, mb_strlen($again->get('tagline')));
    }

    private function security(array $config = []): SecurityMiddleware
    {
        $file = $this->makeTmp() . '/sites.xml';
        file_put_contents($file, '<sites><site id="erp"><host>erp.example.com</host></site></sites>');
        return new SecurityMiddleware($config, new SiteRegistry($file), new ResponseFactory());
    }

    public function testOriginCheck(): void
    {
        $sec = $this->security();
        $f = new ServerRequestFactory();
        $post = $f->createServerRequest('POST', 'https://docs.example.com/new');
        self::assertTrue($sec->sameOrigin($post), 'no Origin header (old clients) is allowed; CSRF token still required');
        self::assertTrue($sec->sameOrigin($post->withHeader('Origin', 'https://docs.example.com')));
        self::assertFalse($sec->sameOrigin($post->withHeader('Origin', 'https://evil.example')));
        self::assertFalse($sec->sameOrigin($post->withHeader('Origin', 'null')));
        self::assertFalse($sec->sameOrigin($post->withHeader('Sec-Fetch-Site', 'cross-site')));
    }

    public function testTrustedHostsAndHeaders(): void
    {
        $sec = $this->security(['trusted_hosts' => ['docs.example.com', '*.intranet.example']]);
        self::assertTrue($sec->hostAllowed('docs.example.com'));
        self::assertTrue($sec->hostAllowed('erp.example.com'), 'site hosts are trusted automatically');
        self::assertTrue($sec->hostAllowed('a.intranet.example'));
        self::assertFalse($sec->hostAllowed('evil.example'));

        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new ResponseFactory())->createResponse()->withHeader('Content-Type', 'text/html');
            }
        };
        $f = new ServerRequestFactory();
        $res = $sec->process($f->createServerRequest('GET', 'https://docs.example.com/'), $handler);
        self::assertStringContainsString("script-src 'self'", $res->getHeaderLine('Content-Security-Policy'));
        self::assertStringContainsString("object-src 'none'", $res->getHeaderLine('Content-Security-Policy'));
        self::assertSame('nosniff', $res->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('SAMEORIGIN', $res->getHeaderLine('X-Frame-Options'));
        self::assertStringStartsWith('max-age=', $res->getHeaderLine('Strict-Transport-Security'));
        self::assertStringContainsString('no-store', $res->getHeaderLine('Cache-Control'));

        self::assertSame(400, $sec->process($f->createServerRequest('GET', 'https://evil.example/'), $handler)->getStatusCode());
        $evilPost = $f->createServerRequest('POST', 'https://docs.example.com/new')->withHeader('Origin', 'https://evil.example');
        self::assertSame(403, $sec->process($evilPost, $handler)->getStatusCode());
    }

    public function testHostBoundSiteIsIsolated(): void
    {
        $file = $this->makeTmp() . '/sites.xml';
        file_put_contents($file, '<sites default="docs"><site id="docs"/><site id="erp"><host>erp.example.com</host></site></sites>');
        $registry = new SiteRegistry($file);
        $run = function (string $url) use ($registry) {
            $ctx = new SiteContext($registry, '');
            $handler = new class implements RequestHandlerInterface {
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return (new ResponseFactory())->createResponse(200);
                }
            };
            $res = (new SiteMiddleware($ctx, new ResponseFactory()))->process((new ServerRequestFactory())->createServerRequest('GET', $url), $handler);
            return [$ctx, $res];
        };

        [$ctx] = $run('http://erp.example.com/p/x');
        self::assertTrue($ctx->isHostBound());
        [$ctx] = $run('http://main.example.com/s/erp/p/x');
        self::assertFalse($ctx->isHostBound(), 'prefix access is not isolated');

        [, $res] = $run('http://erp.example.com/start');
        self::assertSame(302, $res->getStatusCode(), 'start page redirects home on a site host');
        [, $res] = $run('http://erp.example.com/s/erp/p/x');
        self::assertSame('/p/x', $res->getHeaderLine('Location'), 'own prefix redirects to clean URL');

        $this->expectException(HttpNotFoundException::class);
        $run('http://erp.example.com/s/docs/');
    }
}
