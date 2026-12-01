<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Auth\LocalUserStore;
use Pdocu\Auth\Role;
use Pdocu\Content\PageRepository;
use Pdocu\Import\TypemillImporter;
use PHPUnit\Framework\TestCase;

final class TypemillImportTest extends TestCase
{
    use TempDirTrait;

    private string $tm;

    private function put(string $rel, string $content): void
    {
        $f = $this->tm . '/' . $rel;
        @mkdir(dirname($f), 0777, true);
        file_put_contents($f, $content);
    }

    private function fixture(): void
    {
        $this->tm = $this->makeTmp() . '/typemill';
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $this->put('content/index.md', "# Welcome\n\nStart with the [setup guide](/getting-started/setup).\n\n[TOC]\n");
        $this->put('content/index.yaml', "meta:\n  title: Home of the docs\n  navtitle: Home\n");
        $this->put('content/01-Getting Started/index.md', "# Getting started\n\nIntro.\n");
        $this->put('content/01-Getting Started/02-setup.md',
            "# Setup\n\n![Screen](media/live/screen-shot.png){.center width=300}\n\n" .
            "! Remember to back up first.\n\n" .
            "## Details {#details}\n\nSee [the FAQ](https://old.example.com/faq#q1) and [PDF](media/files/manual.pdf).\n\n" .
            "[Price list](/media/files/Price%20List%202024.xlsx){.tm-download file-xlsx} and [tool](media/files/tool.exe).\n\n" .
            "[:youtube id=\"abc\" :]\n\n```\n! not a notice ![x](media/live/none.png)\n```\n");
        $this->put('content/01-Getting Started/02-setup.yaml',
            "meta:\n  title: Setup the software\n  author: Jane Doe\n  created: '2023-05-01'\n  time: 14-30-00\n");
        $this->put('content/01-Getting Started/01-requirements.md', "# Requirements\n\nPHP. See the [manual](media/files/manual.pdf).\n");
        $this->put('content/02-faq.md', "# FAQ\n\nBack to [home](/) and [setup](/getting-started/setup).\n");
        $this->put('content/03-later.txt', json_encode(['# Coming soon', 'Draft text.']));
        $this->put('media/live/screen-shot.png', $png);
        $this->put('media/files/manual.pdf', "%PDF-1.4\n");
        $this->put('media/files/Price List 2024.xlsx', "PK\x03\x04 fake office file");
        $this->put('media/files/tool.exe', "MZ\x90\x00 program");
        $this->put('settings/settings.yaml', "title: Old Docs\nauthor: Admin\nlanguage: de\n");
        $this->put('settings/users/Bob.yaml', "username: Bob\nuserrole: administrator\nemail: bob@example.com\npassword: '" . password_hash('Bob-Secret-1', PASSWORD_BCRYPT) . "'\n");
        $this->put('settings/users/eve.yaml', "username: eve\nuserrole: member\npassword: 'plain'\n");
    }

