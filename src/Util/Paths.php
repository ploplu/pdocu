<?php
declare(strict_types=1);

namespace Pdocu\Util;

/**
 * One spelling for filesystem paths on every platform: forward slashes only.
 * PHP on Windows accepts "/" everywhere, so "D:/sites/pdocu/data/sites/lgs" works on IIS and
 * "/srv/pdocu/data/sites/lgs" on Linux, and paths never end up mixed like "D:\pdocu/data".
 * UNC shares keep their leading double slash ("//server/share/pdocu").
 */
final class Paths
{
    public static function norm(string $path): string
    {
        if ($path === '') {
            return '';
        }
        $p = str_replace('\\', '/', $path);
        $unc = str_starts_with($p, '//');
        $p = (string)preg_replace('#/{2,}#', '/', $p);
        if ($unc) {
            $p = '/' . $p;
        }
        // keep "/" and "D:/" as they are, strip the trailing slash elsewhere
        if (strlen($p) > 1 && str_ends_with($p, '/') && !preg_match('#^[A-Za-z]:/$#', $p) && $p !== '//') {
            $p = rtrim($p, '/');
        }
        return $p;
    }

    /** Joins segments with "/" (later segments are relative). */
    public static function join(string $base, string ...$parts): string
    {
        $p = self::norm($base);
        foreach ($parts as $part) {
            $part = trim(str_replace('\\', '/', $part), '/');
            if ($part !== '') {
                $p = ($p === '' ? '' : rtrim($p, '/') . '/') . $part;
            }
        }
        return $p;
    }

    /** realpath() with forward slashes; null if the path does not exist. */
    public static function real(string $path): ?string
    {
        $r = realpath($path);
        return $r === false ? null : self::norm($r);
    }

    /**
     * Normalizes every "*_dir" / "*_file" value of a config array (recursively),
     * so paths from config.php (__DIR__) and config.local.php share one spelling.
     *
     * @param array<mixed> $config
     * @return array<mixed>
     */
    public static function normConfig(array $config): array
    {
        foreach ($config as $k => $v) {
            if (is_array($v)) {
                $config[$k] = self::normConfig($v);
            } elseif (is_string($k) && is_string($v) && preg_match('/(^|_)(dir|file)$/', $k)) {
                $config[$k] = self::norm($v);
            }
        }
        return $config;
    }
}
