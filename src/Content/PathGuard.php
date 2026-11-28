<?php
declare(strict_types=1);

namespace Pdocu\Content;

/**
 * Validates and normalizes logical content paths ("guides/install").
 *
 * Segments are restricted to lowercase [a-z0-9_-] so the same tree behaves
 * identically on case-insensitive NTFS and case-sensitive Linux filesystems.
 * Segments starting with "_" are reserved (e.g. "_media", "_folder.xml").
 */
final class PathGuard
{
    private const RESERVED = ['con', 'prn', 'aux', 'nul',
        'com1', 'com2', 'com3', 'com4', 'com5', 'com6', 'com7', 'com8', 'com9',
        'lpt1', 'lpt2', 'lpt3', 'lpt4', 'lpt5', 'lpt6', 'lpt7', 'lpt8', 'lpt9'];

    private const SEGMENT = '/^[a-z0-9][a-z0-9_-]{0,99}$/';
    private const MEDIA_FILE = '/^[a-z0-9][a-z0-9_-]{0,99}\.[a-z0-9]{1,10}$/';
    public const IMAGE_EXT = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'];
    /** never stored or served, whatever the configuration says (scripts, executables, active web content) */
    public const BLOCKED_EXT = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht',
        'asp', 'aspx', 'ashx', 'asmx', 'cshtml', 'jsp', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash',
        'exe', 'dll', 'com', 'bat', 'cmd', 'ps1', 'psm1', 'vbs', 'vbe', 'js', 'jse', 'mjs', 'wsf', 'wsh',
        'msi', 'msp', 'scr', 'cpl', 'hta', 'jar', 'lnk', 'reg', 'inf', 'app', 'apk',
        'html', 'htm', 'xhtml', 'shtml', 'svgz', 'config', 'htaccess'];

    /** @throws InvalidPathException */
    public static function normalize(string $path): string
    {
        if (str_contains($path, "\0")) {
            throw new InvalidPathException('Null byte in path');
        }
        $path = trim(str_replace('\\', '/', $path), '/');
        if ($path === '') {
            return '';
        }
        $segments = explode('/', $path);
        if (count($segments) > 20) {
            throw new InvalidPathException('Path too deep');
        }
        foreach ($segments as $s) {
            self::assertSegment($s);
        }
        return implode('/', $segments);
    }

    public static function isValid(string $path): bool
    {
        try {
            self::normalize($path);
            return true;
        } catch (InvalidPathException) {
            return false;
        }
    }

    /** @throws InvalidPathException */
    public static function assertSegment(string $s): void
    {
        if (!preg_match(self::SEGMENT, $s)) {
            throw new InvalidPathException("Invalid path segment: '$s'");
        }
        if (in_array($s, self::RESERVED, true)) {
            throw new InvalidPathException("Reserved name: '$s'");
        }
    }

    /** @throws InvalidPathException */
    public static function assertMediaFile(string $name): void
    {
        if (!preg_match(self::MEDIA_FILE, $name)) {
            throw new InvalidPathException("Invalid media file name: '$name'");
        }
        if (in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::BLOCKED_EXT, true)) {
            throw new InvalidPathException("Blocked file type: '$name'");
        }
        $base = strtolower(pathinfo($name, PATHINFO_FILENAME));
        if (in_array($base, self::RESERVED, true)) {
            throw new InvalidPathException("Reserved name: '$name'");
        }
    }

    public static function isImageFile(string $name): bool
    {
        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::IMAGE_EXT, true);
    }

    /** Turns any title into a valid segment ("Install Guide (v2)" → "install-guide-v2"). */
    public static function slugify(string $title): string
    {
        $s = $title;
        if (function_exists('transliterator_transliterate')) {
            $t = transliterator_transliterate('Any-Latin; Latin-ASCII', $s);
            if (is_string($t)) {
                $s = $t;
            }
        } else {
            $t = @iconv('UTF-8', 'ASCII//TRANSLIT', $s);
            if (is_string($t)) {
                $s = $t;
            }
        }
        $s = strtolower($s);
        $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
        $s = trim($s, '-_');
        $s = substr($s, 0, 80);
        $s = rtrim($s, '-');
        if ($s === '') {
            $s = 'page';
        }
        if (in_array($s, self::RESERVED, true)) {
            $s .= '-1';
        }
        return $s;
    }

    public static function parent(string $path): string
    {
        $pos = strrpos($path, '/');
        return $pos === false ? '' : substr($path, 0, $pos);
    }

    public static function basename(string $path): string
    {
        $pos = strrpos($path, '/');
        return $pos === false ? $path : substr($path, $pos + 1);
    }

    public static function join(string ...$parts): string
    {
        return implode('/', array_filter($parts, static fn($p) => $p !== ''));
    }

    /**
     * Resolves a relative reference (e.g. "../other", "./img.png") against a folder.
     * Returns null if the result escapes the root.
     */
    public static function resolveRelative(string $folder, string $ref): ?string
    {
        $stack = $folder === '' ? [] : explode('/', $folder);
        if (str_starts_with($ref, '/')) {
            $stack = [];
        }
        foreach (explode('/', $ref) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                if ($stack === []) {
                    return null;
                }
                array_pop($stack);
                continue;
            }
            $stack[] = $seg;
        }
        return implode('/', $stack);
    }
}
