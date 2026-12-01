<?php
declare(strict_types=1);

namespace Pdocu\Content;

use Pdocu\Util\AtomicFile;

/**
 * Old addresses of moved / renamed pages and folders (<site>/redirects.json), so bookmarks
 * and links from outside keep working. A folder entry also covers everything below it.
 */
final class Redirects
{
    private ?array $map = null;

    public function __construct(private readonly string $file)
    {
    }

    /** @return array<string,string> old path → new path */
    public function all(): array
    {
        if ($this->map === null) {
            $d = json_decode((string)AtomicFile::read($this->file), true);
            $this->map = is_array($d) ? array_filter($d, 'is_string') : [];
        }
        return $this->map;
    }

    public function add(string $from, string $to): void
    {
        if ($from === $to || $from === '') {
            return;
        }
        AtomicFile::update($this->file, function (?string $raw) use ($from, $to) {
            $d = $raw !== null ? json_decode($raw, true) : null;
            $d = is_array($d) ? $d : [];
            // earlier moves that pointed to the old place now point to the new one
            foreach ($d as $k => $v) {
                if ($v === $from) {
                    $d[$k] = $to;
                } elseif (is_string($v) && str_starts_with($v, $from . '/')) {
                    $d[$k] = $to . substr($v, strlen($from));
                }
            }
            $d[$from] = $to;
            unset($d[$to]);              // something new lives at the target now
            $this->map = $d;
            return (string)json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        });
    }

    public function remove(string $from): void
    {
        AtomicFile::update($this->file, function (?string $raw) use ($from) {
            $d = $raw !== null ? json_decode($raw, true) : null;
            $d = is_array($d) ? $d : [];
            unset($d[$from]);
            $this->map = $d;
            return (string)json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        });
    }

    /** New place of an old path (exact entry, else the nearest moved parent folder). */
    public function resolve(string $path): ?string
    {
        $map = $this->all();
        if (isset($map[$path])) {
            return $map[$path];
        }
        $p = $path;
        while (($p = PathGuard::parent($p)) !== '') {
            if (isset($map[$p])) {
                return $map[$p] . substr($path, strlen($p));
            }
        }
        return null;
    }
}
