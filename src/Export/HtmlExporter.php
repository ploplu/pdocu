<?php
declare(strict_types=1);

namespace Pdocu\Export;

use Pdocu\Content\Page;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\Render\MarkdownRenderer;
use ZipArchive;

final class HtmlExporter
{
    public function __construct(
        private readonly PageRepository $repo,
        private readonly MarkdownRenderer $renderer,
        private readonly ?\Pdocu\I18n\Translator $t = null,
    ) {
    }

    /** Single self-contained HTML file (images embedded). */
    public function page(Page $page, string $siteUrl): string
    {
        $links = new ExportLinkResolver($this->repo, $siteUrl, 'inline');
        $html = $this->renderer->render($page->markdownWithAttachments($this->t?->t('attachments') ?? 'Attachments'), $page->folder(), $links)['html'];
        return self::document($page->title(), self::header($page) . $html);
    }

    /**
     * ZIP of a folder: one HTML file per page, index.html per folder, media files.
     * @param callable(string):bool $canRead
     * @return string path of the temporary zip file
     */
    public function folderZip(string $folder, string $siteUrl, callable $canRead): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pdocu');
        $tmp = $tmp === false ? false : \Pdocu\Util\Paths::norm($tmp);
        $zip = new ZipArchive();
        if ($tmp === false || $zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot create zip');
        }
        $links = new ExportLinkResolver($this->repo, $siteUrl, 'zip', $folder);
        $this->addFolder($zip, $folder, $links, $canRead);
        $zip->close();
        return $tmp;
    }

    private function addFolder(ZipArchive $zip, string $folder, ExportLinkResolver $links, callable $canRead): void
    {
        $links->setCurrentFolder($folder);
        $body = '';
        $title = $this->repo->titleOf($folder);
        $index = $this->repo->load(PathGuard::join($folder, PageRepository::INDEX));
        if ($index !== null && $canRead($index->path)) {
            $body .= $this->renderer->render($index->markdownWithAttachments($this->t?->t('attachments') ?? 'Attachments'), $folder, $links)['html'];
        } else {
            $body .= '<h1>' . self::e($title) . '</h1>';
        }
        $items = '';
        foreach ($this->repo->children($folder) as $c) {
            if (!$canRead($c['path'])) {
                continue;
            }
            if ($c['type'] === 'folder') {
                $items .= '<li>📁 <a href="' . self::e(PathGuard::basename($c['path'])) . '/index.html">' . self::e($c['title']) . '</a></li>';
            } else {
                $items .= '<li>📄 <a href="' . self::e(PathGuard::basename($c['path'])) . '.html">' . self::e($c['title']) . '</a></li>';
            }
        }
        if ($items !== '') {
            $body .= '<hr><ul class="children">' . $items . '</ul>';
        }
        $zip->addFromString(PathGuard::join($folder, 'index.html'), self::document($title, $body));

        $media = $this->repo->mediaDir($folder);
        if (is_dir($media)) {
            foreach (scandir($media) ?: [] as $f) {
                if (is_file($media . '/' . $f)) {
                    $zip->addFile($media . '/' . $f, PathGuard::join($folder, PageRepository::MEDIA_DIR, $f));
                }
            }
        }

        foreach ($this->repo->children($folder) as $c) {
            if ($c['type'] === 'folder') {
                if (!$canRead($c['path'])) {
                    continue;
                }
                $this->addFolder($zip, $c['path'], $links, $canRead);
                $links->setCurrentFolder($folder);
            } elseif ($canRead($c['path']) && ($page = $this->repo->load($c['path']))) {
                $html = $this->renderer->render($page->markdownWithAttachments($this->t?->t('attachments') ?? 'Attachments'), $folder, $links)['html'];
                $zip->addFromString($c['path'] . '.html', self::document($page->title(), self::header($page) . $html));
            }
        }
    }

    public static function header(Page $page): string
    {
        $d = $page->descriptor;
        $meta = 'v' . $d->versionLabel() . ' (rev ' . $d->revision . ')';
        if ($d->modifiedAt !== '') {
            $meta .= ' · ' . self::e($d->modifiedBy) . ' · ' . self::e(substr($d->modifiedAt, 0, 10));
        }
        $tags = $d->tags ? ' · ' . implode(' ', array_map(static fn($t) => '<span class="tag">' . self::e($t) . '</span>', $d->tags)) : '';
        return '<div class="meta">' . $meta . $tags . '</div>';
    }

    public static function document(string $title, string $body): string
    {
        $css = 'body{font-family:"DejaVu Sans",Segoe UI,Helvetica,Arial,sans-serif;max-width:900px;margin:2em auto;padding:0 1em;line-height:1.5;color:#1f2328}'
            . 'img{max-width:100%}pre{background:#f6f8fa;padding:.8em;overflow:auto}code{background:#f6f8fa;padding:0 .2em}'
            . 'table{border-collapse:collapse}td,th{border:1px solid #ccc;padding:.3em .6em}blockquote{border-left:4px solid #ddd;margin:0;padding-left:1em;color:#555}'
            . '.meta{color:#666;font-size:.85em;margin-bottom:1em}.tag{background:#eef;padding:0 .4em;border-radius:3px}'
            . '.page-break{page-break-after:always}';
        return "<!DOCTYPE html>\n<html><head><meta charset=\"utf-8\"><title>" . self::e($title) . '</title><style>' . $css
            . '</style></head><body>' . $body . '</body></html>';
    }

    public static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
