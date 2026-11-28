<?php
declare(strict_types=1);

namespace Pdocu\Util;

use RuntimeException;

/**
 * Crash-safe file helpers that behave on both Windows (NTFS) and Linux.
 */
final class AtomicFile
{
    public static function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create directory: $dir");
        }
    }

    /** Write via temp file + rename so readers never see a half-written file. */
    public static function write(string $path, string $content): void
    {
        self::ensureDir(dirname($path));
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, $content, LOCK_EX) === false) {
            throw new RuntimeException("Cannot write file: $path");
        }
        if (!@rename($tmp, $path)) {
            // Windows may refuse to rename over a file held open by another process.
            @unlink($path);
            if (!@rename($tmp, $path)) {
                @unlink($tmp);
                throw new RuntimeException("Cannot replace file: $path");
            }
        }
    }

    public static function read(string $path): ?string
    {
        if (!is_file($path)) {
            return null;
        }
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }
        try {
            flock($fh, LOCK_SH);
            $data = stream_get_contents($fh);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }
        return $data === false ? null : $data;
    }

    /**
     * Exclusive read-modify-write on a file (used for the search index).
     * @param callable(?string):string $fn
     */
    public static function update(string $path, callable $fn): void
    {
        self::ensureDir(dirname($path));
        $lockFile = $path . '.lock';
        $lh = fopen($lockFile, 'c');
        if ($lh === false) {
            throw new RuntimeException("Cannot lock: $path");
        }
        try {
            flock($lh, LOCK_EX);
            $current = is_file($path) ? file_get_contents($path) : null;
            self::write($path, $fn($current === false ? null : $current));
            flock($lh, LOCK_UN);
        } finally {
            fclose($lh);
        }
    }

    public static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
