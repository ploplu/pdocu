<?php
declare(strict_types=1);

namespace Pdocu\Review;

use Pdocu\Content\Descriptor;
use Pdocu\Content\Page;
use Pdocu\Content\PathGuard;
use Pdocu\Util\AtomicFile;

/**
 * Changes waiting for approval (site setting "review"). One pending version per page:
 *   <site>/review/<path with "/" → "~">.md | .xml | .json (author, date, base revision)
 * Readers keep seeing the published page until a site admin approves the change.
 * The last decision per page is kept in decisions.json so authors can see it.
 */
final class ReviewStore
{
    public function __construct(private readonly string $dir)
    {
    }

    private function base(string $path): string
    {
        return $this->dir . '/' . str_replace('/', '~', PathGuard::normalize($path));
    }

    /** @param int $needed approvals required before the change is published (folder setting, at least 1) */
    public function put(Page $page, string $author, int $baseRevision, int $needed = 1): void
    {
        AtomicFile::ensureDir($this->dir);
        $b = $this->base($page->path);
        $prev = $this->info($page->path);
        AtomicFile::write($b . '.md', str_replace(["\r\n", "\r"], "\n", $page->markdown));
        AtomicFile::write($b . '.xml', $page->descriptor->toXml());
        AtomicFile::write($b . '.json', (string)json_encode([
            'path' => $page->path,
            'author' => $author,
            'at' => gmdate('Y-m-d\TH:i:s\Z'),
            'base' => $prev !== null && $prev['author'] === $author ? $prev['base'] : $baseRevision,
            'comment' => $page->descriptor->comment,
            'new' => $baseRevision === 0,
            'needed' => max(1, min(3, $needed)),
            // a new version of the change needs all approvals again
            'approvals' => [],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->clearDecision($page->path);
    }

    /** @return array{path:string,author:string,at:string,base:int,comment:string,new:bool,needed:int,approvals:list<array{by:string,at:string,note:string}>}|null */
    public function info(string $path): ?array
    {
        $raw = AtomicFile::read($this->base($path) . '.json');
        $j = $raw !== null ? json_decode($raw, true) : null;
        if (!is_array($j) || !is_file($this->base($path) . '.md')) {
            return null;
        }
        return [
            'path' => PathGuard::normalize($path),
            'author' => (string)($j['author'] ?? ''),
            'at' => (string)($j['at'] ?? ''),
            'base' => (int)($j['base'] ?? 0),
            'comment' => (string)($j['comment'] ?? ''),
            'new' => (bool)($j['new'] ?? false),
            'needed' => max(1, (int)($j['needed'] ?? 1)),
            'approvals' => array_values(array_filter((array)($j['approvals'] ?? []), 'is_array')),
        ];
    }

    /**
     * Records one approval of a change that needs several.
     * @return int approvals so far (0 when the approver had approved already or is the author)
     */
    public function addApproval(string $path, string $by, string $note): int
    {
        $count = 0;
        AtomicFile::update($this->base($path) . '.json', static function (?string $raw) use ($by, $note, &$count) {
            $j = $raw !== null ? json_decode($raw, true) : null;
            $j = is_array($j) ? $j : [];
            $list = array_values(array_filter((array)($j['approvals'] ?? []), 'is_array'));
            if (($j['author'] ?? '') !== $by && !in_array($by, array_column($list, 'by'), true)) {
                $list[] = ['by' => $by, 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'note' => $note];
                $count = count($list);
            }
            $j['approvals'] = $list;
            return (string)json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
        return $count;
    }

    public function has(string $path): bool
    {
        return $this->info($path) !== null;
    }

    public function get(string $path): ?Page
    {
        $md = AtomicFile::read($this->base($path) . '.md');
        if ($md === null) {
            return null;
        }
        $d = Descriptor::fromXml(AtomicFile::read($this->base($path) . '.xml') ?? '');
        return new Page(PathGuard::normalize($path), $md, $d);
    }

    public function remove(string $path): void
    {
        $b = $this->base($path);
        foreach (['.md', '.xml', '.json'] as $ext) {
            if (is_file($b . $ext)) {
                @unlink($b . $ext);
            }
        }
    }

    /** Pending changes, newest first. @return list<array<string,mixed>> */
    public function all(): array
    {
        $out = [];
        foreach (glob($this->dir . '/*.json') ?: [] as $f) {
            if (basename($f) === 'decisions.json') {
                continue;
            }
            $path = str_replace('~', '/', basename($f, '.json'));
            if (PathGuard::isValid($path) && ($i = $this->info($path)) !== null) {
                $out[] = $i;
            }
        }
        usort($out, static fn($a, $b) => strcmp($b['at'], $a['at']));
        return $out;
    }

    public function count(): int
    {
        return count($this->all());
    }

    /** Moves a pending change along with a renamed page. */
    public function rename(string $from, string $to): void
    {
        $a = $this->base($from);
        $b = $this->base($to);
        foreach (['.md', '.xml', '.json'] as $ext) {
            if (is_file($a . $ext)) {
                @rename($a . $ext, $b . $ext);
            }
        }
    }

    public function decide(string $path, string $decision, string $by, string $note, string $author): void
    {
        AtomicFile::ensureDir($this->dir);
        AtomicFile::update($this->dir . '/decisions.json', static function (?string $raw) use ($path, $decision, $by, $note, $author) {
            $d = $raw !== null ? json_decode($raw, true) : null;
            $d = is_array($d) ? $d : [];
            $d[$path] = ['decision' => $decision, 'by' => $by, 'note' => $note, 'author' => $author, 'at' => gmdate('Y-m-d\TH:i:s\Z')];
            // keep the newest 500
            uasort($d, static fn($x, $y) => strcmp((string)($y['at'] ?? ''), (string)($x['at'] ?? '')));
            return (string)json_encode(array_slice($d, 0, 500, true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
    }

    private function clearDecision(string $path): void
    {
        $f = $this->dir . '/decisions.json';
        if (!is_file($f)) {
            return;
        }
        AtomicFile::update($f, static function (?string $raw) use ($path) {
            $d = $raw !== null ? json_decode($raw, true) : null;
            $d = is_array($d) ? $d : [];
            unset($d[$path]);
            return (string)json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
    }

    /** @return array<string,array{decision:string,by:string,note:string,author:string,at:string}> */
    public function decisions(): array
    {
        $raw = AtomicFile::read($this->dir . '/decisions.json');
        $d = $raw !== null ? json_decode($raw, true) : null;
        return is_array($d) ? $d : [];
    }
}
