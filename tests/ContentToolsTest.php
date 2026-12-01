<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Auth\Role;
use Pdocu\Auth\User;
use Pdocu\Content\Descriptor;
use Pdocu\Content\FolderMeta;
use Pdocu\Content\LinkRewriter;
use Pdocu\Content\Page;
use Pdocu\Content\PageMover;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PageWriter;
use Pdocu\Content\Redirects;
use Pdocu\Content\TextBlocks;
use Pdocu\Content\Trash;
use Pdocu\History\HistoryStore;
use Pdocu\Render\MarkdownRenderer;
use Pdocu\Render\WebLinkResolver;
use Pdocu\Review\ReviewStore;
use Pdocu\Search\SearchIndex;
use Pdocu\Stats\StatsLog;
use Pdocu\Util\AuditLog;
use PHPUnit\Framework\TestCase;

/** Move / rename with link updates, recycle bin, review queue, templates, snippets, renderer extras. */
final class ContentToolsTest extends TestCase
{
    use TempDirTrait;

    private PageRepository $repo;
    private HistoryStore $history;
    private SearchIndex $index;
    private ReviewStore $review;
    private PageWriter $writer;

    protected function setUp(): void
    {
        $dir = $this->makeTmp();
        $this->repo = new PageRepository($dir . '/content');
        $this->history = new HistoryStore($dir . '/history');
        $this->index = new SearchIndex($dir . '/index/search.json');
        $this->review = new ReviewStore($dir . '/review');
        $this->writer = new PageWriter($this->repo, $this->history, $this->index, $this->review);
    }

    private function page(string $path, string $md, array $tags = []): void
    {
        $d = new Descriptor();
        $d->title = ucfirst(basename($path));
        $d->setTags($tags);
        $this->writer->commit(new Page($path, $md, $d), 'tester');
    }

    private function folder(string $path): void
    {
        $m = new FolderMeta();
        $m->title = ucfirst(basename($path));
        $this->repo->createFolder($path, $m);
    }

    private function mover(): PageMover
    {
        return new PageMover($this->repo, $this->writer, $this->history, $this->index,
            new Redirects($this->tmp . '/redirects.json'), $this->review);
    }

    public function testLinkRewriterHelpers(): void
    {
        self::assertSame('../setup/install', LinkRewriter::relative('guides', 'setup/install'));
        self::assertSame('install', LinkRewriter::relative('setup', 'setup/install'));
        self::assertSame('setup/install', LinkRewriter::relative('', 'setup/install'));
        self::assertSame('../../a', LinkRewriter::relative('x/y', 'a'));
        $md = "See [a](install.md#step-2) and ![img](_media/x.png) and `[code](install)`\n\n```\n[fenced](install)\n```\n\n[ref]: ../other\n<a href=\"install\">html</a> [ext](https://example.com/install)";
        $t = LinkRewriter::targets($md, 'setup');
        self::assertSame(['setup/install', 'setup/_media/x.png', 'other', 'setup/install'], array_column($t, 'target'));
        $out = LinkRewriter::rewrite($md, 'setup', 'setup', fn($p) => $p === 'setup/install' ? 'guides/installation' : null);
        self::assertStringContainsString('[a](../guides/installation.md#step-2)', $out);
        self::assertStringContainsString('`[code](install)`', $out, 'inline code untouched');
        self::assertStringContainsString("[fenced](install)", $out, 'fenced code untouched');
        self::assertStringContainsString('<a href="../guides/installation">', $out);
        self::assertStringContainsString('(https://example.com/install)', $out);
        self::assertStringContainsString('![img](_media/x.png)', $out);
    }

    public function testMovePageUpdatesLinksHistoryAndRedirects(): void
    {
        $this->folder('setup');
        $this->folder('guides');
        file_put_contents($this->repo->mediaDir('setup') . '/../_media-probe', '');  // folder exists
        @mkdir($this->repo->mediaDir('setup'));
        file_put_contents($this->repo->mediaDir('setup') . '/shot.png', 'PNG');
        $this->page('setup/install', "# Install\n\n![shot](_media/shot.png)\n\nNext: [configure](configure)", ['setup']);
        $this->page('setup/configure', "Back to [install](install#top).");
        $this->page('guides/index', "Start with [the installation](../setup/install.md).");
        $this->page('home', "[Install](setup/install) · [Guides](guides/) · [Abs](/setup/install)");

        $r = $this->mover()->movePage('setup/install', 'guides/installation', 'admin');
        self::assertSame('guides/installation', $r['path']);
        self::assertFalse($this->repo->pageExists('setup/install'));
        $moved = $this->repo->load('guides/installation');
        self::assertStringContainsString('![shot](_media/shot.png)', $moved->markdown, 'image copied along');
        self::assertFileExists($this->repo->mediaDir('guides') . '/shot.png');
        self::assertStringContainsString('[configure](../setup/configure)', $moved->markdown, 'own links follow the new folder');
        self::assertStringContainsString('[install](../guides/installation#top)', $this->repo->load('setup/configure')->markdown);
        self::assertStringContainsString('[the installation](installation.md)', $this->repo->load('guides/index')->markdown);
        self::assertStringContainsString('[Install](guides/installation)', $this->repo->load('home')->markdown);
        self::assertStringContainsString('[Abs](/guides/installation)', $this->repo->load('home')->markdown, 'site-absolute links too');
        self::assertCount(3, $r['updated']);
        self::assertNotEmpty($this->history->list('guides/installation'), 'history moved');
        self::assertSame([], $this->history->list('setup/install'));
        self::assertSame('guides/installation', (new Redirects($this->tmp . '/redirects.json'))->resolve('setup/install'));
        $hits = array_column($this->index->search('install'), 'path');
        self::assertContains('guides/installation', $hits);
        self::assertNotContains('setup/install', $hits);
    }

