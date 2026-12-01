<?php
declare(strict_types=1);

namespace Pdocu\Import;

use Pdocu\Content\Descriptor;
use Pdocu\Content\FolderMeta;
use Pdocu\Content\MediaStore;
use Pdocu\Content\Page;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PageWriter;
use Pdocu\Content\PathGuard;

/**
 * Where imported content goes: creates folders, stores images / attachments in the
 * folder's _media and writes pages as new revisions (existing pages are skipped unless
 * "overwrite" is set). Shared by the Word, PDF, Confluence and DokuWiki importers.
 */
final class ImportTarget
{
    public readonly ImportReport $report;

    public function __construct(
        public readonly PageRepository $repo,
        private readonly PageWriter $writer,
        private readonly ?MediaStore $media,
        public readonly string $root,
        private readonly string $author,
        private readonly bool $overwrite = false,
        private readonly bool $dryRun = false,
    ) {
        $this->report = new ImportReport();
    }

    public function folder(string $path, string $title = ''): void
    {
        if ($path === '' || $this->repo->folderExists($path)) {
            return;
        }
        $this->folder(PathGuard::parent($path));
        if ($this->repo->pageExists($path)) {
            $this->report->warn('A page already uses the folder name /' . $path);
            return;
        }
        if (!$this->dryRun) {
            $m = new FolderMeta();
            $m->title = $title !== '' ? $title : ucfirst(str_replace(['-', '_'], ' ', PathGuard::basename($path)));
            $this->repo->createFolder($path, $m);
        }
        $this->report->folders++;
    }

    /**
     * Path below $folder for a name, unique within this import (adds -2, -3 …). The same source
     * gives the same path again, so a second import finds (and skips) its pages.
     */
    public function freePath(string $folder, string $name, array &$taken, bool $asFolder = false): string
    {
        $base = substr(PathGuard::slugify($name) ?: 'page', 0, 80);
        if ($base === PageRepository::INDEX) {
            $base = 'index-page';
        }
        $p = PathGuard::join($folder, $base);
        $n = 1;
        while (isset($taken[$p]) || ($asFolder ? $this->repo->pageExists($p) : $this->repo->folderExists($p))) {
            $p = PathGuard::join($folder, $base . '-' . (++$n));
        }
        $taken[$p] = true;
        return $p;
    }

    /** Stores image bytes in the folder's _media; returns the Markdown reference "_media/x.png" or null. */
    public function image(string $folder, string $name, string $data): ?string
    {
        if ($this->media === null) {
            return null;
        }
        try {
            if ($this->dryRun) {
                return '_media/' . (PathGuard::slugify(pathinfo($name, PATHINFO_FILENAME)) ?: 'image') . '.png';
            }
            $this->folder($folder);
            $file = $this->media->storeImageData($folder, $name, $data);
            $this->report->media++;
            return PageRepository::MEDIA_DIR . '/' . $file;
        } catch (\Throwable $e) {
            $this->report->warn($name . ': ' . $e->getMessage());
            return null;
        }
    }

    /** Stores any file as attachment; returns ['file' => …, 'name' => …, 'size' => …] or null. */
    public function attachment(string $folder, string $name, string $data): ?array
    {
        if ($this->media === null || !$this->media->attachmentsEnabled()) {
            return null;
        }
        try {
            $this->folder($folder);
            $a = $this->media->storeAttachmentData($folder, $name, $data, null, !$this->dryRun);
            $this->report->attachments++;
            return $a;
        } catch (\Throwable $e) {
            $this->report->warn($name . ': ' . $e->getMessage());
            $this->report->unsupportedFiles++;
            return null;
        }
    }

    /**
     * @param list<array{file:string,name:string,size:int}> $attachments
     * @return bool written
     */
    public function page(string $path, string $title, string $markdown, array $tags = [], array $attachments = []): bool
    {
        if ($this->repo->pageExists($path) && !$this->overwrite) {
            $this->report->skipped[] = $path;
            return false;
        }
        $this->folder(PathGuard::parent($path));
        $existing = $this->repo->load($path);
        $d = $existing?->descriptor ?? new Descriptor();
        $d->title = mb_substr($title, 0, 200);
        if ($tags !== []) {
            $d->setTags($tags);
        }
        $d->comment = 'Import';
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $have = array_column($d->attachments, 'file');
        foreach ($attachments as $a) {
            if (in_array($a['file'], $have, true)) {
                continue;
            }
            $d->attachments[] = ['file' => $a['file'], 'name' => $a['name'], 'size' => (int)$a['size'], 'by' => $this->author, 'at' => $now];
        }
        if (!$this->dryRun) {
            $this->writer->commit(new Page($path, rtrim($markdown) . "\n", $d), $this->author);
        }
        $this->report->pages++;
        return true;
    }
}
