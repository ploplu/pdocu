<?php
declare(strict_types=1);

namespace Pdocu\Lock;

use Pdocu\Content\PathGuard;
use Pdocu\Util\AtomicFile;

/**
 * Soft edit locks: one JSON file per page, expiring after $ttl seconds
 * unless the editor keeps renewing it.
 */
final class LockManager
{
    /** @var callable():int */
    private $clock;

    public function __construct(private readonly string $dir, private readonly int $ttl = 900, ?callable $clock = null)
    {
        AtomicFile::ensureDir($dir);
        $this->clock = $clock ?? static fn(): int => time();
    }

    private function file(string $path): string
    {
        return $this->dir . '/' . sha1(PathGuard::normalize($path)) . '.json';
    }

    /** @return array{path:string,user:string,since:int,expires:int}|null active lock, if any */
    public function get(string $path): ?array
    {
        $raw = AtomicFile::read($this->file($path));
        if ($raw === null) {
            return null;
        }
        $lock = json_decode($raw, true);
        if (!is_array($lock) || ($lock['expires'] ?? 0) < ($this->clock)()) {
            return null;
        }
        return $lock;
    }

    /**
     * Acquires or renews the lock for $user.
     * @return array{ok:bool,lock:array}
     */
    public function acquire(string $path, string $user): array
    {
        $now = ($this->clock)();
        $current = $this->get($path);
        if ($current !== null && $current['user'] !== $user) {
            return ['ok' => false, 'lock' => $current];
        }
        $lock = [
            'path' => PathGuard::normalize($path),
            'user' => $user,
            'since' => $current['since'] ?? $now,
            'expires' => $now + $this->ttl,
        ];
        AtomicFile::write($this->file($path), (string)json_encode($lock));
        return ['ok' => true, 'lock' => $lock];
    }

    public function release(string $path, string $user, bool $force = false): void
    {
        $current = $this->get($path);
        if ($current === null || $force || $current['user'] === $user) {
            @unlink($this->file($path));
        }
    }

    public function isLockedByOther(string $path, string $user): bool
    {
        $l = $this->get($path);
        return $l !== null && $l['user'] !== $user;
    }

    /** @return list<array> all active locks */
    public function all(): array
    {
        $out = [];
        $now = ($this->clock)();
        foreach (glob($this->dir . '/' . '*.json') ?: [] as $f) {
            $l = json_decode((string)file_get_contents($f), true);
            if (is_array($l) && ($l['expires'] ?? 0) >= $now) {
                $out[] = $l;
            } else {
                @unlink($f);
            }
        }
        return $out;
    }
}
