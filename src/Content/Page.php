<?php
declare(strict_types=1);

namespace Pdocu\Content;

final class Page
{
    public function __construct(
        public readonly string $path,
        public string $markdown,
        public Descriptor $descriptor,
    ) {
    }

    /** Folder that holds the page file (and its _media directory). */
    public function folder(): string
    {
        return PathGuard::parent($this->path);
    }

    /**
     * The page text plus a list of its attachments (for exports). The links stay relative
     * ("_media/…"), so each export resolves them its own way (ZIP copy, live site link).
     */
    public function markdownWithAttachments(string $heading = 'Attachments'): string
    {
        if ($this->descriptor->attachments === []) {
            return $this->markdown;
        }
        $md = rtrim($this->markdown) . "

## " . $heading . "

";
        foreach ($this->descriptor->attachments as $a) {
            $label = str_replace(['\\', '[', ']', '*', '_', '`'], ['', '(', ')', '\\*', '\\_', ''], $a['name']);
            $kb = max(1, (int)round($a['size'] / 1024));
            $md .= '- [' . $label . '](' . PageRepository::MEDIA_DIR . '/' . $a['file'] . ') (' . $kb . " KB)
";
        }
        return $md;
    }

    public function title(): string
    {
        return $this->descriptor->title !== '' ? $this->descriptor->title : PathGuard::basename($this->path);
    }
}
