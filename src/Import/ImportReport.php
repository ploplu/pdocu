<?php
declare(strict_types=1);

namespace Pdocu\Import;

/** Result of an import run. */
final class ImportReport
{
    public int $pages = 0;
    public int $drafts = 0;
    public int $folders = 0;
    public int $media = 0;
    public int $attachments = 0;
    public int $unsupportedFiles = 0;
    /** @var list<string> pages that already existed (not overwritten) */
    public array $skipped = [];
    /** @var list<string> */
    public array $warnings = [];

    public function warn(string $message): void
    {
        $this->warnings[] = $message;
    }
}
