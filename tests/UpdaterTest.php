<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Update\GitHub;
use Pdocu\Update\UpdateException;
use Pdocu\Update\Updater;
use PHPUnit\Framework\TestCase;

final class UpdaterTest extends TestCase
{
    use TempDirTrait;

    private const A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private string $root;
    /** @var array<string,string> sha → zip bytes */
    private array $zips = [];
    private string $head = self::A;
    /** @var list<string> */
    private array $requests = [];
    /** @var list<string> */
    private array $commands = [];
    private bool $composerWorks = true;
    private ?array $release = null;
    /** @var array<int,string> asset id → bytes */
    private array $assets = [];

    /** Publishes a release with a package (program + vendor/) as asset 77. */
    private function publishPackage(string $tag, array $files, ?string $digest = null): void
    {
        $f = $this->tmp . "/pkg-$tag.zip";
        $z = new \ZipArchive();
        $z->open($f, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($files as $rel => $content) {
            $z->addFromString('pdocu-' . ltrim($tag, 'v') . '/' . $rel, $content);
        }
        $z->close();
        $bytes = (string)file_get_contents($f);
        $this->assets[77] = $bytes;
        $this->release = ['tag_name' => $tag, 'assets' => [
            ['id' => 5, 'name' => 'notes.txt', 'size' => 3, 'state' => 'uploaded'],
            ['id' => 77, 'name' => 'pdocu-' . ltrim($tag, 'v') . '.zip', 'size' => strlen($bytes), 'state' => 'uploaded',
                'digest' => 'sha256:' . ($digest ?? hash('sha256', $bytes))],
        ]];
    }

    protected function setUp(): void
    {
        $this->root = $this->makeTmp() . '/app';
        mkdir($this->root, 0777, true);
    }

    /** Version files as they are in the repository. */
    private function version(string $label, array $extra = [], array $without = []): array
    {
        $files = [
            'composer.json' => '{"name":"pdocu/pdocu"}',
            'composer.lock' => '{"lock":1}',
            'src/App.php' => "<?php // App $label",
            'public/index.php' => "<?php // index $label",
            'public/web.config' => "<configuration/> <!-- $label -->",
            'config/config.php' => "<?php return []; // $label",
            'templates/old.twig' => 'old',
        ];
        $files = $extra + $files;
        return array_diff_key($files, array_flip($without));
    }

    private function zip(array $files, string $sha): void
    {
        $f = $this->tmp . "/build-$sha.zip";
        $z = new \ZipArchive();
        $z->open($f, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $z->addEmptyDir('ploplu-pdocu-' . substr($sha, 0, 7));
        foreach ($files as $rel => $content) {
            $z->addFromString('ploplu-pdocu-' . substr($sha, 0, 7) . '/' . $rel, $content);
        }
        $z->close();
        $this->zips[$sha] = (string)file_get_contents($f);
    }

    private function updater(array $options = []): Updater
    {
        $transport = function (string $url, array $headers): array {
            $this->requests[] = $url;
            $path = substr($url, strlen('https://api.github.com/repos/ploplu/pdocu'));
            if (preg_match('~^/commits/(.+)$~', $path, $m)) {
                $sha = $m[1] === 'main' || str_starts_with($m[1], 'v') ? $this->head : $m[1];
                return [200, json_encode(['sha' => $sha, 'commit' => ['message' => "Version $sha\n\nbody",
                    'committer' => ['date' => '2026-11-28T10:00:00Z']]])];
            }
            if (preg_match('~^/compare/(\w+)\.\.\.(\w+)~', $path, $m)) {
                return [200, json_encode(['ahead_by' => 2, 'behind_by' => 0, 'commits' => [
                    ['sha' => 'c1', 'commit' => ['message' => "First\n", 'author' => ['name' => 'Dev'], 'committer' => ['date' => 'd1']]],
                    ['sha' => 'c2', 'commit' => ['message' => 'Second', 'author' => ['name' => 'Dev'], 'committer' => ['date' => 'd2']]],
                ]])];
            }
            if ($path === '/releases/latest' || preg_match('~^/releases/tags/~', $path)) {
                return $this->release !== null ? [200, json_encode($this->release)] : [404, '{"message":"Not Found"}'];
            }
            if ($path === '/commits/v2.0.0' || $path === '/commits/v3.0.0') {
                return [200, json_encode(['sha' => $this->head, 'commit' => ['message' => 'Release',
                    'committer' => ['date' => '2026-11-28T10:00:00Z']]])];
            }
            if (preg_match('~^/releases/assets/(\d+)$~', $path, $m) && isset($this->assets[(int)$m[1]])) {
                return [200, $this->assets[(int)$m[1]]];
            }
            if (preg_match('~^/contents/VERSION\?ref=(\w+)$~', $path, $m)) {
                return $m[1] === self::B ? [200, "2.0.0\n"] : [404, '{"message":"Not Found"}'];
            }
            if (preg_match('~^/zipball/(\w+)$~', $path, $m) && isset($this->zips[$m[1]])) {
                return [200, $this->zips[$m[1]]];
            }
            return [404, '{"message":"Not Found"}'];
        };
        $runner = function (string $cmd, string $cwd): array {
            $this->commands[] = $cmd;
            if (str_contains($cmd, '--version')) {
                return [$this->composerWorks ? 0 : 1, 'Composer version 2.8'];
            }
            if (str_contains($cmd, ' install ')) {
                @mkdir($this->root . '/vendor', 0777, true);
                file_put_contents($this->root . '/vendor/autoload.php', '<?php // installed');
                return [0, 'ok'];
            }
            return [1, 'unknown'];
        };
        return new Updater($this->root, $this->tmp . '/data/update', new GitHub('ploplu/pdocu', null, $transport),
            $options + ['ref' => 'main', 'composer' => 'composer', 'cache_dirs' => [$this->tmp . '/data/cache/twig']], $runner);
    }

    private function installVendor(): void
    {
        mkdir($this->root . '/vendor', 0777, true);
        file_put_contents($this->root . '/vendor/autoload.php', '<?php // existing');
    }

    private function put(string $rel, string $content): void
    {
        @mkdir(dirname($this->root . '/' . $rel), 0777, true);
        file_put_contents($this->root . '/' . $rel, $content);
    }

    public function testFirstUpdateKeepsLocalFilesAndData(): void
    {
        // an installation copied by hand: older program, adapted web.config, local config, content
        foreach ($this->version('old') as $rel => $c) {
            $this->put($rel, $c);
        }
        $this->put('public/web.config', '<configuration><!-- windows auth here --></configuration>');
        $this->put('config/config.local.php', '<?php return ["debug"=>true];');
        $this->put('data/sites/a/content/index.md', '# Mine');
        $this->installVendor();
        @mkdir($this->tmp . '/data/cache/twig', 0777, true);

        $this->zip($this->version('A', [
            'src/New.php' => '<?php // new',
            'data/web.config' => '<deny/>',
            'data/sites/a/content/index.md' => '# from repo',   // never written
            'vendor/autoload.php' => 'evil',                   // never written
            'config/config.local.php' => 'evil',
        ]), self::A);

        $r = $this->updater()->update();
        self::assertNull($r['from']);
        self::assertSame(self::A, $r['to']);
        self::assertContains('src/New.php', $r['added']);
        self::assertContains('src/App.php', $r['changed']);
        self::assertSame(['public/web.config'], $r['kept']);
        self::assertFalse($r['composer'], 'composer.lock unchanged, vendor present');

        self::assertSame('<?php // App A', file_get_contents($this->root . '/src/App.php'));
        self::assertSame('<deny/>', file_get_contents($this->root . '/data/web.config'));
        self::assertStringContainsString('windows auth', file_get_contents($this->root . '/public/web.config'));
        self::assertStringContainsString('<!-- A -->', file_get_contents($this->root . '/public/web.config.new'));
        self::assertSame('# Mine', file_get_contents($this->root . '/data/sites/a/content/index.md'));
        self::assertSame('<?php // existing', file_get_contents($this->root . '/vendor/autoload.php'));
        self::assertSame('<?php return ["debug"=>true];', file_get_contents($this->root . '/config/config.local.php'));
        self::assertDirectoryDoesNotExist($this->tmp . '/data/cache/twig', 'caches cleared');
        self::assertFileDoesNotExist($this->root . '/.maintenance');

        $u = $this->updater();
        self::assertSame(self::A, $u->installed()['sha']);
        self::assertSame('zip', $u->installed()['mode']);
        self::assertCount(1, $u->backups());

        // same version again: nothing downloaded
        $this->requests = [];
        self::assertTrue($u->update()['up_to_date']);
        self::assertSame([], array_filter($this->requests, fn($x) => str_contains($x, 'zipball')));
    }

    public function testUpdateDeletesRemovedFilesAndRollbackRestores(): void
    {
        $this->installVendor();
        $this->zip($this->version('A'), self::A);
        $this->updater()->update();
        self::assertFileExists($this->root . '/templates/old.twig');
        self::assertFileDoesNotExist($this->root . '/public/web.config.new', 'fresh install: nothing to keep');

        $this->head = self::B;
        $this->zip($this->version('B', ['templates/fresh/new.twig' => 'new'], ['templates/old.twig']), self::B);

        $dry = $this->updater()->update(dryRun: true);
        self::assertSame(['templates/old.twig'], $dry['deleted']);
        self::assertFileExists($this->root . '/templates/old.twig', 'dry run changes nothing');

        $r = $this->updater()->update();
        self::assertSame(self::A, $r['from']);
        self::assertSame(['templates/fresh/new.twig'], $r['added']);
        self::assertSame(['templates/old.twig'], $r['deleted']);
        self::assertContains('public/web.config', $r['changed'], 'unchanged locally → replaced');
        self::assertFileDoesNotExist($this->root . '/templates/old.twig');
        self::assertSame('<?php // App B', file_get_contents($this->root . '/src/App.php'));

        $check = $this->updater()->check();
        self::assertFalse($check['available']);

        $rb = $this->updater()->rollback();
        self::assertSame(self::A, $rb['sha']);
        self::assertSame('<?php // App A', file_get_contents($this->root . '/src/App.php'));
        self::assertSame('old', file_get_contents($this->root . '/templates/old.twig'));
        self::assertFileDoesNotExist($this->root . '/templates/fresh/new.twig');
        self::assertDirectoryDoesNotExist($this->root . '/templates/fresh', 'empty folder removed');
        self::assertSame(self::A, $this->updater()->installed()['sha']);
    }

    public function testComposerRunsWhenLockChangesAndMissingComposerStopsEarly(): void
    {
        $this->installVendor();
        $this->zip($this->version('A'), self::A);
        $this->updater()->update();

        $this->head = self::B;
        $this->zip($this->version('B', ['composer.lock' => '{"lock":2}']), self::B);

        $this->composerWorks = false;
        try {
            $this->updater()->update();
            self::fail('expected an exception');
        } catch (UpdateException $e) {
            self::assertStringContainsString('composer', $e->getMessage());
        }
        self::assertSame('<?php // App A', file_get_contents($this->root . '/src/App.php'), 'nothing written');
        self::assertCount(1, $this->updater()->backups());

        $this->composerWorks = true;
        $this->commands = [];
        $r = $this->updater()->update();
        self::assertTrue($r['composer']);
        self::assertSame('<?php // installed', file_get_contents($this->root . '/vendor/autoload.php'));
        self::assertNotEmpty(array_filter($this->commands, fn($c) => str_contains($c, 'install --no-dev')));
    }

    public function testCheckListsCommits(): void
    {
        $this->installVendor();
        $this->zip($this->version('A'), self::A);
        $u = $this->updater();
        $u->update();
        $this->head = self::B;
        $c = $u->check();
        self::assertTrue($c['available']);
        self::assertSame(2, $c['ahead']);
        self::assertSame(['Second', 'First'], array_column($c['commits'], 'message'), 'newest first');
        self::assertSame('2.0.0', $c['latest']['version'], 'VERSION of the newest commit');
        self::assertNull($c['installed']['version'], 'fixture A has no VERSION file');

        $this->zip($this->version('B', ['VERSION' => "v2.0.0\n"]), self::B);
        $r = $u->update();
        self::assertSame('2.0.0', $r['latest']['version']);
        self::assertSame('2.0.0', $u->installed()['version']);
        self::assertSame(self::B, $u->lastCheck()['latest']['sha']);
    }

    public function testRejectsForeignOrUnsafeArchives(): void
    {
        $this->installVendor();
        $this->zip(['README.md' => 'other project'], self::A);
        try {
            $this->updater()->update();
            self::fail('expected an exception');
        } catch (UpdateException $e) {
            self::assertStringContainsString('not a pdocu version', $e->getMessage());
        }
        $this->zip($this->version('A', ['../escape.php' => 'x']), self::A);
        $this->expectException(UpdateException::class);
        $this->updater()->update();
    }

    public function testGitCheckoutIsDetected(): void
    {
        mkdir($this->root . '/.git/refs/heads', 0777, true);
        file_put_contents($this->root . '/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->root . '/.git/packed-refs', "# pack-refs\n" . self::A . " refs/heads/main\n");
        $i = $this->updater()->installed();
        self::assertSame('git', $i['mode']);
        self::assertSame(self::A, $i['sha']);
        self::assertSame('main', $i['ref']);
        $this->expectException(UpdateException::class);
        $this->updater()->rollback();
    }

    public function testReleasePackageBringsVendorWithoutComposer(): void
    {
        // shared hosting: no Composer, vendor/ uploaded once by FTP
        $this->composerWorks = false;
        $this->installVendor();
        file_put_contents($this->root . '/vendor/old-lib.php', 'old');
        $this->head = self::A;
        $this->publishPackage('v2.0.0', $this->version('A', [
            'VERSION' => '2.0.0',
            'composer.lock' => '{"lock":2}',                 // changed — the package has the matching vendor/
            'vendor/autoload.php' => '<?php // package autoload',
            'vendor/lib/a.php' => 'a1',
            'vendor/lib/gone.php' => 'gone',
        ]));
        $u = $this->updater(['ref' => 'release']);
        $c = $u->check();
        self::assertSame('v2.0.0', $c['latest']['ref']);
        self::assertSame('pdocu-2.0.0.zip', $c['latest']['package']['name']);

        $r = $u->update();
        self::assertSame('package', $r['source']);
        self::assertFalse($r['composer'], 'vendor/ comes with the package');
        self::assertSame([], array_filter($this->commands, fn($x) => str_contains($x, 'install')));
        self::assertSame('<?php // package autoload', file_get_contents($this->root . '/vendor/autoload.php'));
        self::assertSame('a1', file_get_contents($this->root . '/vendor/lib/a.php'));
        self::assertSame('old', file_get_contents($this->root . '/vendor/old-lib.php'), 'unknown files stay');
        self::assertSame('2.0.0', $u->installed()['version']);

        // next release drops a library file: it is deleted, the rest updated
        $this->head = self::B;
        $this->publishPackage('v3.0.0', $this->version('B', [
            'VERSION' => '3.0.0',
            'vendor/autoload.php' => '<?php // package autoload 3',
            'vendor/lib/a.php' => 'a2',
        ]));
        $r = $u->update();
        self::assertContains('vendor/lib/gone.php', $r['deleted']);
        self::assertContains('vendor/lib/a.php', $r['changed']);
        self::assertFileDoesNotExist($this->root . '/vendor/lib/gone.php');

        // rollback restores vendor/ from the backup, still without Composer
        $rb = $u->rollback();
        self::assertSame(self::A, $rb['sha']);
        self::assertSame('a1', file_get_contents($this->root . '/vendor/lib/a.php'));
        self::assertSame('gone', file_get_contents($this->root . '/vendor/lib/gone.php'));
        self::assertFalse($rb['composer']);
    }

    public function testPackageDigestAndRequiredPackage(): void
    {
        $this->installVendor();
        $this->publishPackage('v2.0.0', $this->version('A', ['vendor/autoload.php' => 'x']), str_repeat('0', 64));
        try {
            $this->updater(['ref' => 'release'])->update();
            self::fail('expected an exception');
        } catch (UpdateException $e) {
            self::assertStringContainsString('SHA-256', $e->getMessage());
        }
        self::assertSame('<?php // existing', file_get_contents($this->root . '/vendor/autoload.php'));

        // source = package, but the branch has no release package
        $this->zip($this->version('A'), self::A);
        $this->expectExceptionMessage('no release package');
        $this->updater(['ref' => 'main', 'source' => 'package'])->update();
    }

    public function testWebStatus(): void
    {
        $s = $this->updater(['web' => true])->webStatus();
        self::assertTrue($s['enabled']);
        self::assertSame([], $s['problems']);
        self::assertFalse($this->updater()->webStatus()['enabled'], 'off by default');
        mkdir($this->root . '/.git');
        self::assertNotEmpty($this->updater(['web' => true])->webStatus()['problems']);
    }

    public function testPrivateRepositoryHint(): void
    {
        $gh = new GitHub('ploplu/pdocu', null, fn() => [404, '{"message":"Not Found"}']);
        $this->expectExceptionMessage('PDOCU_GITHUB_TOKEN');
        $gh->resolve('main');
    }
}
