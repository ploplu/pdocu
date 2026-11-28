<?php
declare(strict_types=1);

namespace Pdocu\Render;

/**
 * The browser editor needs absolute image URLs to preview images, while files
 * on disk keep portable relative "_media/x.png" references. These helpers convert
 * between both forms.
 */
final class EditorMedia
{
    /** "_media/x.png" → "/base/media/folder/_media/x.png" */
    public static function toEditor(string $markdown, string $prefix): string
    {
        return preg_replace('#(\]\(\s*<?|src=["\'])(?:\./)?_media/#', '$1' . addcslashes($prefix, '\\$') . '_media/', $markdown) ?? $markdown;
    }

    /** "/base/media/folder/_media/x.png" (or full http URL) → "_media/x.png" */
    public static function fromEditor(string $markdown, string $prefix): string
    {
        $q = preg_quote($prefix, '#');
        return preg_replace('#(?:https?://[^/\s)"\']+)?' . $q . '_media/#', '_media/', $markdown) ?? $markdown;
    }
}
