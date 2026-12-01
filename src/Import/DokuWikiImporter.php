<?php
declare(strict_types=1);

namespace Pdocu\Import;

use Pdocu\Content\LinkRewriter;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;

/**
 * Imports DokuWiki pages (data/pages/**.txt, media from data/media/): namespaces become
 * folders, "start" pages folder index pages; the wiki syntax is converted to Markdown —
 * headings, emphasis, links, images, lists, tables, code / file blocks, notes.
 */
final class DokuWikiImporter
{
    private string $pages;
    private string $media;
    /** @var array<string,string> page id → page path */
    private array $map = [];

    public function __construct(string $dir, private readonly ImportTarget $target)
    {
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        $this->pages = self::find($dir, 'pages') ?? throw new \RuntimeException('No DokuWiki pages/ folder found');
        $media = dirname($this->pages) . '/media';
        $this->media = is_dir($media) ? $media : '';
    }

    private static function find(string $dir, string $name): ?string
    {
        foreach ([$dir . '/data/' . $name, $dir . '/' . $name] as $c) {
            if (is_dir($c)) {
                return $c;
            }
        }
        foreach (glob($dir . '/*', GLOB_ONLYDIR) ?: [] as $sub) {
            foreach ([$sub . '/data/' . $name, $sub . '/' . $name] as $c) {
                if (is_dir($c)) {
                    return $c;
                }
            }
        }
        return null;
    }

    public static function looksLike(string $dir): bool
    {
        $p = self::find(rtrim(str_replace('\\', '/', $dir), '/'), 'pages');
        return $p !== null && (glob($p . '/*.txt') ?: glob($p . '/*/*.txt')) !== [];
    }

