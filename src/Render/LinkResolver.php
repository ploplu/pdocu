<?php
declare(strict_types=1);

namespace Pdocu\Render;

/** Decides how internal links and media references become URLs (web view vs. exports). */
interface LinkResolver
{
    public function pageUrl(string $path, string $fragment = ''): string;

    public function mediaUrl(string $folder, string $file): string;
}
