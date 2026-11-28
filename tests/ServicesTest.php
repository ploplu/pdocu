<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Export\ExportLinkResolver;
use Pdocu\Lock\LockManager;
use Pdocu\Render\EditorMedia;
use Pdocu\Render\MarkdownRenderer;
use Pdocu\Render\WebLinkResolver;
use Pdocu\Search\SearchIndex;
use PHPUnit\Framework\TestCase;

final class ServicesTest extends TestCase
{
    use TempDirTrait;

    public function testLocks(): void
    {
        $now = 1000;
        $locks = new LockManager($this->makeTmp(), 60, function () use (&$now) { return $now; });

        self::assertTrue($locks->acquire('a/b', 'alice')['ok']);
        self::assertFalse($locks->acquire('a/b', 'bob')['ok']);
        self::assertTrue($locks->isLockedByOther('a/b', 'bob'));
        self::assertTrue($locks->acquire('a/b', 'alice')['ok'], 'renew by owner');

        $now += 61;
        self::assertNull($locks->get('a/b'), 'expired');
        self::assertTrue($locks->acquire('a/b', 'bob')['ok']);

        $locks->release('a/b', 'alice');
        self::assertNotNull($locks->get('a/b'), 'only the owner releases');
        $locks->release('a/b', 'alice', true);
        self::assertNull($locks->get('a/b'));
    }

    public function testSearch(): void
    {
        $idx = new SearchIndex($this->makeTmp() . '/search.json');
        $idx->update('guides/install', 'Installation guide', ['setup', 'windows'], 'Configure **IIS** and PHP.');
        $idx->update('guides/backup', 'Backup', ['ops'], 'Copy the data folder. Works on Windows and Linux.');
        $idx->update('faq', 'FAQ', [], 'Frequently asked questions about installation.');

        $paths = fn(array $r) => array_column($r, 'path');
        self::assertSame(['guides/install', 'faq'], $paths($idx->search('install')), 'prefix match, title ranks higher');
        self::assertSame(['guides/install'], $paths($idx->search('tag:setup')));
        self::assertSame(['guides/backup'], $paths($idx->search('windows linux')), 'AND semantics');
        self::assertSame(['guides/install'], $paths($idx->search('tag:windows iis')));
        self::assertSame([], $paths($idx->search('install', fn($p) => $p === 'nothing')), 'ACL filter');

        $idx->remove('faq');
        $fresh = new SearchIndex($this->tmp . '/search.json');
        self::assertSame(['guides/install'], $paths($fresh->search('install')));
        self::assertSame(['ops' => 1, 'setup' => 1, 'windows' => 1], $fresh->tagCloud());
    }

    public function testMarkdownLinksAndSanitizing(): void
    {
        $r = new MarkdownRenderer();
        $out = $r->render(
            "# Title\n\n![s](_media/a.png) [rel](other.md#x) [up](../index) [ext](https://example.com)\n\n<script>alert(1)</script>\n\n[bad](javascript:alert(1))\n\n## Title",
            'guides',
            new WebLinkResolver('/docs')
        );
        $html = $out['html'];
        self::assertStringContainsString('src="/docs/media/guides/_media/a.png"', $html);
        self::assertStringContainsString('href="/docs/p/guides/other#x"', $html);
        self::assertStringContainsString('href="/docs/"', $html);
        self::assertStringContainsString('href="https://example.com"', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertSame(['title', 'title-2'], array_column($out['toc'], 'id'));
    }

    public function testEditorMediaRoundTrip(): void
    {
        $md = "![a](_media/x.png) and <img src=\"_media/y.png\"> and ![b](./_media/z.png)";
        $prefix = '/docs/media/guides/';
        $editor = EditorMedia::toEditor($md, $prefix);
        self::assertStringContainsString('](/docs/media/guides/_media/x.png)', $editor);
        self::assertStringContainsString('src="/docs/media/guides/_media/y.png"', $editor);
        self::assertSame("![a](_media/x.png) and <img src=\"_media/y.png\"> and ![b](_media/z.png)",
            EditorMedia::fromEditor($editor, $prefix));
        self::assertSame('![c](_media/q.png)',
            EditorMedia::fromEditor('![c](https://docs.example.com/docs/media/guides/_media/q.png)', $prefix));
    }

    public function testRelativeExportLinks(): void
    {
        self::assertSame('other.html', ExportLinkResolver::relative('guides', 'guides/other.html'));
        self::assertSame('../index.html', ExportLinkResolver::relative('guides', 'index.html'));
        self::assertSame('sub/x.html', ExportLinkResolver::relative('', 'sub/x.html'));
        self::assertSame('../b/x.html', ExportLinkResolver::relative('a', 'b/x.html'));
    }
}
