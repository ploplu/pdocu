<?php
declare(strict_types=1);

namespace Pdocu\Content;

/**
 * Which pages use the files of a folder's _media/: images and links in the Markdown text
 * (also from pages in other folders, e.g. "../guides/_media/x.png") and listed attachments.
 * Used by the image gallery of the editor.
 */
final class MediaUsage
{
    public const IMAGE_EXT = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'];

    public function __construct(private readonly PageRepository $repo)
    {
    }

    /**
     * Images in the folder's _media/, newest first.
     * @return list<array{file:string,size:int,mtime:int,width:int,height:int}>
     */
    public function images(string $folder): array
    {
        $dir = $this->repo->mediaDir($folder);
        $out = [];
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $f) {
            $abs = $dir . '/' . $f;
            if ($f[0] === '.' || !is_file($abs) || !in_array(strtolower(pathinfo($f, PATHINFO_EXTENSION)), self::IMAGE_EXT, true)) {
                continue;
            }
            $size = @getimagesize($abs) ?: [0, 0];
            $out[] = ['file' => $f, 'size' => (int)filesize($abs), 'mtime' => (int)filemtime($abs),
                'width' => (int)$size[0], 'height' => (int)$size[1]];
        }
        usort($out, static fn($a, $b) => [$b['mtime'], $a['file']] <=> [$a['mtime'], $b['file']]);
        return $out;
    }

    /**
     * Pages that use files of the folder's _media/.
     * @return array<string,list<string>> file name => page paths
     */
    public function usage(string $folder): array
    {
        $prefix = ($folder === '' ? '' : $folder . '/') . PageRepository::MEDIA_DIR . '/';
        $out = [];
        foreach ($this->repo->allPagePaths() as $p) {
            $page = $this->repo->load($p);
            if ($page === null) {
                continue;
            }
            $pageFolder = PathGuard::parent($p);
            $files = [];
            if ($pageFolder === $folder) {
                foreach ($page->descriptor->attachments as $a) {
                    $files[$a['file']] = true;
                }
            }
            foreach (LinkRewriter::targets($page->markdown, $pageFolder) as $l) {
                if ($l['kind'] === 'media' && str_starts_with($l['target'], $prefix)) {
                    $files[substr($l['target'], strlen($prefix))] = true;
                }
            }
            foreach (array_keys($files) as $f) {
                $out[(string)$f][] = $p;
            }
        }
        return $out;
    }
}
