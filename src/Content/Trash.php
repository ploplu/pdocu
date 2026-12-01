<?php
declare(strict_types=1);

namespace Pdocu\Content;

use Pdocu\Util\AtomicFile;

/**
 * Recycle bin of a site: deleted pages and folders are moved to
 *   <site>/trash/<id>/item.md + item.xml     (a page)
 *   <site>/trash/<id>/item/                  (a folder with everything in it)
 *   <site>/trash/<id>/info.json              (path, title, type, who, when)
 * and can be restored by an admin. The page history is never deleted.
 */
final class Trash
{
    public function __construct(private readonly string $dir)
    {
    }

    private function newId(): string
    {
        return gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
    }

    private static function validId(string $id): bool
    {
        return (bool)preg_match('/^\d{8}-\d{6}-[0-9a-f]{6}$/', $id);
    }

    /** Moves a page into the bin. */
    public function putPage(PageRepository $repo, string $path, string $by): string
    {
        $id = $this->newId();
        $dest = $this->dir . '/' . $id;
        AtomicFile::ensureDir($dest);
        $title = $repo->titleOf($path);
        foreach (['.md', '.xml'] as $ext) {
            $src = $repo->fsPath($path, $ext);
            if (is_file($src) && !@rename($src, $dest . '/item' . $ext)) {
                copy($src, $dest . '/item' . $ext);
                @unlink($src);
            }
        }
        $this->writeInfo($id, ['type' => 'page', 'path' => $path, 'title' => $title, 'by' => $by]);
        return $id;
    }

    /** Moves a folder (with all its pages, sub folders and media) into the bin. */
    public function putFolder(PageRepository $repo, string $path, string $by): string
    {
        if ($path === '') {
            throw new InvalidPathException('The root folder cannot be deleted');
        }
        $id = $this->newId();
        $dest = $this->dir . '/' . $id;
        AtomicFile::ensureDir($dest);
        $title = $repo->titleOf($path);
        $pages = $repo->allPagePaths($path);
        if (!@rename($repo->fsPath($path), $dest . '/item')) {
            throw new InvalidPathException('The folder could not be moved (is a file open?)');
        }
        $this->writeInfo($id, ['type' => 'folder', 'path' => $path, 'title' => $title, 'by' => $by, 'pages' => count($pages)]);
        return $id;
    }

    private function writeInfo(string $id, array $info): void
    {
        $info['at'] = gmdate('Y-m-d\TH:i:s\Z');
        AtomicFile::write($this->dir . '/' . $id . '/info.json', (string)json_encode($info, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @return list<array{id:string,type:string,path:string,title:string,by:string,at:string,pages:int}> newest first */
    public function all(): array
    {
        $out = [];
        foreach (is_dir($this->dir) ? (scandir($this->dir) ?: []) : [] as $id) {
            if (self::validId($id) && ($i = $this->get($id)) !== null) {
                $out[] = $i;
            }
        }
        usort($out, static fn($a, $b) => strcmp($b['id'], $a['id']));
        return $out;
    }

    public function get(string $id): ?array
    {
        if (!self::validId($id)) {
            return null;
        }
        $j = json_decode((string)AtomicFile::read($this->dir . '/' . $id . '/info.json'), true);
        if (!is_array($j)) {
            return null;
        }
        return [
            'id' => $id,
            'type' => ($j['type'] ?? '') === 'folder' ? 'folder' : 'page',
            'path' => (string)($j['path'] ?? ''),
            'title' => (string)($j['title'] ?? ''),
            'by' => (string)($j['by'] ?? ''),
            'at' => (string)($j['at'] ?? ''),
            'pages' => (int)($j['pages'] ?? 1),
        ];
    }

    /** The page text of a deleted page (preview). */
    public function pageMarkdown(string $id): ?string
    {
        return self::validId($id) ? AtomicFile::read($this->dir . '/' . $id . '/item.md') : null;
    }

    /**
     * Puts an item back at its old place (or at $to).
     * @return list<string> restored page paths (for the search index)
     */
    public function restore(string $id, PageRepository $repo, ?string $to = null): array
    {
        $item = $this->get($id);
        if ($item === null) {
            throw new InvalidPathException('Not in the recycle bin');
        }
        $path = PathGuard::normalize($to ?? $item['path']);
        if ($path === '' || $repo->pageExists($path) || $repo->folderExists($path)) {
            throw new InvalidPathException('exists');
        }
        if (!$repo->folderExists(PathGuard::parent($path))) {
            throw new InvalidPathException('parent');
        }
        $src = $this->dir . '/' . $id;
        if ($item['type'] === 'folder') {
            if (!@rename($src . '/item', $repo->fsPath($path))) {
                throw new InvalidPathException('The folder could not be moved back');
            }
            $paths = $repo->allPagePaths($path);
        } else {
            foreach (['.md', '.xml'] as $ext) {
                if (is_file($src . '/item' . $ext)) {
                    rename($src . '/item' . $ext, $repo->fsPath($path, $ext));
                }
            }
            $paths = [$path];
        }
        AtomicFile::removeTree($src);
        return $paths;
    }

    public function purge(string $id): void
    {
        if (self::validId($id) && is_dir($this->dir . '/' . $id)) {
            AtomicFile::removeTree($this->dir . '/' . $id);
        }
    }

    /** Empties items older than $days days. @return int removed items */
    public function purgeOlderThan(int $days): int
    {
        $limit = gmdate('Ymd-His', time() - $days * 86400);
        $n = 0;
        foreach ($this->all() as $i) {
            if (strcmp($i['id'], $limit) < 0) {
                $this->purge($i['id']);
                $n++;
            }
        }
        return $n;
    }
}
