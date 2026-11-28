<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Settings\Settings;
use Pdocu\Site\Site;
use Pdocu\Theme\ThemeRegistry;
use PHPUnit\Framework\TestCase;

final class ThemeTest extends TestCase
{
    use TempDirTrait;

    private function registry(): ThemeRegistry
    {
        $dir = $this->makeTmp() . '/themes';
        foreach (['default' => '{"name":"Modern"}', 'night' => '{"name":"Night","scheme":"dark","preview":["#000","bad",123]}',
                     'broken' => 'not json'] as $id => $json) {
            mkdir("$dir/$id/assets/fonts", 0777, true);
            file_put_contents("$dir/$id/theme.json", $json);
        }
        file_put_contents("$dir/night/theme.css", 'body{}');
        file_put_contents("$dir/night/assets/fonts/x.woff2", 'w');
        file_put_contents("$dir/night/assets/evil.php", '<?php');
        mkdir("$dir/Bad Name");
        file_put_contents("$dir/Bad Name/theme.json", '{}');
        mkdir("$dir/nojson");
        file_put_contents("$dir/secret.css", 'x');
        return new ThemeRegistry($dir);
    }

    public function testDiscovery(): void
    {
        $r = $this->registry();
        self::assertSame(['default', 'broken', 'night'], array_keys($r->all()), 'default first, invalid folders ignored');
        $night = $r->get('night');
        self::assertSame('Night', $night->label());
        self::assertSame('dark', $night->scheme);
        self::assertTrue($night->fixedScheme());
        self::assertSame(['#000'], $night->preview, 'only valid colours');
        self::assertTrue($night->hasCss());
        self::assertSame('broken', $r->get('broken')->label(), 'unreadable theme.json still usable');
        self::assertNull($r->get('../night'));
    }

    public function testResolve(): void
    {
        $r = $this->registry();
        $site = new Site('erp');
        self::assertSame('default', $r->resolve(null, '')->id);
        self::assertSame('night', $r->resolve(null, 'night')->id, 'global setting');
        self::assertSame('default', $r->resolve(null, 'missing')->id, 'unknown theme falls back');
        $site->theme = 'broken';
        self::assertSame('broken', $r->resolve($site, 'night')->id, 'site theme wins over global');
        self::assertSame('night', $r->resolve($site, 'default', 'night')->id, 'admin preview wins');
    }

    public function testAssetPaths(): void
    {
        $r = $this->registry();
        self::assertNotNull($r->assetPath('night', 'theme.css'));
        self::assertNotNull($r->assetPath('night', 'assets/fonts/x.woff2'));
        self::assertNull($r->assetPath('night', 'theme.json'), 'meta data not served');
        self::assertNull($r->assetPath('night', 'assets/evil.php'), 'only whitelisted types');
        self::assertNull($r->assetPath('night', '../secret.css'));
        self::assertNull($r->assetPath('night', 'assets/../../secret.css'));
        self::assertNull($r->assetPath('night', 'assets\\fonts\\x.woff2'));
        self::assertNull($r->assetPath('nope', 'theme.css'));
        self::assertNull($r->assetPath('default', 'theme.css'), 'missing file');
    }

    public function testCustomCssCannotBreakOut(): void
    {
        $css = Settings::cleanCss("body{color:red}\r\n</style><script>alert(1)</script>@import url(//evil.example/x.css);");
        self::assertStringNotContainsString('<', $css);
        self::assertStringNotContainsString('@import', $css);
        self::assertStringContainsString("body{color:red}\n", $css);
    }
}
