<?php
declare(strict_types=1);

namespace Pdocu\Content;

use Pdocu\Util\AtomicFile;
use Pdocu\Util\Paths;

/**
 * Flat-file storage: folders are folders, every page is "name.md" + "name.xml".
 * A folder may contain "index.md" (its landing page), "_folder.xml" (metadata)
 * and "_media/" (images used by pages in that folder).
 */
final class PageRepository
{
    public const FOLDER_META = '_folder.xml';
    public const MEDIA_DIR = '_media';
    public const INDEX = 'index';

    private string $root;

    public function __construct(string $contentDir)
    {
        AtomicFile::ensureDir($contentDir);
        $this->root = rtrim(Paths::real($contentDir) ?? Paths::norm($contentDir), '/');
    }

    public function root(): string
    {
        return $this->root;
    }

    /** Absolute filesystem path for a (normalized) logical path. */
    public function fsPath(string $path, string $suffix = ''): string
    {
        $path = PathGuard::normalize($path);
        $rel = $path === '' ? '' : '/' . $path;
        return $this->root . $rel . $suffix;
    }

    public function pageExists(string $path): bool
    {
        return $path !== '' && is_file($this->fsPath($path, '.md'));
    }

    public function folderExists(string $path): bool
    {
        return is_dir($this->fsPath($path));
    }

    public function load(string $path): ?Page
    {
        if (!$this->pageExists($path)) {
            return null;
        }
        $md = AtomicFile::read($this->fsPath($path, '.md')) ?? '';
        return new Page(PathGuard::normalize($path), $md, $this->descriptor($path));
    }

    public function descriptor(string $path): Descriptor
    {
        $xml = AtomicFile::read($this->fsPath($path, '.xml'));
        return $xml === null ? new Descriptor() : Descriptor::fromXml($xml);
    }

    public function save(Page $page): void
    {
        if ($page->path === '' ) {
            throw new InvalidPathException('Cannot save a page at the root path');
        }
        $parent = PathGuard::parent($page->path);
        if (!$this->folderExists($parent)) {
            throw new InvalidPathException("Parent folder does not exist: '$parent'");
        }
        if (PathGuard::basename($page->path) !== self::INDEX && $this->folderExists($page->path)) {
            throw new InvalidPathException('A folder with this name already exists');
        }
        // Normalize line endings so diffs are identical on Windows and Linux.
        $md = str_replace(["\r\n", "\r"], "\n", $page->markdown);
        AtomicFile::write($this->fsPath($page->path, '.xml'), $page->descriptor->toXml());
        AtomicFile::write($this->fsPath($page->path, '.md'), $md);
    }

    public function deletePage(string $path): void
    {
        @unlink($this->fsPath($path, '.md'));
        @unlink($this->fsPath($path, '.xml'));
    }

    public function folderMeta(string $path): FolderMeta
    {
        $xml = AtomicFile::read($this->fsPath($path) . '/' . self::FOLDER_META);
        return $xml === null ? new FolderMeta() : FolderMeta::fromXml($xml);
    }

    public function saveFolderMeta(string $path, FolderMeta $meta): void
    {
        AtomicFile::write($this->fsPath($path) . '/' . self::FOLDER_META, $meta->toXml());
    }

    public function createFolder(string $path, FolderMeta $meta): void
    {
        $path = PathGuard::normalize($path);
        if ($path === '' || $this->folderExists($path)) {
            throw new InvalidPathException('Folder already exists');
        }
        if ($this->pageExists($path)) {
            throw new InvalidPathException('A page with this name already exists');
        }
        if (!$this->folderExists(PathGuard::parent($path))) {
            throw new InvalidPathException('Parent folder does not exist');
        }
        AtomicFile::ensureDir($this->fsPath($path));
        $this->saveFolderMeta($path, $meta);
    }

    /** Folder is "empty" if it holds no pages (other than index) and no sub folders. */
    public function folderIsEmpty(string $path): bool
    {
        foreach ($this->children($path) as $c) {
            return false;
        }
        return true;
    }

    public function deleteFolder(string $path): void
    {
        if ($path === '' || !$this->folderIsEmpty($path)) {
            throw new InvalidPathException('Folder is not empty');
        }
        AtomicFile::removeTree($this->fsPath($path));
    }

    /**
     * Direct children of a folder, sorted (folders first, then by order/title).
     * @return list<array{type:string,path:string,name:string,title:string,order:int,status:string}>
     */
    public function children(string $folder): array
    {
        $dir = $this->fsPath($folder);
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || $entry[0] === '_' || $entry[0] === '.') {
                continue;
            }
            $full = $dir . '/' . $entry;
            if (is_dir($full)) {
                if (!PathGuard::isValid($entry)) {
                    continue;
                }
                $p = PathGuard::join($folder, $entry);
                $meta = $this->folderMeta($p);
                $out[] = ['type' => 'folder', 'path' => $p, 'name' => $entry,
                    'title' => $meta->title !== '' ? $meta->title : $entry,
                    'order' => $meta->order, 'status' => 'published'];
            } elseif (str_ends_with($entry, '.md')) {
                $name = substr($entry, 0, -3);
                if ($name === self::INDEX || !PathGuard::isValid($name)) {
                    continue;
                }
                $p = PathGuard::join($folder, $name);
                $d = $this->descriptor($p);
                $out[] = ['type' => 'page', 'path' => $p, 'name' => $name,
                    'title' => $d->title !== '' ? $d->title : $name,
                    'order' => $d->order, 'status' => $d->status];
            }
        }
        usort($out, static fn($a, $b) => [$a['type'] === 'folder' ? 0 : 1, $a['order'], mb_strtolower($a['title'])]
            <=> [$b['type'] === 'folder' ? 0 : 1, $b['order'], mb_strtolower($b['title'])]);
        return $out;
    }

    /** @return list<string> every page path, including folder index pages */
    public function allPagePaths(string $folder = ''): array
    {
        $paths = [];
        if ($this->pageExists(PathGuard::join($folder, self::INDEX))) {
            $paths[] = PathGuard::join($folder, self::INDEX);
        }
        foreach ($this->children($folder) as $c) {
            if ($c['type'] === 'folder') {
                array_push($paths, ...$this->allPagePaths($c['path']));
            } else {
                $paths[] = $c['path'];
            }
        }
        return $paths;
    }

    public function mediaDir(string $folder): string
    {
        return $this->fsPath($folder) . '/' . self::MEDIA_DIR;
    }

    /** Human title for a folder or page path (used for breadcrumbs). */
    public function titleOf(string $path): string
    {
        if ($path === '') {
            $meta = $this->folderMeta('');
            return $meta->title !== '' ? $meta->title : 'Home';
        }
        if ($this->folderExists($path)) {
            $meta = $this->folderMeta($path);
            return $meta->title !== '' ? $meta->title : PathGuard::basename($path);
        }
        $d = $this->descriptor($path);
        return $d->title !== '' ? $d->title : PathGuard::basename($path);
    }
}