    public function testImport(): void
    {
        $this->fixture();
        $repo = new PageRepository($this->tmp . '/site/content');
        $report = (new TypemillImporter($this->tm, $repo, ['base_urls' => ['https://old.example.com']]))->run();

        self::assertSame(6, $report->pages);
        self::assertSame(1, $report->drafts);
        self::assertSame(1, $report->media);

        $home = $repo->load('index');
        self::assertSame('Home', $home->title(), 'navtitle wins');
        self::assertStringNotContainsString('# Welcome', $home->markdown, 'title heading removed');
        self::assertStringNotContainsString('[TOC]', $home->markdown);
        self::assertStringContainsString('(/getting-started/setup)', $home->markdown);

        self::assertTrue($repo->folderExists('getting-started'));
        self::assertSame('Getting started', $repo->folderMeta('getting-started')->title);

        $setup = $repo->load('getting-started/setup');
        self::assertSame('Setup the software', $setup->title());
        self::assertSame('Jane Doe', $setup->descriptor->createdBy);
        self::assertSame('2023-05-01T14:30:00Z', $setup->descriptor->createdAt);
        $md = $setup->markdown;
        self::assertStringContainsString('![Screen](_media/screen-shot.png)', $md);
        self::assertFileExists($repo->mediaDir('getting-started') . '/screen-shot.png');
        self::assertStringContainsString('> Remember to back up first.', $md);
        self::assertStringContainsString("## Details\n", $md);
        self::assertStringContainsString('[the FAQ](/faq#q1)', $md, 'base URL links become internal');
        // linked files become attachments of the page; refused types keep pointing at the old site
        self::assertStringContainsString('[PDF](_media/manual.pdf)', $md);
        self::assertStringContainsString('[Price list](_media/price-list-2024.xlsx)', $md);
        self::assertStringContainsString('(https://old.example.com/media/files/tool.exe)', $md);
        self::assertSame(['manual.pdf', 'price-list-2024.xlsx'], array_column($setup->descriptor->attachments, 'file'));
        self::assertSame('Price List 2024.xlsx', $setup->descriptor->attachments[1]['name'], 'original file name shown');
        self::assertSame('Jane Doe', $setup->descriptor->attachments[0]['by']);
        self::assertFileExists($repo->mediaDir('getting-started') . '/price-list-2024.xlsx');
        self::assertFileDoesNotExist($repo->mediaDir('getting-started') . '/tool.exe');
        // the same file linked from a second page in the folder: one copy, listed on both pages
        $req = $repo->load('getting-started/requirements');
        self::assertSame(['manual.pdf'], array_column($req->descriptor->attachments, 'file'));
        self::assertSame(2, $report->attachments);
        self::assertSame(1, $report->unsupportedFiles);
        self::assertStringNotContainsString('[:youtube', $md);
        self::assertStringContainsString("! not a notice ![x](media/live/none.png)", $md, 'code blocks untouched');

        // order follows the Typemill prefixes
        $names = array_column($repo->children('getting-started'), 'name');
        self::assertSame(['requirements', 'setup'], array_values(array_filter($names, fn($n) => $n !== 'index')));
        $root = array_column($repo->children(''), 'name');
        self::assertSame(['getting-started', 'faq', 'later'], array_values(array_filter($root, fn($n) => $n !== 'index')));

        $draft = $repo->load('later');
        self::assertSame('draft', $draft->descriptor->status);
        self::assertSame('Coming soon', $draft->title());

        // second run keeps existing pages
        $again = (new TypemillImporter($this->tm, $repo))->run();
        self::assertSame(0, $again->pages);
        self::assertCount(6, $again->skipped);
    }

    public function testDryRunAndTarget(): void
    {
        $this->fixture();
        $repo = new PageRepository($this->tmp . '/site/content');
        $r = (new TypemillImporter($this->tm, $repo, ['dry_run' => true]))->run();
        self::assertSame(6, $r->pages);
        self::assertSame([], $repo->allPagePaths(), 'dry run writes nothing');
        self::assertSame(2, $r->attachments, 'attachments are counted');
        self::assertDirectoryDoesNotExist($repo->mediaDir('getting-started'), 'but not written');

        $off = (new TypemillImporter($this->tm, new PageRepository($this->tmp . '/off/content'), ['attachments' => false]))->run();
        self::assertSame(0, $off->attachments);
        self::assertSame(4, $off->unsupportedFiles, 'switched off: every link (manual.pdf twice) is kept and reported');

        (new TypemillImporter($this->tm, $repo, ['target' => 'legacy']))->run();
        self::assertTrue($repo->pageExists('legacy/getting-started/setup'));
        self::assertStringContainsString('(/legacy/getting-started/setup)', $repo->load('legacy/index')->markdown);
    }

    public function testUsers(): void
    {
        $this->fixture();
        $store = new LocalUserStore($this->tmp . '/auth/users.json');
        $res = TypemillImporter::importUsers($this->tm, $store);
        self::assertCount(2, $res['created']);
        $bob = $store->get('bob');
        self::assertSame('', $bob->role, 'no installation-wide role');
        self::assertSame(Role::ADMIN, $res['roles']['bob'], 'site role for the site mapping');
        self::assertNotNull($store->verify('bob', 'Bob-Secret-1'), 'Typemill password still works');
        $eve = $store->get('eve');
        self::assertSame(Role::READER, $res['roles']['eve']);
        self::assertTrue($eve->mustChange, 'unusable hash → new password needed');
    }
}
