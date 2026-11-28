<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\App;
use Pdocu\Content\PageRepository;
use Pdocu\Site\Site;
use Pdocu\Util\Paths;
use PHPUnit\Framework\TestCase;

final class PathsTest extends TestCase
{
    use TempDirTrait;

    public function testNorm(): void
    {
        self::assertSame('D:/PHPStormProjects/pdocu/data/sites/lgs', Paths::norm('D:\\PHPStormProjects\\pdocu/data/sites/lgs'));
        self::assertSame('/srv/pdocu/data', Paths::norm('/srv/pdocu//data/'));
        self::assertSame('//fileserver/share/pdocu', Paths::norm('\\\\fileserver\\share\\pdocu\\'), 'UNC keeps its double slash');
        self::assertSame('D:/', Paths::norm('D:\\'));
        self::assertSame('/', Paths::norm('/'));
        self::assertSame('D:/data/sites/lgs', Paths::join('D:\\data\\', '\\sites', 'lgs/'));
    }

    public function testConfigAndRepositoryUseForwardSlashes(): void
    {
        $config = Paths::normConfig([
            'data_dir' => 'C:\\pdocu\\data',
            'roles_file' => 'C:\\pdocu\\config/roles.xml',
            'base_path' => '\\docs',                       // not a filesystem path: untouched
            'local_users' => ['users_file' => 'C:\\x\\u.json'],
        ]);
        self::assertSame('C:/pdocu/data', $config['data_dir']);
        self::assertSame('C:/pdocu/config/roles.xml', $config['roles_file']);
        self::assertSame('\\docs', $config['base_path']);
        self::assertSame('C:/x/u.json', $config['local_users']['users_file']);

        $real = App::loadConfig(dirname(__DIR__));
        self::assertStringNotContainsString('\\', $real['data_dir']);
        self::assertStringNotContainsString('\\', $real['roles_file']);

        $dir = $this->makeTmp();
        $repo = new PageRepository(str_replace('/', DIRECTORY_SEPARATOR, $dir) . DIRECTORY_SEPARATOR . 'content');
        self::assertStringNotContainsString('\\', $repo->root());
        self::assertStringNotContainsString('\\', $repo->fsPath('guides/install', '.md'));
        self::assertStringNotContainsString('\\', (new Site('lgs'))->dataDir($real['data_dir']));
    }
}