    public function testMoveFolderRewritesInsideAndOutside(): void
    {
        $this->folder('setup');
        $this->folder('setup/linux');
        $this->folder('archive');
        $this->page('setup/index', "Linux: [here](linux/install). Top: [home](../home)");
        $this->page('setup/linux/install', "Up: [setup](../) · [home](../../home)");
        $this->page('home', "[Setup](setup/) · [Linux](setup/linux/install)");

        $r = $this->mover()->moveFolder('setup', 'archive/old-setup', 'admin');
        self::assertTrue($this->repo->pageExists('archive/old-setup/linux/install'));
        self::assertStringContainsString('[home](../../home)', $this->repo->load('archive/old-setup/index')->markdown);
        self::assertStringContainsString('[here](linux/install)', $this->repo->load('archive/old-setup/index')->markdown, 'inside links stay relative');
        self::assertStringContainsString('[home](../../../home)', $this->repo->load('archive/old-setup/linux/install')->markdown);
        $home = $this->repo->load('home')->markdown;
        self::assertStringContainsString('[Setup](archive/old-setup/)', $home);
        self::assertStringContainsString('[Linux](archive/old-setup/linux/install)', $home);
        self::assertNotEmpty($this->history->list('archive/old-setup/linux/install'));
        self::assertSame('archive/old-setup/linux/install', (new Redirects($this->tmp . '/redirects.json'))->resolve('setup/linux/install'));
        self::assertContains('home', $r['updated']);
    }

    public function testTrashRoundTrip(): void
    {
        $trash = new Trash($this->tmp . '/trash');
        $this->folder('team');
        $this->page('team/a', 'A');
        $this->page('team/b', 'B');
        $this->page('solo', 'S');
        $id1 = $trash->putPage($this->repo, 'solo', 'admin');
        $id2 = $trash->putFolder($this->repo, 'team', 'admin');
        self::assertFalse($this->repo->pageExists('solo'));
        self::assertFalse($this->repo->folderExists('team'));
        self::assertCount(2, $trash->all());
        self::assertSame('S', $trash->pageMarkdown($id1));
        self::assertSame(2, $trash->get($id2)['pages']);
        $this->page('solo', 'new one');
        try {
            $trash->restore($id1, $this->repo);
            self::fail('target exists');
        } catch (\Pdocu\Content\InvalidPathException $e) {
            self::assertSame('exists', $e->getMessage());
        }
        self::assertSame(['team/a', 'team/b'], $trash->restore($id2, $this->repo));
        self::assertSame('B', $this->repo->load('team/b')->markdown);
        $trash->purge($id1);
        self::assertSame([], $trash->all());
    }

    public function testReviewQueue(): void
    {
        $this->page('guide', 'v1');
        $editor = new User('ed', role: Role::EDITOR);
        $admin = new User('boss', role: Role::ADMIN);
        $p = $this->repo->load('guide');
        $p->markdown = 'v2 by ed';
        $r = $this->writer->submit($p, $editor, true);
        self::assertSame('review', $r['state']);
        self::assertSame('v1', $this->repo->load('guide')->markdown, 'readers keep the published version');
        self::assertSame('ed', $this->review->info('guide')['author']);
        self::assertSame(1, $this->review->info('guide')['base']);
        self::assertSame('v2 by ed', $this->review->get('guide')->markdown);

        $new = new Page('fresh', 'brand new', new Descriptor());
        self::assertSame('review', $this->writer->submit($new, $editor, true)['state']);
        self::assertFalse($this->repo->pageExists('fresh'));
        self::assertTrue($this->review->info('fresh')['new']);
        self::assertCount(2, $this->review->all());

        // admins publish directly, and that clears a pending change
        $p2 = $this->repo->load('guide');
        $p2->markdown = 'v2 by boss';
        self::assertSame('published', $this->writer->submit($p2, $admin, true)['state']);
        self::assertFalse($this->review->has('guide'));
        self::assertSame(2, $this->repo->descriptor('guide')->revision);
        self::assertSame('published', $this->writer->submit($this->repo->load('guide'), $editor, false)['state'], 'review off');

        // approve = commit as the author
        $pending = $this->review->get('fresh');
        $rev = $this->writer->commit($pending, 'ed');
        $this->review->remove('fresh');
        $this->review->decide('fresh', 'approved', 'boss', 'ok', 'ed');
        self::assertSame(1, $rev);
        self::assertSame('ed', $this->repo->descriptor('fresh')->createdBy);
        self::assertSame('approved', $this->review->decisions()['fresh']['decision']);
    }

