<?php
declare(strict_types=1);

namespace Pdocu\Search;

use Pdocu\Content\PageRepository;
use Pdocu\Util\AtomicFile;

/**
 * File-based inverted index stored as JSON:
 * { "docs": { path: {title, tags, excerpt, status} }, "terms": { token: { path: tf } } }
 */
final class SearchIndex
{
    private ?array $data = null;

    public function __construct(private readonly string $file)
    {
    }

    public function exists(): bool
    {
        return is_file($this->file);
    }

    /** @return list<string> */
    public static function tokenize(string $text): array
    {
        $text = mb_strtolower($text);
        preg_match_all('/[\p{L}\p{N}]{2,}/u', $text, $m);
        return $m[0];
    }

    public static function plainText(string $markdown): string
    {
        $t = preg_replace('/!\[[^\]]*\]\([^)]*\)/', ' ', $markdown) ?? $markdown;   // images
        $t = preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $t) ?? $t;                 // links → text
        $t = preg_replace('/<[^>]+>/', ' ', $t) ?? $t;                                // html
        $t = preg_replace('/[#*_`>|~\-=]+/', ' ', $t) ?? $t;                          // md syntax
        return trim(preg_replace('/\s+/u', ' ', $t) ?? $t);
    }

    private function load(): array
    {
        if ($this->data === null) {
            $raw = AtomicFile::read($this->file);
            $d = $raw ? json_decode($raw, true) : null;
            $this->data = is_array($d) ? $d : ['docs' => [], 'terms' => []];
        }
        return $this->data;
    }

    /** @param list<string> $tags */
    public function update(string $path, string $title, array $tags, string $markdown, string $status = 'published', array $extra = []): void
    {
        AtomicFile::update($this->file, function (?string $raw) use ($path, $title, $tags, $markdown, $status, $extra) {
            $d = $raw ? json_decode($raw, true) : null;
            $d = is_array($d) ? $d : ['docs' => [], 'terms' => []];
            self::removeFrom($d, $path);
            self::addTo($d, $path, $title, $tags, $markdown, $status, $extra);
            $this->data = $d;
            return (string)json_encode($d, JSON_UNESCAPED_UNICODE);
        });
    }

    public function remove(string $path): void
    {
        AtomicFile::update($this->file, function (?string $raw) use ($path) {
            $d = $raw ? json_decode($raw, true) : null;
            $d = is_array($d) ? $d : ['docs' => [], 'terms' => []];
            self::removeFrom($d, $path);
            $this->data = $d;
            return (string)json_encode($d, JSON_UNESCAPED_UNICODE);
        });
    }

    public function rebuild(PageRepository $repo): int
    {
        $d = ['docs' => [], 'terms' => []];
        $n = 0;
        foreach ($repo->allPagePaths() as $p) {
            $page = $repo->load($p);
            if ($page === null) {
                continue;
            }
            self::addTo($d, $p, $page->title(), $page->descriptor->tags,
                $page->markdown . "
" . $page->descriptor->attachmentText(), $page->descriptor->status, self::extra($page->descriptor));
            $n++;
        }
        AtomicFile::update($this->file, static fn() => (string)json_encode($d, JSON_UNESCAPED_UNICODE));
        $this->data = $d;
        return $n;
    }

    private static function removeFrom(array &$d, string $path): void
    {
        unset($d['docs'][$path]);
        foreach ($d['terms'] as $tok => $postings) {
            if (isset($postings[$path])) {
                unset($d['terms'][$tok][$path]);
                if ($d['terms'][$tok] === []) {
                    unset($d['terms'][$tok]);
                }
            }
        }
    }

    /** Page metadata kept in the index besides the text (language, original of a translation). */
    public static function extra(\Pdocu\Content\Descriptor $d): array
    {
        return array_filter(['lang' => $d->lang, 'tof' => $d->translationOf], static fn($v) => $v !== '');
    }

    /**
     * Translations of a page (pages whose "translation of" is $source).
     * @return list<array{path:string,lang:string,title:string}>
     */
    public function translations(string $source): array
    {
        $out = [];
        foreach ($this->load()['docs'] as $path => $doc) {
            if (($doc['tof'] ?? '') === $source && (string)$path !== $source) {
                $out[] = ['path' => (string)$path, 'lang' => (string)($doc['lang'] ?? ''), 'title' => (string)($doc['title'] ?? '')];
            }
        }
        return $out;
    }

    private static function addTo(array &$d, string $path, string $title, array $tags, string $markdown, string $status, array $extra = []): void
    {
        $plain = self::plainText($markdown);
        $d['docs'][$path] = [
            'title' => $title,
            'tags' => array_values($tags),
            'excerpt' => mb_substr($plain, 0, 240),
            'status' => $status,
        ] + $extra;
        $weights = [];
        foreach (self::tokenize($plain) as $t) {
            $weights[$t] = ($weights[$t] ?? 0) + 1;
        }
        foreach (self::tokenize($title) as $t) {
            $weights[$t] = ($weights[$t] ?? 0) + 10;
        }
        foreach ($tags as $tag) {
            foreach (self::tokenize($tag) as $t) {
                $weights[$t] = ($weights[$t] ?? 0) + 5;
            }
        }
        foreach ($weights as $t => $w) {
            $d['terms'][(string)$t][$path] = $w;
        }
    }

    /**
     * Pages that share tags with the given page, most shared tags first.
     * @param list<string> $tags
     * @param callable(string):bool|null $filter
     * @return list<array{path:string,title:string,shared:int}>
     */
    public function related(string $path, array $tags, ?callable $filter = null, int $limit = 5): array
    {
        if ($tags === []) {
            return [];
        }
        $out = [];
        foreach ($this->load()['docs'] as $p => $doc) {
            $p = (string)$p;
            if ($p === $path || ($doc['status'] ?? 'published') !== 'published') {
                continue;
            }
            $shared = count(array_intersect($tags, (array)($doc['tags'] ?? [])));
            if ($shared > 0) {
                $out[] = ['path' => $p, 'title' => (string)($doc['title'] ?? $p), 'shared' => $shared];
            }
        }
        usort($out, static fn($a, $b) => [$b['shared'], $a['title']] <=> [$a['shared'], $b['title']]);
        $res = [];
        foreach ($out as $r) {
            if ($filter === null || $filter($r['path'])) {
                $res[] = $r;
                if (count($res) >= $limit) {
                    break;
                }
            }
        }
        return $res;
    }

    /**
     * AND search; supports "tag:xyz" filters and prefix matching of words.
     * @param callable(string):bool|null $filter access filter on paths
     * @return list<array{path:string,title:string,tags:array,excerpt:string,score:float}>
     */
    public function search(string $query, ?callable $filter = null, int $limit = 50): array
    {
        $d = $this->load();
        $tags = [];
        $words = [];
        foreach (preg_split('/\s+/u', trim($query)) ?: [] as $part) {
            if ($part === '') {
                continue;
            }
            if (str_starts_with(mb_strtolower($part), 'tag:')) {
                $t = mb_strtolower(substr($part, 4));
                if ($t !== '') {
                    $tags[] = $t;
                }
            } else {
                array_push($words, ...self::tokenize($part));
            }
        }
        if ($tags === [] && $words === []) {
            return [];
        }

        $scores = null;
        foreach (array_unique($words) as $w) {
            $hits = [];
            foreach ($d['terms'] as $tok => $postings) {
                $tok = (string)$tok;
                if ($tok === $w || str_starts_with($tok, $w)) {
                    $bonus = $tok === $w ? 1.0 : 0.5;
                    foreach ($postings as $p => $tf) {
                        $hits[$p] = ($hits[$p] ?? 0) + $tf * $bonus;
                    }
                }
            }
            if ($scores === null) {
                $scores = $hits;
            } else {
                $next = [];
                foreach ($scores as $p => $s) {
                    if (isset($hits[$p])) {
                        $next[$p] = $s + $hits[$p];
                    }
                }
                $scores = $next;
            }
        }
        if ($scores === null) {
            $scores = array_fill_keys(array_keys($d['docs']), 1.0);
        }

        $out = [];
        foreach ($scores as $p => $s) {
            $p = (string)$p;
            $doc = $d['docs'][$p] ?? null;
            if ($doc === null) {
                continue;
            }
            foreach ($tags as $t) {
                if (!in_array($t, $doc['tags'], true)) {
                    continue 2;
                }
            }
            if ($filter !== null && !$filter($p)) {
                continue;
            }
            $out[] = ['path' => $p, 'title' => $doc['title'], 'tags' => $doc['tags'],
                'excerpt' => $doc['excerpt'], 'score' => (float)$s];
        }
        usort($out, static fn($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['title'], $b['title']));
        return array_slice($out, 0, $limit);
    }

    /** @return array<string,int> tag => count */
    public function tagCloud(?callable $filter = null): array
    {
        $out = [];
        foreach ($this->load()['docs'] as $p => $doc) {
            if ($filter !== null && !$filter((string)$p)) {
                continue;
            }
            foreach ($doc['tags'] as $t) {
                $out[$t] = ($out[$t] ?? 0) + 1;
            }
        }
        ksort($out);
        return $out;
    }
}
