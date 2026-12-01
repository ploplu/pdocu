<?php
declare(strict_types=1);

namespace Pdocu\Content;

use Pdocu\History\HistoryStore;
use Pdocu\Review\ReviewStore;
use Pdocu\Search\SearchIndex;

/**
 * Renames / moves pages and folders and keeps the documentation consistent:
 *  - links in every page that point to the old place are rewritten (one new revision each),
 *  - the moved page's own relative links and images are adjusted to its new folder
 *    (images it uses are copied into the new folder's _media),
 *  - history, pending review and search index move along,
 *  - the old address redirects to the new one.
 */
final class PageMover
{
    public function __construct(
        private readonly PageRepository $repo,
        private readonly PageWriter $writer,
        private readonly HistoryStore $history,
        private readonly SearchIndex $search,
        private readonly Redirects $redirects,
        private readonly ?ReviewStore $review = null,
    ) {
    }

    /**
     * @return array{path:string,updated:list<string>} new path and the pages whose links changed
     */
    public function movePage(string $from, string $to, string $by): array
    {
        $from = PathGuard::normalize($from);
        $to = PathGuard::normalize($to);
        $this->checkTarget($from, $to);
        if (PathGuard::basename($from) === PageRepository::INDEX) {
            throw new InvalidPathException('index');
        }
        $page = $this->repo->load($from);
        if ($page === null) {
            throw new InvalidPathException('missing');
        }
        $oldFolder = PathGuard::parent($from);
        $newFolder = PathGuard::parent($to);

        // own links and images, relative to the new folder; images are copied along
        $mediaMap = $oldFolder !== $newFolder ? $this->copyMedia($page, $oldFolder, $newFolder) : [];
        $map = static fn(string $t, string $kind): ?string => $kind === 'media' ? ($mediaMap[$t] ?? null) : ($t === $from ? $to : null);
        $md = LinkRewriter::rewrite($page->markdown, $oldFolder, $newFolder, $map);

        $moved = new Page($to, $md, $page->descriptor);
        $this->repo->save($moved);
        $this->repo->deletePage($from);
        $this->history->rename($from, $to);
        $this->review?->rename($from, $to);
        $this->search->remove($from);
        if ($md !== $page->markdown) {
            $moved->descriptor->comment = 'Moved from /' . $from;
            $this->writer->commit($moved, $by);
        } else {
            $this->writer->index($moved);
        }
        $this->redirects->add($from, $to);

        $updated = $this->updateLinks(static fn(string $t, string $kind): ?string => $kind === 'page' && $t === $from ? $to : null,
            $by, 'Link to /' . $from . ' → /' . $to, [$to]);
        $this->updateTranslationRefs(static fn(string $p): ?string => $p === $from ? $to : null);
        return ['path' => $to, 'updated' => $updated];
    }

    /** @return array{path:string,updated:list<string>} */
    public function moveFolder(string $from, string $to, string $by): array
    {
        $from = PathGuard::normalize($from);
        $to = PathGuard::normalize($to);
        if ($from === '') {
            throw new InvalidPathException('root');
        }
        $this->checkTarget($from, $to);
        if (str_starts_with($to . '/', $from . '/')) {
            throw new InvalidPathException('inside');
        }
        $pages = $this->repo->allPagePaths($from);
        if (!@rename($this->repo->fsPath($from), $this->repo->fsPath($to))) {
            throw new InvalidPathException('The folder could not be moved (is a file open?)');
        }
        $this->history->rename($from, $to, true);
        $shift = static fn(string $p): ?string => $p === $from || str_starts_with($p, $from . '/') ? $to . substr($p, strlen($from)) : null;
        foreach ($pages as $p) {
            $this->search->remove($p);
            $this->review?->rename($p, (string)$shift($p));
        }
        $this->redirects->add($from, $to);

        // pages inside: their folder changed; pages outside: their targets moved
        $updated = [];
        foreach ($this->repo->allPagePaths() as $p) {
            $page = $this->repo->load($p);
            if ($page === null) {
                continue;
            }
            $inside = str_starts_with($p, $to . '/');           // includes the folder's index page
            $newFolder = PathGuard::parent($p);
            $oldFolder = $inside || $newFolder === $to ? $from . substr($newFolder, strlen($to)) : $newFolder;
            // targets are resolved against the old tree: everything below $from moved to $to
            $md = LinkRewriter::rewrite($page->markdown, $oldFolder, $newFolder,
                static fn(string $t): ?string => $shift($t));
            if ($md !== $page->markdown) {
                $page->markdown = $md;
                $page->descriptor->comment = 'Links: /' . $from . ' → /' . $to;
                $this->writer->commit($page, $by);
                $updated[] = $p;
            } elseif ($inside) {
                $this->writer->index($page);
            }
        }
        $this->updateTranslationRefs($shift);
        return ['path' => $to, 'updated' => $updated];
    }

