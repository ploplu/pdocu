<?php
declare(strict_types=1);

namespace Pdocu\History;

use Pdocu\Content\Descriptor;
use Pdocu\Content\PathGuard;
use Pdocu\Util\AtomicFile;

/**
 * Wiki-style history: every saved version is kept as a snapshot
 *   data/history/<path with "/" → "~">/<revId>.md + <revId>.xml
 * The newest snapshot equals the current page; deleted pages keep their history.
 */
final class HistoryStore
{
    public function __construct(private readonly string $dir)
    {
        AtomicFile::ensureDir($dir);
    }

    private function pageDir(string $path): string
    {
        return $this->dir . '/' . str_replace('/', '~', PathGuard::normalize($path));
    }

    public function record(string $path, string $markdown, Descriptor $d): string
    {
        $t = microtime(true);
        $id = date('Ymd-His', (int)$t) . '-' . sprintf('%06d', (int)(($t - floor($t)) * 1e6));
        $dir = $this->pageDir($path);
        while (is_file($dir . '/' . $id . '.md')) {
            $id .= 'x';
        }
        AtomicFile::write($dir . '/' . $id . '.xml', $d->toXml());
        AtomicFile::write($dir . '/' . $id . '.md', $markdown);
        return $id;
    }

    /** @return list<array{id:string,descriptor:Descriptor,size:int}> newest first */
    public function list(string $path): array
    {
        $dir = $this->pageDir($path);
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (glob($dir . '/' . '*.md') ?: [] as $f) {
            $id = basename($f, '.md');
            $xml = AtomicFile::read(substr($f, 0, -3) . '.xml') ?? '';
            $out[] = ['id' => $id, 'descriptor' => Descriptor::fromXml($xml), 'size' => (int)filesize($f)];
        }
        usort($out, static fn($a, $b) => strcmp($b['id'], $a['id']));
        return $out;
    }

    /** @return array{0:string,1:Descriptor}|null */
    public function get(string $path, string $id): ?array
    {
        if (!preg_match('/^\d{8}-\d{6}-\d{6}x*$/', $id)) {
            return null;
        }
        $base = $this->pageDir($path) . '/' . $id;
        $md = AtomicFile::read($base . '.md');
        if ($md === null) {
            return null;
        }
        return [$md, Descriptor::fromXml(AtomicFile::read($base . '.xml') ?? '')];
    }

    /**
     * Moves the history of a page — or of every page below a folder — to a new path.
     * Existing history at the target (a page deleted there earlier) is kept apart.
     */
    public function rename(string $from, string $to, bool $folder = false): void
    {
        $from = PathGuard::normalize($from);
        $to = PathGuard::normalize($to);
        $moves = [];
        foreach ($this->allPaths() as $p) {
            if ($p === $from && !$folder) {
                $moves[$p] = $to;
            } elseif ($folder && ($p === $from . '/' . 'index' || str_starts_with($p, $from . '/'))) {
                $moves[$p] = $to . substr($p, strlen($from));
            }
        }
        foreach ($moves as $a => $b) {
            $src = $this->pageDir($a);
            $dst = $this->pageDir($b);
            if (is_dir($dst)) {
                // keep the older history of the target under a "~old-<date>" name
                @rename($dst, $dst . '~old-' . date('Ymd-His'));
            }
            @rename($src, $dst);
        }
    }

    /**
     * Cleanup rules: of every page (also deleted ones) the newest $keep revisions stay
     * (at least one: the current version). Older revisions are removed — only once they are
     * older than $days days when $days > 0. $keep = 0 means "no count limit" (age rule only).
     * @return array{revisions:int,bytes:int,pages:int} what was (or, dry run, would be) removed
     */
    public function prune(int $keep, int $days, bool $dryRun = false, ?int $now = null): array
    {
        $now ??= time();
        $keep = $keep <= 0 ? PHP_INT_MAX : max(1, $keep);
        $limit = $days > 0 ? date('Ymd-His', $now - $days * 86400) : null;
        if ($keep === PHP_INT_MAX && $limit === null) {
            return ['revisions' => 0, 'bytes' => 0, 'pages' => 0];
        }
        $out = ['revisions' => 0, 'bytes' => 0, 'pages' => 0];
        foreach (scandir($this->dir) ?: [] as $e) {
            $dir = $this->dir . '/' . $e;
            if ($e[0] === '.' || !is_dir($dir)) {
                continue;
            }
            $ids = [];
            foreach (glob($dir . '/*.md') ?: [] as $f) {
                $ids[] = basename($f, '.md');
            }
            rsort($ids, SORT_STRING);
            $touched = false;
            foreach (array_slice($ids, 1) as $i => $id) {
                $position = $i + 1;               // 0 = newest, always kept
                $old = $limit === null || strcmp($id, $limit) < 0;
                $beyond = $keep === PHP_INT_MAX ? true : $position >= $keep;
                if (!$old || !$beyond) {
                    continue;
                }
                foreach (['.md', '.xml'] as $ext) {
                    $f = $dir . '/' . $id . $ext;
                    if (is_file($f)) {
                        $out['bytes'] += (int)filesize($f);
                        if (!$dryRun) {
                            @unlink($f);
                        }
                    }
                }
                $out['revisions']++;
                $touched = true;
            }
            if ($touched) {
                $out['pages']++;
            }
        }
        return $out;
    }

    /** @return list<string> page paths that have history */
    public function allPaths(): array
    {
        $out = [];
        foreach (scandir($this->dir) ?: [] as $e) {
            if ($e[0] !== '.' && is_dir($this->dir . '/' . $e)) {
                $p = str_replace('~', '/', $e);
                if (PathGuard::isValid($p)) {
                    $out[] = $p;
                }
            }
        }
        sort($out);
        return $out;
    }
}
