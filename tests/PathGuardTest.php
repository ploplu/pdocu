<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Content\InvalidPathException;
use Pdocu\Content\PathGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PathGuardTest extends TestCase
{
    public function testNormalizesSeparators(): void
    {
        self::assertSame('guides/install', PathGuard::normalize('/guides\\install/'));
        self::assertSame('', PathGuard::normalize('/'));
    }

    public static function badPaths(): array
    {
        return [
            'traversal' => ['../etc/passwd'],
            'inner traversal' => ['guides/../../x'],
            'dot' => ['guides/./x'],
            'null byte' => ["guides/x\0.md"],
            'windows reserved' => ['guides/con'],
            'windows reserved 2' => ['LPT1'],
            'uppercase' => ['Guides'],
            'reserved underscore' => ['guides/_media'],
            'trailing dot' => ['guides/x.'],
            'space' => ['my page'],
            'drive' => ['c:/windows'],
            'empty segment' => ['a//b'],
        ];
    }

    #[DataProvider('badPaths')]
    public function testRejectsBadPaths(string $path): void
    {
        $this->expectException(InvalidPathException::class);
        PathGuard::normalize($path);
    }

    public function testSlugify(): void
    {
        self::assertSame('install-guide-v2', PathGuard::slugify('Install Guide (v2)'));
        self::assertSame('uber-uns', PathGuard::slugify('Über uns'));
        self::assertSame('con-1', PathGuard::slugify('CON'));
        self::assertSame('page', PathGuard::slugify('!!!'));
    }

    public function testResolveRelative(): void
    {
        self::assertSame('guides/other', PathGuard::resolveRelative('guides', 'other'));
        self::assertSame('index', PathGuard::resolveRelative('guides', '../index'));
        self::assertSame('a/b', PathGuard::resolveRelative('guides', '/a/b'));
        self::assertNull(PathGuard::resolveRelative('', '../x'));
    }

    public function testMediaFileNames(): void
    {
        PathGuard::assertMediaFile('shot-1a2b.png');
        $this->expectException(InvalidPathException::class);
        PathGuard::assertMediaFile('evil.php');
    }
}