    public function run(): ImportReport
    {
        $ids = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->pages, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (str_ends_with($f->getFilename(), '.txt')) {
                $rel = substr(str_replace('\\', '/', $f->getPathname()), strlen($this->pages) + 1, -4);
                $ids[] = str_replace('/', ':', $rel);
            }
        }
        sort($ids);
        $namespaces = [];
        foreach ($ids as $id) {
            $parts = explode(':', $id);
            for ($i = 1; $i < count($parts); $i++) {
                $namespaces[implode(':', array_slice($parts, 0, $i))] = true;
            }
        }
        foreach ($ids as $id) {
            $this->map[$id] = $this->pathOf($id, $namespaces);
        }
        foreach ($ids as $id) {
            try {
                $this->import($id);
            } catch (\Throwable $e) {
                $this->target->report->warn($id . ': ' . $e->getMessage());
            }
        }
        return $this->target->report;
    }

    private static function seg(string $s): string
    {
        return PathGuard::slugify(str_replace('_', '-', $s)) ?: 'page';
    }

    private function pathOf(string $id, array $namespaces): string
    {
        $parts = array_map([self::class, 'seg'], explode(':', $id));
        $name = array_pop($parts);
        $folder = PathGuard::join($this->target->root, ...$parts);
        // "start" of a namespace, or a page with the same name as a namespace → the folder's index page
        if ($name === 'start' || isset($namespaces[$id])) {
            return PathGuard::join($folder, $name === 'start' ? '' : $name, PageRepository::INDEX);
        }
        if ($name === PageRepository::INDEX) {
            $name = 'index-page';
        }
        return PathGuard::join($folder, $name);
    }

    private function import(string $id): void
    {
        $path = $this->map[$id];
        $raw = (string)file_get_contents($this->pages . '/' . str_replace(':', '/', $id) . '.txt');
        $raw = str_replace(["\r\n", "\r"], "\n", mb_check_encoding($raw, 'UTF-8') ? $raw : mb_convert_encoding($raw, 'UTF-8', 'Windows-1252'));
        $ns = str_contains($id, ':') ? substr($id, 0, strrpos($id, ':')) : '';
        $folder = PathGuard::parent($path);
        $attachments = [];
        $md = $this->convert($raw, $ns, $folder, $attachments);
        $title = preg_match('/^#\s+(.+)$/m', $md, $m) ? trim($m[1]) : ucfirst(str_replace('_', ' ', substr($id, strrpos($id, ':') !== false ? strrpos($id, ':') + 1 : 0)));
        if (PathGuard::basename($path) === PageRepository::INDEX) {
            $this->target->folder($folder, $ns !== '' && str_ends_with($id, ':start') ? ucfirst(str_replace('_', ' ', substr($ns, strrpos($ns, ':') === false ? 0 : strrpos($ns, ':') + 1))) : $title);
        }
        $this->target->page($path, $title, $md, [], array_values($attachments));
    }

    /** Resolves a DokuWiki page id relative to the current namespace. */
    private function resolveId(string $ref, string $ns): string
    {
        $ref = strtolower(trim(str_replace('/', ':', $ref)));
        if (str_starts_with($ref, ':')) {
            return ltrim($ref, ':');
        }
        if (str_starts_with($ref, '.')) {
            $parts = $ns === '' ? [] : explode(':', $ns);
            foreach (explode(':', $ref) as $p) {
                if ($p === '..') {
                    array_pop($parts);
                } elseif ($p !== '.' && $p !== '') {
                    $parts[] = $p;
                }
            }
            return implode(':', $parts);
        }
        $id = str_contains($ref, ':') ? $ref : ($ns !== '' ? $ns . ':' . $ref : $ref);
        if (isset($this->map[$id]) || isset($this->map[$id . ':start'])) {
            return $id;
        }
        return $ref;
    }

    private function link(string $target, string $text, string $ns, string $folder, array &$attachments): string
    {
        $target = trim($target);
        if (preg_match('#^(https?|ftp|mailto):#i', $target) || filter_var($target, FILTER_VALIDATE_EMAIL)) {
            $url = filter_var($target, FILTER_VALIDATE_EMAIL) ? 'mailto:' . $target : $target;
            return '[' . ($text !== '' ? $text : $target) . '](' . $url . ')';
        }
        $frag = '';
        if (str_contains($target, '#')) {
            [$target, $frag] = explode('#', $target, 2);
            $frag = '#' . PathGuard::slugify($frag);
        }
        if ($target === '') {
            return '[' . ($text !== '' ? $text : ltrim($frag, '#')) . '](' . $frag . ')';
        }
        $id = $this->resolveId($target, $ns);
        $path = $this->map[$id] ?? $this->map[$id . ':start'] ?? null;
        if ($path === null) {
            return $text !== '' ? $text : $target;
        }
        $to = PathGuard::basename($path) === PageRepository::INDEX ? PathGuard::parent($path) : $path;
        return '[' . ($text !== '' ? $text : PathGuard::basename($to)) . '](' . LinkRewriter::relative($folder, $to) . $frag . ')';
    }

    private function mediaRef(string $ref, string $alt, string $ns, string $folder, array &$attachments): string
    {
        [$file] = explode('?', trim($ref), 2);
        if (preg_match('#^https?://#i', $file)) {
            return '![' . $alt . '](' . $file . ')';
        }
        $id = $this->resolveId($file, $ns);
        $abs = $this->media !== '' ? $this->media . '/' . str_replace(':', '/', $id) : '';
        if ($abs === '' || !is_file($abs)) {
            $this->target->report->warn('Media not found: ' . $id);
            return $alt;
        }
        $data = (string)file_get_contents($abs);
        if (preg_match('/\.(png|jpe?g|gif|webp|svg)$/i', $abs)) {
            $r = $this->target->image($folder, basename($abs), $data);
            return $r !== null ? '![' . ($alt !== '' ? $alt : pathinfo($abs, PATHINFO_FILENAME)) . '](' . $r . ')' : $alt;
        }
        $a = $this->target->attachment($folder, basename($abs), $data);
        if ($a === null) {
            return $alt !== '' ? $alt : basename($abs);
        }
        $attachments[$a['file']] = $a;
        return '[' . ($alt !== '' ? $alt : $a['name']) . '](' . PageRepository::MEDIA_DIR . '/' . $a['file'] . ')';
    }

    /** DokuWiki syntax → Markdown. */
    public function convert(string $text, string $ns, string $folder, array &$attachments): string
    {
        $out = [];
        $code = [];
        // code / file blocks first (their content stays as it is)
        $text = preg_replace_callback('#<(code|file)(?:\s+([a-z0-9_+-]+))?[^>]*>\n?(.*?)</\1>#is', static function ($m) use (&$code) {
            $lang = isset($m[2]) && $m[2] !== '-' ? strtolower($m[2]) : '';
            $code[] = "```" . $lang . "\n" . rtrim($m[3], "\n") . "\n```";
            return "\x00CODE" . (count($code) - 1) . "\x00";
        }, $text) ?? $text;
        $text = preg_replace_callback('#<nowiki>(.*?)</nowiki>|%%(.*?)%%#s', static function ($m) use (&$code) {
            $code[] = str_replace(['*', '_', '[', ']'], ['\*', '\_', '\[', '\]'], $m[1] !== '' ? $m[1] : ($m[2] ?? ''));
            return "\x00CODE" . (count($code) - 1) . "\x00";
        }, $text) ?? $text;
        $text = preg_replace('/~~(NOTOC|NOCACHE)~~/', '', $text) ?? $text;
        $text = preg_replace('#</?WRAP[^>]*>#i', '', $text) ?? $text;

        $inTable = false;
        foreach (explode("\n", $text) as $line) {
            // headings: ====== H1 ====== … == H5 ==
            if (preg_match('/^\s*(={2,6})\s*(.+?)\s*={2,6}\s*$/', $line, $m)) {
                $out[] = str_repeat('#', 7 - strlen($m[1])) . ' ' . $this->inline($m[2], $ns, $folder, $attachments);
                $inTable = false;
                continue;
            }
            // tables
            if (preg_match('/^\s*[\^|]/', $line)) {
                $header = str_starts_with(ltrim($line), '^');
                $cells = preg_split('/[\^|]/', trim(trim($line), '^|')) ?: [];
                $cells = array_map(fn($c) => str_replace('|', '\|', $this->inline(trim($c), $ns, $folder, $attachments)), $cells);
                if (!$inTable) {
                    if (!$header) {
                        $out[] = '| ' . implode(' | ', array_fill(0, count($cells), ' ')) . ' |';
                        $out[] = '|' . str_repeat(' --- |', count($cells));
                    }
                    $out[] = '| ' . implode(' | ', $cells) . ' |';
                    if ($header) {
                        $out[] = '|' . str_repeat(' --- |', count($cells));
                    }
                    $inTable = true;
                } else {
                    $out[] = '| ' . implode(' | ', $cells) . ' |';
                }
                continue;
            }
            $inTable = false;
            // lists: two spaces per level, "*" bullets, "-" numbers
            if (preg_match('/^( {2,}|\t+)([*-])\s?(.*)$/', $line, $m)) {
                $level = max(0, intdiv(strlen(str_replace("\t", '  ', $m[1])), 2) - 1);
                $out[] = str_repeat('   ', $level) . ($m[2] === '*' ? '- ' : '1. ') . $this->inline($m[3], $ns, $folder, $attachments);
                continue;
            }
            // preformatted (two leading spaces, not a list)
            if (preg_match('/^( {2,}|\t)(.*)$/', $line, $m) && trim($line) !== '' && !str_contains($line, "\x00CODE")) {
                $out[] = '    ' . $m[2];
                continue;
            }
            if (preg_match('/^\s*-{4,}\s*$/', $line)) {
                $out[] = '---';
                continue;
            }
            $out[] = $this->inline($line, $ns, $folder, $attachments);
        }
        $md = implode("\n", $out);
        $md = preg_replace_callback("/\x00CODE(\d+)\x00/", static fn($m) => $code[(int)$m[1]], $md) ?? $md;
        return trim(preg_replace("/\n{3,}/", "\n\n", $md) ?? $md) . "\n";
    }

    private function inline(string $s, string $ns, string $folder, array &$attachments): string
    {
        // links [[target|text]] and media {{file|alt}} (also images inside links)
        $s = preg_replace_callback('/\{\{\s*([^}|]+?)\s*(?:\|([^}]*))?\}\}/', fn($m) => $this->mediaRef($m[1], trim($m[2] ?? ''), $ns, $folder, $attachments), $s) ?? $s;
        $s = preg_replace_callback('/\[\[\s*([^\]|]+?)\s*(?:\|([^\]]*))?\]\]/', fn($m) => $this->link($m[1], trim($m[2] ?? ''), $ns, $folder, $attachments), $s) ?? $s;
        $s = preg_replace('/(?<![:\w])\/\/(?=\S)(.+?)(?<=\S)\/\//', '*$1*', $s) ?? $s;   // //italic// (not URLs)
        $s = preg_replace("/''(.+?)''/", '`$1`', $s) ?? $s;
        $s = preg_replace('/__(.+?)__/', '$1', $s) ?? $s;
        $s = preg_replace('#<del>(.*?)</del>#', '~~$1~~', $s) ?? $s;
        $s = preg_replace('#<(sup|sub)>(.*?)</\1>#', '$2', $s) ?? $s;
        $s = preg_replace('/\(\((.+?)\)\)/', ' ($1)', $s) ?? $s;                       // footnotes inline
        $s = preg_replace('/\s*\\\\\\\\(\s|$)/', "  \n", $s) ?? $s;                     // forced line break "\\ "
        return $s;
    }
}
