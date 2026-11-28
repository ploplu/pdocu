<?php
declare(strict_types=1);

namespace Pdocu\Export;

use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\Render\LinkResolver;

/**
 * Link resolution for exports.
 *  mode "inline": media embedded as data: URIs (single HTML file)
 *  mode "zip":    media and pages as relative files inside the exported folder
 *  mode "file":   media as file:// URLs (PDF rendering)
 * Links to pages outside the exported scope point to the live site.
 */
final class ExportLinkResolver implements LinkResolver
{
    public function __construct(
        private readonly PageRepository $repo,
        private readonly string $siteUrl,
        private readonly string $mode,
        private readonly ?string $scope = null,      // exported root folder (zip)
        private string $currentFolder = '',          // folder of the page being rendered (zip)
    ) {
    }

    public function setCurrentFolder(string $folder): void
    {
        $this->currentFolder = $folder;
    }

    private function inScope(string $path): bool
    {
        return $this->scope !== null && ($this->scope === '' || $path === $this->scope || str_starts_with($path, $this->scope . '/'));
    }

    public function pageUrl(string $path, string $fragment = ''): string
    {
        $frag = $fragment !== '' ? '#' . $fragment : '';
        if ($this->mode === 'zip' && $this->inScope($path)) {
            $target = $this->repo->folderExists($path) ? PathGuard::join($path, 'index.html') : $path . '.html';
            return self::relative($this->currentFolder, $target) . $frag;
        }
        return rtrim($this->siteUrl, '/') . ($path === '' ? '/' : '/p/' . $path) . $frag;
    }

    public function mediaUrl(string $folder, string $file): string
    {
        $abs = $this->repo->mediaDir($folder) . '/' . $file;
        if ($this->mode === 'zip' && $this->inScope($folder === '' ? '' : $folder)) {
            return self::relative($this->currentFolder, PathGuard::join($folder, PageRepository::MEDIA_DIR, $file));
        }
        if (!PathGuard::isImageFile($file)) {
            // attachments are not embedded (size) and file:// links mean nothing to readers: link to the site
            return rtrim($this->siteUrl, '/') . '/media/' . PathGuard::join($folder, PageRepository::MEDIA_DIR, $file);
        }
        if ($this->mode === 'file') {
            return 'file:///' . ltrim(str_replace('\\', '/', $abs), '/');
        }
        if (is_file($abs)) {
            return 'data:' . \Pdocu\Content\MediaStore::mimeFor($file) . ';base64,' . base64_encode((string)file_get_contents($abs));
        }
        return '';
    }

    /** Relative URL from a folder to a file path (both relative to content root). */
    public static function relative(string $fromFolder, string $toFile): string
    {
        $from = $fromFolder === '' ? [] : explode('/', $fromFolder);
        $to = explode('/', $toFile);
        while ($from !== [] && count($to) > 1 && $from[0] === $to[0]) {
            array_shift($from);
            array_shift($to);
        }
        return str_repeat('../', count($from)) . implode('/', $to);
    }
}
