<?php
declare(strict_types=1);

namespace Pdocu\Auth;

use Pdocu\Util\AtomicFile;

/**
 * Favorites and recently viewed pages of signed-in users, across all sites:
 *   data/auth/lists/<sha1 of the identity>.json  {favorites: [...], recent: [...]}
 * One small file per person, so a page view only rewrites that person's file.
 */
final class UserLists
{
    public const MAX_FAVORITES = 100;
    public const MAX_RECENT = 12;

    public function __construct(private readonly string $dir)
    {
    }

    private function file(User $user): ?string
    {
        $key = UserPreferences::key($user);
        return $key === null ? null : $this->dir . '/' . sha1($key) . '.json';
    }

    /** @return array{favorites:list<array>,recent:list<array>} */
    private function load(User $user): array
    {
        $f = $this->file($user);
        $j = $f !== null ? json_decode((string)AtomicFile::read($f), true) : null;
        $j = is_array($j) ? $j : [];
        return [
            'favorites' => array_values(array_filter((array)($j['favorites'] ?? []), 'is_array')),
            'recent' => array_values(array_filter((array)($j['recent'] ?? []), 'is_array')),
        ];
    }

    private function change(User $user, callable $fn): void
    {
        $f = $this->file($user);
        if ($f === null) {
            return;
        }
        AtomicFile::ensureDir($this->dir);
        AtomicFile::update($f, static function (?string $raw) use ($fn) {
            $j = $raw !== null ? json_decode($raw, true) : null;
            $j = is_array($j) ? $j : [];
            $j['favorites'] = array_values(array_filter((array)($j['favorites'] ?? []), 'is_array'));
            $j['recent'] = array_values(array_filter((array)($j['recent'] ?? []), 'is_array'));
            $j = $fn($j);
            return (string)json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
    }

    /** @return list<array{site:string,path:string,title:string,at:string}> newest first */
    public function favorites(User $user): array
    {
        return $this->load($user)['favorites'];
    }

    /** @return list<array{site:string,path:string,title:string,at:string}> newest first */
    public function recent(User $user): array
    {
        return $this->load($user)['recent'];
    }

    public function isFavorite(User $user, string $site, string $path): bool
    {
        foreach ($this->favorites($user) as $f) {
            if (($f['site'] ?? '') === $site && ($f['path'] ?? '') === $path) {
                return true;
            }
        }
        return false;
    }

    /** @return bool true = is a favorite now */
    public function toggleFavorite(User $user, string $site, string $path, string $title): bool
    {
        $now = !$this->isFavorite($user, $site, $path);
        $this->change($user, static function (array $j) use ($site, $path, $title, $now) {
            $j['favorites'] = array_values(array_filter($j['favorites'],
                static fn($f) => !(($f['site'] ?? '') === $site && ($f['path'] ?? '') === $path)));
            if ($now) {
                array_unshift($j['favorites'], ['site' => $site, 'path' => $path, 'title' => mb_substr($title, 0, 200), 'at' => gmdate('Y-m-d\TH:i:s\Z')]);
                $j['favorites'] = array_slice($j['favorites'], 0, self::MAX_FAVORITES);
            }
            return $j;
        });
        return $now;
    }

    public function visit(User $user, string $site, string $path, string $title): void
    {
        $recent = $this->recent($user);
        // already on top: nothing to write
        if (isset($recent[0]) && ($recent[0]['site'] ?? '') === $site && ($recent[0]['path'] ?? '') === $path && ($recent[0]['title'] ?? '') === $title) {
            return;
        }
        $this->change($user, static function (array $j) use ($site, $path, $title) {
            $j['recent'] = array_values(array_filter($j['recent'],
                static fn($f) => !(($f['site'] ?? '') === $site && ($f['path'] ?? '') === $path)));
            array_unshift($j['recent'], ['site' => $site, 'path' => $path, 'title' => mb_substr($title, 0, 200), 'at' => gmdate('Y-m-d\TH:i:s\Z')]);
            $j['recent'] = array_slice($j['recent'], 0, self::MAX_RECENT);
            // keep the titles of favorites current
            foreach ($j['favorites'] as &$f) {
                if (($f['site'] ?? '') === $site && ($f['path'] ?? '') === $path) {
                    $f['title'] = mb_substr($title, 0, 200);
                }
            }
            unset($f);
            return $j;
        });
    }

    /** Removes a page from both lists (it no longer exists). */
    public function forget(User $user, string $site, string $path): void
    {
        $this->change($user, static function (array $j) use ($site, $path) {
            foreach (['favorites', 'recent'] as $k) {
                $j[$k] = array_values(array_filter($j[$k], static fn($f) => !(($f['site'] ?? '') === $site && ($f['path'] ?? '') === $path)));
            }
            return $j;
        });
    }
}
