<?php
declare(strict_types=1);

namespace Pdocu\Site;

use Pdocu\Content\InvalidPathException;
use Pdocu\Content\PageRepository;
use Pdocu\Search\SearchIndex;
use Pdocu\Util\AtomicFile;

/**
 * Frozen documentation versions of a site ("v2.1"): read-only copies of the content
 *   <site>/versions.json                    list + label of the current (live) content
 *   <site>/versions/<slug>/content/         the copied pages, folders and media
 *   <site>/versions/<slug>/index/search.json  its own search index
 * Readers switch between the live content and the versions with a version picker;
 * the live content keeps being edited as the next version.
 */
final class VersionStore
{
    public const SLUG = '/^[a-z0-9][a-z0-9._-]{0,39}$/';

    public function __construct(private readonly string $siteDir)
    {
    }

    public static function validSlug(string $slug): bool
    {
        return (bool)preg_match(self::SLUG, $slug) && !str_contains($slug, '..');
    }

    private function file(): string
    {
        return $this->siteDir . '/versions.json';
    }

    public function dir(string $slug): string
    {
        return $this->siteDir . '/versions/' . $slug;
    }

    private function load(): array
    {
        $d = json_decode((string)AtomicFile::read($this->file()), true);
        return is_array($d) ? $d + ['current' => '', 'items' => []] : ['current' => '', 'items' => []];
    }

    /** Label of the live content in the version picker ('' = "Latest"). */
    public function currentLabel(): string
    {
        return (string)$this->load()['current'];
    }

    public function setCurrentLabel(string $label): void
    {
        $label = mb_substr(trim($label), 0, 60);
        AtomicFile::update($this->file(), function (?string $raw) use ($label) {
            $d = json_decode((string)$raw, true);
            $d = is_array($d) ? $d : ['items' => []];
            $d['current'] = $label;
            return (string)json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
    }

    /** @return list<array{slug:string,label:string,by:string,at:string,pages:int}> newest first */
    public function all(): array
    {
        $out = [];
        foreach ((array)$this->load()['items'] as $i) {
            if (is_array($i) && self::validSlug((string)($i['slug'] ?? '')) && is_dir($this->dir((string)$i['slug']) . '/content')) {
                $out[] = [
                    'slug' => (string)$i['slug'],
                    'label' => (string)($i['label'] ?? '') !== '' ? (string)$i['label'] : (string)$i['slug'],
                    'by' => (string)($i['by'] ?? ''),
                    'at' => (string)($i['at'] ?? ''),
                    'pages' => (int)($i['pages'] ?? 0),
                ];
            }
        }
        usort($out, static fn($a, $b) => strcmp($b['at'], $a['at']));
        return $out;
    }

    public function get(string $slug): ?array
    {
        foreach ($this->all() as $v) {
            if ($v['slug'] === $slug) {
                return $v;
            }
        }
        return null;
    }

    /**
     * Freezes the current content as a new version.
     * @throws InvalidPathException 'slug' | 'exists'
     */
    public function create(string $slug, string $label, string $by, PageRepository $live): array
    {
        if (!self::validSlug($slug)) {
            throw new InvalidPathException('slug');
        }
        if ($this->get($slug) !== null || is_dir($this->dir($slug))) {
            throw new InvalidPathException('exists');
        }
        $dir = $this->dir($slug);
        self::copyTree($live->root(), $dir . '/content');
        $repo = new PageRepository($dir . '/content');
        $pages = (new SearchIndex($dir . '/index/search.json'))->rebuild($repo);
        $item = ['slug' => $slug, 'label' => mb_substr(trim($label), 0, 60), 'by' => $by,
            'at' => gmdate('Y-m-d\TH:i:s\Z'), 'pages' => $pages];
        AtomicFile::update($this->file(), static function (?string $raw) use ($item) {
            $d = json_decode((string)$raw, true);
            $d = is_array($d) ? $d : ['current' => '', 'items' => []];
            $d['items'][] = $item;
            return (string)json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
        return $item;
    }

    public function setLabel(string $slug, string $label): void
    {
        $label = mb_substr(trim($label), 0, 60);
        AtomicFile::update($this->file(), static function (?string $raw) use ($slug, $label) {
            $d = json_decode((string)$raw, true);
            $d = is_array($d) ? $d : ['current' => '', 'items' => []];
            foreach ($d['items'] as &$i) {
                if (($i['slug'] ?? '') === $slug) {
                    $i['label'] = $label;
                }
            }
            unset($i);
            return (string)json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
    }

    public function delete(string $slug): void
    {
        if (!self::validSlug($slug)) {
            return;
        }
        AtomicFile::update($this->file(), static function (?string $raw) use ($slug) {
            $d = json_decode((string)$raw, true);
            $d = is_array($d) ? $d : ['current' => '', 'items' => []];
            $d['items'] = array_values(array_filter((array)$d['items'], static fn($i) => ($i['slug'] ?? '') !== $slug));
            return (string)json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
        if (is_dir($this->dir($slug))) {
            AtomicFile::removeTree($this->dir($slug));
        }
    }

    /** Copies a directory tree (files and folders, no links). */
    public static function copyTree(string $src, string $dst, int $depth = 0): void
    {
        if ($depth > 40) {
            return;
        }
        AtomicFile::ensureDir($dst);
        foreach (scandir($src) ?: [] as $e) {
            if ($e === '.' || $e === '..' || $e === '.git') {
                continue;
            }
            $a = $src . '/' . $e;
            if (is_link($a)) {
                continue;
            }
            if (is_dir($a)) {
                self::copyTree($a, $dst . '/' . $e, $depth + 1);
            } elseif (is_file($a) && !@copy($a, $dst . '/' . $e)) {
                throw new \RuntimeException('Could not copy ' . $a);
            }
        }
    }
}
