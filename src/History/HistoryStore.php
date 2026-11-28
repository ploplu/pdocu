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
