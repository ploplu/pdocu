<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Content\Descriptor;
use Pdocu\Settings\SecuritySettings;
use Pdocu\Stats\ContributionLog;
use PHPUnit\Framework\TestCase;

/** Contribution statistics, minor edits and the global session settings. */
final class StatsSessionTest extends TestCase
{
    use TempDirTrait;

    public function testContributionSummaryPerUser(): void
    {
        $log = new ContributionLog($this->makeTmp() . '/contrib');
        $log->record('create', 'anna', 'a', '2026-11-20');
        $log->record('edit', 'anna', 'a', '2026-11-28');
        $log->record('minor', 'anna', 'a', '2026-12-01');
        $log->record('edit', 'bob', 'b', '2026-12-02');
        $log->record('delete', 'bob', 'b', '2026-12-03');
        $log->record('revert', 'bob', 'a', '2026-12-03');
        $log->record('revert', 'bob', 'a', '2026-12-03');
        $log->record('bogus', 'bob', 'a', '2026-12-03');   // ignored
        $log->record('edit', '', 'a', '2026-12-03');       // ignored

        $all = $log->summary(0, '2026-12-03');
        $this->assertSame(['bob', 'anna'], array_map('strval', array_keys($all['users'])));
        $this->assertSame(['create' => 0, 'edit' => 1, 'minor' => 0, 'delete' => 1, 'revert' => 2, 'total' => 4], $all['users']['bob']);
        $this->assertSame(['create' => 1, 'edit' => 1, 'minor' => 1, 'delete' => 0, 'revert' => 0, 'total' => 3], $all['users']['anna']);
        $this->assertSame(7, $all['totals']['total']);
        $this->assertSame(['a' => 5, 'b' => 2], $all['pages']);

        // last 7 days: 2026-11-27 … 2026-12-03
        $week = $log->summary(7, '2026-12-03');
        $this->assertSame(0, $week['users']['anna']['create']);
        $this->assertSame(2, $week['users']['anna']['total']);
        $this->assertSame('minor', ContributionLog::kindOf(false, true));
        $this->assertSame('create', ContributionLog::kindOf(true, true));
    }

    public function testMinorEditFlagRoundTrip(): void
    {
        $d = new Descriptor();
        $d->title = 'T';
        $d->comment = 'typo';
        $d->minorEdit = true;
        $back = Descriptor::fromXml($d->toXml());
        $this->assertTrue($back->minorEdit);
        $this->assertSame('typo', $back->comment);
        $d->minorEdit = false;
        $this->assertFalse(Descriptor::fromXml($d->toXml())->minorEdit);
    }

    public function testSessionSettings(): void
    {
        $file = $this->makeTmp() . '/security.json';
        $s = new SecuritySettings($file);
        $s->save(['session.idle' => 3600, 'session.absolute' => 604800, 'session.persistent' => true]);
        $s->set('session.signed_out_before', 1700000000);
        $c = SecuritySettings::apply(['session' => ['idle_timeout' => 28800]], $file, null);
        $this->assertSame(['idle_timeout' => 3600, 'absolute_timeout' => 604800, 'persistent' => true, 'signed_out_before' => 1700000000], $c['session']);
        // a later form save keeps the sign-out time
        (new SecuritySettings($file))->save(['session.persistent' => false]);
        $c = SecuritySettings::apply([], $file, null);
        $this->assertFalse($c['session']['persistent']);
        $this->assertSame(1700000000, $c['session']['signed_out_before']);
    }
    public function testMediaUsageOfAFolder(): void
    {
        $repo = new \Pdocu\Content\PageRepository($this->makeTmp() . '/content');
        $m = new \Pdocu\Content\FolderMeta();
        $repo->createFolder('guides', $m);
        $repo->createFolder('other', $m);
        \Pdocu\Util\AtomicFile::ensureDir($repo->mediaDir('guides'));
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        foreach (['a.png', 'b.png', 'c.png'] as $f) {
            file_put_contents($repo->mediaDir('guides') . '/' . $f, $png);
        }
        file_put_contents($repo->mediaDir('guides') . '/notes.pdf', '%PDF');
        $d = new Descriptor();
        $d->title = 'Install';
        $d->attachments = [['file' => 'c.png', 'name' => 'c', 'size' => 3, 'by' => 'x', 'at' => '']];
        $repo->save(new \Pdocu\Content\Page('guides/install', "![x](_media/a.png)", $d));
        $repo->save(new \Pdocu\Content\Page('other/page', "![y](../guides/_media/a.png) ![z](../guides/_media/b.png)", new Descriptor()));

        $mu = new \Pdocu\Content\MediaUsage($repo);
        $files = array_column($mu->images('guides'), 'file');   // images only, no PDF
        sort($files);
        $this->assertSame(['a.png', 'b.png', 'c.png'], $files);
        $this->assertSame(1, $mu->images('guides')[0]['width']);
        $u = $mu->usage('guides');
        ksort($u);
        $this->assertSame(['a.png' => ['guides/install', 'other/page'], 'b.png' => ['other/page'], 'c.png' => ['guides/install']],
            array_map(static function ($l) { sort($l); return $l; }, $u));
    }
}
