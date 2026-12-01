<?php
declare(strict_types=1);

namespace Pdocu\Render;

use Pdocu\Content\PathGuard;

final class WebLinkResolver implements LinkResolver
{
    public function __construct(
        private readonly string $basePath,
        private readonly ?Diagrams $diagrams = null,
        private readonly string $rootPath = '',
    ) {
    }

    /** PlantUML image URL (null = no PlantUML server configured: the source stays a code block). */
    public function diagramUrl(string $source): ?string
    {
        $id = $this->diagrams?->register($source);
        return $id === null ? null : $this->rootPath . '/diagram/' . $id . '.svg';
    }

    public function pageUrl(string $path, string $fragment = ''): string
    {
        $url = $path === '' ? $this->basePath . '/' : $this->basePath . '/p/' . $path;
        return $url . ($fragment !== '' ? '#' . $fragment : '');
    }

    public function mediaUrl(string $folder, string $file): string
    {
        return $this->basePath . '/media/' . PathGuard::join($folder, '_media', $file);
    }

    /**
     * A page's attachments with their URL and file type, for the templates.
     * @param list<array{file:string,name:string,size:int,by:string,at:string}> $list
     * @return list<array<string,mixed>>
     */
    public function attachments(string $folder, array $list): array
    {
        return array_map(fn(array $a) => $a + [
            'url' => $this->mediaUrl($folder, $a['file']),
            'ext' => strtolower(pathinfo($a['file'], PATHINFO_EXTENSION)),
        ], $list);
    }

    /** Prefix used in the editor for media of a folder, e.g. "/pdocu/media/guides/". */
    public function mediaPrefix(string $folder): string
    {
        return $this->basePath . '/media/' . ($folder === '' ? '' : $folder . '/');
    }
}
