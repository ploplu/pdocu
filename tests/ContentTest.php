<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Content\Descriptor;
use Pdocu\Content\FolderMeta;
use Pdocu\Content\InvalidPathException;
use Pdocu\Content\Page;
use Pdocu\Content\PageRepository;
use PHPUnit\Framework\TestCase;

final class ContentTest extends TestCase
{
    use TempDirTrait;

    public function testDescriptorRoundTrip(): void
    {
        $d = new Descriptor();
        $d->title = 'Install <guide> & "more"';
        $d->setTags('Setup, Windows Server; setup');
        $d->major = 2;
        $d->minor = 3;
        $d->revision = 7;
        $d->status = 'draft';
        $d->createdBy = 'CORP\\jdoe';
        $d->createdAt = '2026-11-24T10:00:00Z';
        $d->comment = 'ünïcödé';
        $d->aclRead = 'reader';

        $back = Descriptor::fromXml($d->toXml());
        self::assertSame($d->title, $back->title);
        self::assertSame(['setup', 'windows-server'], $back->tags);
        self::assertSame([2, 3, 7], [$back->major, $back->minor, $back->revision]);
        self::assertSame('draft', $back->status);
        self::assertSame('CORP\\jdoe', $back->createdBy);
        self::assertSame('ünïcödé', $back->comment);
        self::assertSame('reader', $back->aclRead);
        self::assertNull($back->aclEdit);
        self::assertSame('2.3', $back->versionLabel());
    }

    public function testInvalidXmlGivesDefaults(): void
    {
        $d = Descriptor::fromXml('<not xml');
        self::assertSame('', $d->title);
        self::assertSame('published', $d->status);
    }

    public function testRepositoryTree(): void
    {
        $repo = new PageRepository($this->makeTmp());
        $meta = new FolderMeta();
        $meta->title = 'Guides';
        $repo->createFolder('guides', $meta);

        $d = new Descriptor();
        $d->title = 'Zeta';
        $repo->save(new Page('guides/zeta', "a\r\nb", $d));
        $d2 = new Descriptor();
        $d2->title = 'Alpha';
        $repo->save(new Page('guides/alpha', 'x', $d2));
        $repo->save(new Page('guides/index', 'intro', new Descriptor()));

        $children = $repo->children('guides');
        self::assertSame(['Alpha', 'Zeta'], array_column($children, 'title'));
        self::assertSame("a\nb", $repo->load('guides/zeta')->markdown, 'line endings normalized');
        self::assertSame(['guides/index', 'guides/alpha', 'guides/zeta'], $repo->allPagePaths());
        self::assertFalse($repo->folderIsEmpty('guides'));
        self::assertSame('Guides', $repo->titleOf('guides'));
    }

    public function testPageAndFolderNameClash(): void
    {
        $repo = new PageRepository($this->makeTmp());
        $repo->createFolder('docs', new FolderMeta());
        $this->expectException(InvalidPathException::class);
        $repo->save(new Page('docs', 'x', new Descriptor()));
    }
}
