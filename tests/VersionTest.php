<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Version;
use PHPUnit\Framework\TestCase;

final class VersionTest extends TestCase
{
    use TempDirTrait;

    protected function setUp(): void
    {
        Version::reset();
    }

    public function testParse(): void
    {
        self::assertSame('1.2.0', Version::parse("1.2.0\n"));
        self::assertSame('1.2.0', Version::parse("\xEF\xBB\xBFv1.2.0\r\nnotes"));
        self::assertSame('2.0.0-beta.1', Version::parse('2.0.0-beta.1'));
        self::assertSame('1.3', Version::parse('1.3'));
        self::assertNull(Version::parse('<script>'));
        self::assertNull(Version::parse(''));
    }

    public function testNumberAndCommit(): void
    {
        $root = $this->makeTmp();
        self::assertSame('dev', Version::number($root), 'no VERSION file');
        Version::reset();
        file_put_contents($root . '/VERSION', "1.4.2\n");
        self::assertSame('1.4.2', Version::number($root));

        // installed by the updater: commit from data/update/state.json
        mkdir($root . '/data/update', 0777, true);
        file_put_contents($root . '/data/update/state.json', json_encode(['sha' => str_repeat('c', 40)]));
        self::assertSame(str_repeat('c', 40), Version::commit($root . '/data', $root));

        // git checkout wins
        Version::reset();
        mkdir($root . '/.git/refs/heads', 0777, true);
        file_put_contents($root . '/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($root . '/.git/refs/heads/main', str_repeat('d', 40) . "\n");
        self::assertSame(str_repeat('d', 40), Version::commit($root . '/data', $root));
        self::assertSame([str_repeat('d', 40), 'main'], Version::gitHead($root));
    }

    public function testRepositoryHasValidVersion(): void
    {
        self::assertNotNull(Version::parse((string)file_get_contents(dirname(__DIR__) . '/VERSION')));
    }
}