    private function checkTarget(string $from, string $to): void
    {
        if ($to === '' || $to === $from) {
            throw new InvalidPathException('same');
        }
        if ($this->repo->pageExists($to) || $this->repo->folderExists($to)) {
            throw new InvalidPathException('exists');
        }
        if (!$this->repo->folderExists(PathGuard::parent($to))) {
            throw new InvalidPathException('parent');
        }
    }

    /**
     * Copies the images / files a page uses from its old folder's _media into the new one.
     * @return array<string,string> old media path → new media path
     */
    private function copyMedia(Page $page, string $oldFolder, string $newFolder): array
    {
        $map = [];
        $files = [];
        foreach (LinkRewriter::targets($page->markdown, $oldFolder) as $l) {
            if ($l['kind'] === 'media' && PathGuard::parent(PathGuard::parent($l['target'])) === $oldFolder) {
                $files[PathGuard::basename($l['target'])] = true;
            }
        }
        foreach ($page->descriptor->attachments as $a) {
            $files[$a['file']] = true;
        }
        $dstDir = $this->repo->mediaDir($newFolder);
        foreach (array_keys($files) as $file) {
            $src = $this->repo->mediaDir($oldFolder) . '/' . $file;
            if (!is_file($src)) {
                continue;
            }
            \Pdocu\Util\AtomicFile::ensureDir($dstDir);
            $name = $file;
            $n = 1;
            while (is_file($dstDir . '/' . $name) && md5_file($dstDir . '/' . $name) !== md5_file($src)) {
                $name = preg_replace('/(\.[a-z0-9]+)$/i', '-' . (++$n) . '$1', $file) ?? $file;
            }
            if (!is_file($dstDir . '/' . $name)) {
                copy($src, $dstDir . '/' . $name);
            }
            $map[PathGuard::join($oldFolder, PageRepository::MEDIA_DIR, $file)] = PathGuard::join($newFolder, PageRepository::MEDIA_DIR, $name);
            if ($name !== $file) {
                foreach ($page->descriptor->attachments as $i => $a) {
                    if ($a['file'] === $file) {
                        $page->descriptor->attachments[$i]['file'] = $name;
                    }
                }
            }
        }
        return $map;
    }

    /**
     * Translations keep pointing to their original after it moved (metadata only, no new revision).
     * @param callable(string):?string $shift old path → new path (null = unchanged)
     */
    private function updateTranslationRefs(callable $shift): void
    {
        foreach ($this->repo->allPagePaths() as $p) {
            $d = $this->repo->descriptor($p);
            if ($d->translationOf === '' || ($new = $shift($d->translationOf)) === null) {
                continue;
            }
            $d->translationOf = $new;
            \Pdocu\Util\AtomicFile::write($this->repo->fsPath($p, '.xml'), $d->toXml());
            if (($page = $this->repo->load($p)) !== null) {
                $this->writer->index($page);
            }
        }
    }

    /**
     * Rewrites links in all pages (except $skip) through $map.
     * @return list<string> pages that changed
     */
    public function updateLinks(callable $map, string $by, string $comment, array $skip = []): array
    {
        $updated = [];
        foreach ($this->repo->allPagePaths() as $p) {
            if (in_array($p, $skip, true)) {
                continue;
            }
            $page = $this->repo->load($p);
            if ($page === null) {
                continue;
            }
            $folder = PathGuard::parent($p);
            $md = LinkRewriter::rewrite($page->markdown, $folder, $folder, $map);
            if ($md !== $page->markdown) {
                $page->markdown = $md;
                $page->descriptor->comment = $comment;
                $this->writer->commit($page, $by);
                $updated[] = $p;
            }
        }
        return $updated;
    }
}
