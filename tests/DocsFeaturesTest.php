<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Auth\Acl;
use Pdocu\Auth\Role;
use Pdocu\Auth\User;
use Pdocu\Auth\UserLists;
use Pdocu\Content\Descriptor;
use Pdocu\Content\FolderMeta;
use Pdocu\Content\LinkRewriter;
use Pdocu\Content\Page;
use Pdocu\Content\PageMover;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PageWriter;
use Pdocu\Content\Redirects;
use Pdocu\Content\TreeBuilder;
use Pdocu\Export\StaticSiteExporter;
use Pdocu\History\HistoryStore;
use Pdocu\Ops\HealthCheck;
use Pdocu\Ops\Storage;
use Pdocu\Render\Math;
use Pdocu\Render\MarkdownRenderer;
use Pdocu\Render\WebLinkResolver;
use Pdocu\Review\ReviewStore;
use Pdocu\Search\SearchIndex;
use Pdocu\Site\Site;
use Pdocu\Site\SiteServices;
use Pdocu\Site\VersionStore;
use PHPUnit\Framework\TestCase;

/**
 * Versions, translations, includes, math, ordering, favorites, static export,
 * storage / history cleanup, health check and multiple approvals.
 */
final class DocsFeaturesTest extends TestCase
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

    private function page(string $path, string $md, ?callable $edit = null): Page
    {
        $d = new Descriptor();
        $d->title = ucfirst(basename($path));
        if ($edit !== null) {
            $edit($d);
        }
        $p = new Page($path, $md, $d);
        $this->writer->commit($p, 'tester');
        return $p;
    }

    private function folder(string $path, ?callable $edit = null): void
    {
        $m = new FolderMeta();
        $m->title = ucfirst(basename($path));
        if ($edit !== null) {
            $edit($m);
        }
        $this->repo->createFolder($path, $m);
    }

    private static function user(string $name, string $role): User
    {
        $u = new User($name, '', $name, 'local');
        $u->role = $role;
        return $u;
    }

    public function testVersionsAreFrozenCopiesWithOwnStorage(): void
    {
        $this->folder('guides');
        $this->page('guides/install', "# Install\n\nVersion one text ![x](_media/a.png)");
        $site = new Site('docs');
        $services = new SiteServices($this->tmp . '/data', []);
        $live = $services->repo($site);
        // put content into the services' live repository
        VersionStore::copyTree($this->repo->root(), $live->root());

        $store = $services->versions($site);
        $v = $store->create('2.1', 'Version 2.1', 'admin', $live);
        $this->assertSame(1, $v['pages']);
        $this->assertNotNull($store->get('2.1'));

        // the live content changes, the version does not
        $p = $live->load('guides/install');
        $p->markdown = "# Install\n\nVersion two text";
        $live->save($p);

        $vs = $services->versionSite($site, '2.1');
        $this->assertNotNull($vs);
        $this->assertTrue($vs->isVersion());
        $this->assertSame('docs', $vs->id);
        $this->assertFalse($vs->review);
        $this->assertStringContainsString('one', $services->repo($vs)->load('guides/install')->markdown);
        $this->assertStringContainsString('two', $services->repo($site)->load('guides/install')->markdown);
        // its own search index
        $this->assertNotSame([], $services->index($vs)->search('one'));

        $this->assertNull($services->versionSite($site, 'nope'));
        $this->assertNull($services->versionSite($vs, '2.1'), 'no versions of versions');
        try {
            $store->create('2.1', '', 'admin', $live);
            $this->fail('duplicate');
        } catch (\Pdocu\Content\InvalidPathException $e) {
            $this->assertSame('exists', $e->getMessage());
        }
        $this->assertFalse(VersionStore::validSlug('../x'));
        $this->assertFalse(VersionStore::validSlug('a/b'));

        $store->setCurrentLabel('2.2 (next)');
        $this->assertSame('2.2 (next)', $store->currentLabel());
        $store->delete('2.1');
        $this->assertNull($store->get('2.1'));
        $this->assertDirectoryDoesNotExist($store->dir('2.1'));
    }

    public function testTranslationsMetadataIndexAndMove(): void
    {
        $this->folder('guides');
        $this->page('guides/install', "# Install\n\nText");
        $this->page('guides/install-de', "# Installation\n\nText", static function (Descriptor $d) {
            $d->lang = 'de';
            $d->translationOf = 'guides/install';
            $d->translationRev = 1;
        });
        $d = Descriptor::fromXml($this->repo->descriptor('guides/install-de')->toXml());
        $this->assertSame('de', $d->lang);
        $this->assertSame('guides/install', $d->translationOf);
        $this->assertSame(1, $d->translationRev);
        $this->assertSame('pt-br', Descriptor::validLang('PT-BR'));
        $this->assertSame('', Descriptor::validLang('<x>'));

        $tr = $this->index->translations('guides/install');
        $this->assertSame([['path' => 'guides/install-de', 'lang' => 'de', 'title' => 'Install-de']], $tr);

        // translations beside their original are not listed in the navigation
        $acl = new Acl($this->repo, Role::PUBLIC, Role::EDITOR);
        $tree = (new TreeBuilder($this->repo, $acl))->build(self::user('ed', Role::EDITOR));
        $guides = $tree[0]['children'];
        $this->assertSame(['guides/install'], array_column($guides, 'path'));
        $this->assertTrue($tree[0]['sortable']);

        // moving the original keeps the translation linked
        $mover = new PageMover($this->repo, $this->writer, $this->history, $this->index, new Redirects($this->tmp . '/r.json'), $this->review);
        $this->folder('setup');
        $mover->movePage('guides/install', 'setup/install', 'tester');
        $this->assertSame('setup/install', $this->repo->descriptor('guides/install-de')->translationOf);
        $this->assertSame('guides/install-de', $this->index->translations('setup/install')[0]['path']);
    }

    public function testIncludeInsertsReadablePagesOnly(): void
    {
        $this->folder('shared');
        $this->folder('guides');
        $this->page('shared/warning', "# Warning\n\nDo not unplug. ![i](_media/w.png) [more](../guides/faq)");
        $this->page('shared/secret', "# Secret\n\nHidden text", static function (Descriptor $d) {
            $d->aclRead = Role::ADMIN;
        });
        $acl = new Acl($this->repo, Role::PUBLIC, Role::EDITOR);
        $reader = self::user('r', Role::READER);
        $r = new MarkdownRenderer(null, null,
            fn(string $p): ?string => $this->repo->load($p)?->markdown,
            fn(string $p): bool => $acl->canRead($reader, $p));
        $links = new WebLinkResolver('/base');
        $html = $r->render("Intro\n\n{{include ../shared/warning}}\n\n{{include /shared/secret}}\n\n{{include missing}}\n\n`{{include shared/warning}}`", 'guides', $links)['html'];
        $this->assertStringContainsString('Do not unplug', $html);
        $this->assertStringNotContainsString('<h1>Warning', $html, 'leading title left out');
        $this->assertStringContainsString('/base/media/shared/_media/w.png', $html, 'image rebased');
        $this->assertStringContainsString('href="/base/p/guides/faq"', $html, 'link rebased');
        $this->assertStringNotContainsString('Hidden text', $html);
        $this->assertSame(2, substr_count($html, 'callout-caution'), 'unreadable and missing look the same');
        $this->assertStringContainsString('<code>{{include shared/warning}}</code>', $html);

        // includes follow moves and count as links
        $t = LinkRewriter::targets("{{include ../shared/warning}}\n", 'guides');
        $this->assertSame('shared/warning', $t[0]['target']);
        $md = LinkRewriter::rewrite("{{include ../shared/warning}}\n", 'guides', 'guides',
            static fn(string $p) => $p === 'shared/warning' ? 'common/warning' : null);
        $this->assertSame("{{include ../common/warning}}\n", $md);
    }

    public function testMathFormulas(): void
    {
        [$md, $found] = Math::extract("Energy \$E = mc^2\$ costs \$5 and \$10.\n\n\$\$\n\\sum_{i=1}^n i\n\$\$\n\n```math\na_1\n```\n\n```\n\$x\$ in code\n```\n\n`\$y\$`");
        $this->assertCount(3, $found);
        $this->assertSame('E = mc^2', $found[0]['tex']);
        $this->assertFalse($found[0]['display']);
        $this->assertSame('\sum_{i=1}^n i', $found[1]['tex']);
        $this->assertTrue($found[1]['display']);
        $this->assertSame('a_1', $found[2]['tex']);
        $this->assertStringContainsString('$5 and $10', $md);
        $this->assertStringContainsString('$x$ in code', $md);

        $html = (new MarkdownRenderer())->render("A \$a_1 * b_2\$ and\n\n\$\$x^2\$\$", '', new WebLinkResolver(''))['html'];
        $this->assertStringContainsString('<span class="math-inline">a_1 * b_2</span>', $html);
        $this->assertStringContainsString('<div class="math-display">x^2</div>', $html);
    }

    public function testReorderAndSorting(): void
    {
        $this->folder('b-folder');
        $this->page('alpha', 'a');
        $this->page('beta', 'b');
        $this->assertSame(['b-folder', 'alpha', 'beta'], array_column($this->repo->children(''), 'name'), 'folders first by default');
        $this->assertSame(3, $this->repo->reorder('', ['beta', 'b-folder', 'alpha', 'unknown']));
        $this->assertSame(['beta', 'b-folder', 'alpha'], array_column($this->repo->children(''), 'name'));
        // no new revision for the sort position
        $this->assertSame(1, $this->repo->descriptor('beta')->revision);
        $this->assertCount(1, $this->history->list('beta'));
    }

    public function testApprovalsByOtherAdmins(): void
    {
        $this->folder('legal', static fn(FolderMeta $m) => $m->approvals = 2);
        $this->folder('legal/contracts');
        $this->assertSame(2, $this->repo->approvalsRequired('legal/contracts/nda'));
        $this->assertSame(0, $this->repo->approvalsRequired('other'));
        $this->assertSame(2, FolderMeta::fromXml($this->repo->folderMeta('legal')->toXml())->approvals);

        $admin = self::user('anna', Role::ADMIN);
        $this->assertTrue(PageWriter::needsReview(false, $admin, 2), 'also admins');
        $this->assertFalse(PageWriter::needsReview(false, $admin, 0));
        $d = new Descriptor();
        $d->title = 'NDA';
        $r = $this->writer->submit(new Page('legal/contracts/nda', 'text', $d), $admin, false, 2);
        $this->assertSame('review', $r['state']);
        $info = $this->review->info('legal/contracts/nda');
        $this->assertSame(2, $info['needed']);
        $this->assertSame(0, $this->review->addApproval('legal/contracts/nda', 'anna', ''), 'not the author');
        $this->assertSame(1, $this->review->addApproval('legal/contracts/nda', 'bob', 'ok'));
        $this->assertSame(0, $this->review->addApproval('legal/contracts/nda', 'bob', 'again'), 'only once');
        $this->assertSame(2, $this->review->addApproval('legal/contracts/nda', 'carl', ''));
        // a new version of the change needs the approvals again
        $this->writer->submit(new Page('legal/contracts/nda', 'text 2', $d), $admin, false, 2);
        $this->assertSame([], $this->review->info('legal/contracts/nda')['approvals']);
    }

    public function testHistoryCleanupAndStorage(): void
    {
        $p = $this->page('doc', 'v1');
        for ($i = 2; $i <= 5; $i++) {
            $p->markdown = 'v' . $i;
            $this->writer->commit($p, 'tester');
            usleep(2000);
        }
        $this->assertCount(5, $this->history->list('doc'));
        $dry = $this->history->prune(2, 0, true);
        $this->assertSame(3, $dry['revisions']);
        $this->assertCount(5, $this->history->list('doc'), 'dry run');
        $this->assertSame(0, $this->history->prune(2, 30)['revisions'], 'not old enough');
        $this->assertSame(3, $this->history->prune(2, 0)['revisions']);
        $list = $this->history->list('doc');
        $this->assertCount(2, $list);
        $this->assertSame(5, $list[0]['descriptor']->revision, 'newest kept');
        // age only (keep = 0): the current version always stays
        $this->assertSame(1, $this->history->prune(0, 1, false, time() + 3 * 86400)['revisions']);
        $this->assertCount(1, $this->history->list('doc'));

        $storage = new Storage($this->tmp);
        $u = $storage->usage();
        $this->assertGreaterThan(0, $u['pages']['bytes']);
        $this->assertGreaterThan(0, $u['history']['files']);
        $this->assertSame($u['total']['files'], array_sum(array_column(array_intersect_key($u, array_flip(Storage::PARTS)), 'files')));
        $storage->saveRules(10, 0, true);
        $this->assertTrue($storage->isDue());
        $storage->prune($this->history);
        $this->assertFalse($storage->isDue(), 'ran today');
        $storage->saveRules(0, 0, true);
        $this->assertFalse($storage->rules()['auto'], 'no rules, nothing automatic');
    }

    public function testFavoritesAndRecent(): void
    {
        $lists = new UserLists($this->tmp . '/lists');
        $u = self::user('jdoe', Role::READER);
        $this->assertTrue($lists->toggleFavorite($u, 'docs', 'guides/install', 'Install'));
        $this->assertTrue($lists->isFavorite($u, 'docs', 'guides/install'));
        $this->assertFalse($lists->toggleFavorite($u, 'docs', 'guides/install', 'Install'));
        $this->assertSame([], $lists->favorites($u));
        for ($i = 0; $i < UserLists::MAX_RECENT + 3; $i++) {
            $lists->visit($u, 'docs', 'p' . $i, 'Page ' . $i);
        }
        $lists->visit($u, 'docs', 'p3', 'Page 3');
        $recent = $lists->recent($u);
        $this->assertCount(UserLists::MAX_RECENT, $recent);
        $this->assertSame('p3', $recent[0]['path']);
        $this->assertSame([], $lists->recent(User::anonymous()));
    }

    public function testStaticExport(): void
    {
        $this->folder('guides');
        $this->page('index', "# Home\n\nWelcome [install](guides/install)");
        $this->page('guides/install', "# Install\n\nRun \$x^2\$ ![s](_media/s.png)");
        $this->page('guides/draft', 'draft', static fn(Descriptor $d) => $d->status = 'draft');
        $this->page('guides/admin', 'secret', static fn(Descriptor $d) => $d->aclRead = Role::ADMIN);
        @mkdir($this->repo->mediaDir('guides'), 0777, true);
        file_put_contents($this->repo->mediaDir('guides') . '/s.png', 'png');
        $acl = new Acl($this->repo, Role::PUBLIC, Role::EDITOR);
        $anon = User::anonymous();
        $exp = new StaticSiteExporter($this->repo, new MarkdownRenderer(), dirname(__DIR__) . '/public/assets', 'Docs',
            static fn(string $p) => $acl->canRead($anon, $p), static fn(string $f) => $acl->canReadFolder($anon, $f));
        $out = $this->tmp . '/static';
        $n = $exp->toDirectory($out, 'https://docs.example.com');
        $this->assertSame(2, $n);
        $this->assertFileExists($out . '/index.html');
        $this->assertFileExists($out . '/guides/install.html');
        $this->assertFileExists($out . '/guides/_media/s.png');
        $this->assertFileDoesNotExist($out . '/guides/draft.html');
        $this->assertFileDoesNotExist($out . '/guides/admin.html');
        $this->assertFileExists($out . '/_static/katex/katex.min.js');
        $html = (string)file_get_contents($out . '/guides/install.html');
        $this->assertStringContainsString('href="../_static/site.css"', $html);
        $this->assertStringContainsString('class="math-inline"', $html);
        $home = (string)file_get_contents($out . '/index.html');
        $this->assertStringContainsString('href="guides/install.html"', $home);
        $this->assertStringContainsString('guides/install.html', (string)file_get_contents($out . '/_static/search-index.js'));
    }

    public function testLinkReportWithImagesAndInvalidLinks(): void
    {
        $site = new Site('docs');
        $services = new SiteServices($this->tmp . '/data', []);
        $repo = $services->repo($site);
        $m = new FolderMeta();
        $m->title = 'Guides';
        $repo->createFolder('guides', $m);
        @mkdir($repo->mediaDir('guides'), 0777, true);
        file_put_contents($repo->mediaDir('guides') . '/ok.png', 'png');
        file_put_contents($repo->mediaDir('guides') . '/unused.png', 'png');
        $d = new Descriptor();
        $d->title = 'Install';
        $repo->save(new Page('guides/install', "![a](_media/ok.png) ![b](_media/gone.png) [x](_hidden/page) [y](CON)", $d));

        $ctx = new \Pdocu\Site\SiteContext(new \Pdocu\Site\SiteRegistry($this->tmp . '/sites.xml'), '');
        $ctx->set($site);
        $c = (new \ReflectionClass(\Pdocu\Controller\ContentAdminController::class))->newInstanceWithoutConstructor();
        foreach (['ctx' => $ctx, 'svc' => $services] as $prop => $value) {
            (new \ReflectionProperty($c, $prop))->setValue($c, $value);
        }
        $r = $c->linkReport();
        $this->assertSame(['_media/gone.png', '_hidden/page', 'CON'], array_column($r['broken'], 'url'));
        $this->assertSame(['unused.png'], array_column($r['unused'], 'file'));
        $this->assertTrue(\Pdocu\Controller\ContentAdminController::mediaFileExists($repo, 'guides/_media/ok.png'));
        $this->assertFalse(\Pdocu\Controller\ContentAdminController::mediaFileExists($repo, 'guides/_media/gone.png'));
    }

    public function testHealthCheck(): void
    {
        $r = (new HealthCheck(dirname(__DIR__), ['data_dir' => $this->tmp]))->run();
        $this->assertContains($r['status'], ['ok', 'warn']);
        $this->assertSame('ok', $r['checks'][0]['status'], 'data dir writable');
        $bad = (new HealthCheck(dirname(__DIR__), ['data_dir' => $this->tmp . '/missing']))->run();
        $this->assertSame('fail', $bad['status']);
    }
}
