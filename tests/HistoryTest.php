<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Content\Descriptor;
use Pdocu\History\Diff;
use Pdocu\History\HistoryStore;
use PHPUnit\Framework\TestCase;

final class HistoryTest extends TestCase
{
    use TempDirTrait;

    public function testRecordListGet(): void
    {
        $h = new HistoryStore($this->makeTmp());
        $d = new Descriptor();
        $d->revision = 1;
        $id1 = $h->record('guides/install', 'v1', $d);
        $d->revision = 2;
        $id2 = $h->record('guides/install', 'v2', $d);

        $list = $h->list('guides/install');
        self::assertCount(2, $list);
        self::assertSame($id2, $list[0]['id'], 'newest first');
        self::assertSame(2, $list[0]['descriptor']->revision);

        [$md, $desc] = $h->get('guides/install', $id1);
        self::assertSame('v1', $md);
        self::assertSame(1, $desc->revision);

        self::assertNull($h->get('guides/install', '../../etc'));
        self::assertSame(['guides/install'], $h->allPaths());
    }

    public function testDiff(): void
    {
        $ops = Diff::lines("a\nb\nc\nd", "a\nB\nc\nd\ne");
        self::assertSame(['=', '+', '-', '=', '=', '+'], array_column($ops, 'op'));
        self::assertSame(['added' => 2, 'removed' => 1], Diff::stats($ops));
    }

    public function testDiffIdenticalAndEmpty(): void
    {
        self::assertSame(['added' => 0, 'removed' => 0], Diff::stats(Diff::lines("x\ny", "x\ny")));
        self::assertSame(['added' => 2, 'removed' => 0], Diff::stats(Diff::lines('', "x\ny")));
    }

    public function testContextCollapsing(): void
    {
        $old = implode("\n", range(1, 30));
        $new = str_replace("\n15\n", "\nfifteen\n", $old);
        $ctx = Diff::withContext(Diff::lines($old, $new), 2);
        self::assertSame('…', $ctx[0]['op']);
        self::assertSame(12, $ctx[0]['count']);
        self::assertSame('…', end($ctx)['op']);
    }
}