    public function testTemplatesAndSnippets(): void
    {
        $builtin = $this->tmp . '/builtin';
        mkdir($builtin);
        file_put_contents($builtin . '/how-to.md', "<!-- How-to | Steps -->\n# {{title}}\n\nBy {{user}} on {{date}}");
        $tpl = new TextBlocks($this->tmp . '/templates', $builtin);
        self::assertSame('How-to', $tpl->all()['how-to']['title']);
        self::assertTrue($tpl->all()['how-to']['builtin']);
        self::assertSame("# T\n\nBy ann on 2026-01-01", TextBlocks::fill($tpl->get('how-to'), ['title' => 'T', 'user' => 'ann', 'date' => '2026-01-01']));
        $tpl->save('how-to', 'Our how-to', '', "# {{title}}\n\nCustom");
        self::assertTrue($tpl->all()['how-to']['own']);
        self::assertStringContainsString('Custom', $tpl->get('how-to'));
        $tpl->delete('how-to');
        self::assertStringContainsString('By {{user}}', $tpl->get('how-to'), 'back to the built-in one');
        self::assertNull($tpl->get('../etc'));

        $snip = new TextBlocks($this->tmp . '/snippets');
        $snip->save('support', 'Support', '', "> [!TIP]\n> Call **1234**");
        $r = new MarkdownRenderer(null, fn($n) => $snip->get($n));
        $html = $r->render("Intro\n\n{{snippet support}}\n\n```\n{{snippet support}}\n```", '', new WebLinkResolver(''))['html'];
        self::assertStringContainsString('<blockquote class="callout callout-tip">', $html);
        self::assertStringContainsString('<strong>1234</strong>', $html);
        self::assertStringContainsString('<code>{{snippet support}}', $html, 'not inside code');
    }

    public function testRendererExtras(): void
    {
        $r = new MarkdownRenderer(fn($k) => $k === 'callout_warning' ? 'Achtung' : $k);
        $html = $r->render("# T\n\n[TOC]\n\n## A\n\n> [!WARNING]\n> Careful <script>x</script>\n\n### A1\n\n## B\n\n```mermaid\ngraph TD; A-->B\n```\n\n```plantuml\nA -> B\n```",
            '', new WebLinkResolver(''), ['anchors' => true])['html'];
        self::assertStringContainsString('<p class="callout-title">Achtung</p>', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('<div class="toc-inline">', $html);
        self::assertStringContainsString('<a href="#a1"', $html);
        self::assertStringContainsString('<pre class="mermaid">graph TD; A--&gt;B', $html);
        self::assertStringContainsString('class="language-plantuml"', $html, 'no PlantUML server: stays code');
        self::assertStringContainsString('class="heading-anchor" href="#b"', $html);
        self::assertSame('SoWkIImgAStDuN9KqBLJSE9oICrB0N81', \Pdocu\Render\Diagrams::encode("@startuml\nA -> B\n@enduml"), 'PlantUML text encoding');
    }

    public function testStatsAndAuditQuery(): void
    {
        $s = new StatsLog($this->tmp . '/stats');
        $s->view('a', '2026-11-30');
        $s->view('a', '2026-12-01');
        $s->view('b', '2026-12-01');
        $s->search('Backup ', 3, '2026-12-01');
        $s->search('vpn', 0, '2026-12-01');
        $sum = $s->summary(7, '2026-12-01');
        self::assertSame(['a' => 2, 'b' => 1], $sum['views']);
        self::assertSame(3, $sum['total']);
        self::assertSame(['vpn' => 1], $sum['empty']);
        self::assertArrayHasKey('backup', $sum['searches']);
        self::assertCount(7, $sum['daily']);
        self::assertTrue(StatsLog::isBot('Googlebot/2.1'));
        self::assertFalse(StatsLog::isBot('Mozilla/5.0 (Windows NT 10.0)'));

        $log = new AuditLog($this->tmp . '/audit.log');
        $log->write('page.save', 'ann', 'erp', ['path' => 'x']);
        $log->write('page.delete', 'bob', 'hr', ['path' => 'y']);
        $log->write('site.roles', 'ann', 'hr');
        self::assertCount(2, $log->query(['user' => 'ann']));
        self::assertCount(1, $log->query(['site' => 'hr', 'event' => 'page.']));
        self::assertSame('site.roles', $log->query([])[0]['event'], 'newest first');
        self::assertCount(1, $log->query(['text' => '"y"']));
    }
}
