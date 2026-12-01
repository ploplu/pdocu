<?php
declare(strict_types=1);

namespace Pdocu\Content;

/**
 * Finds and rewrites the internal links of a Markdown page — Markdown links and images
 * "](target)", reference definitions "[id]: target" and HTML href / src attributes —
 * outside of code blocks and inline code. Used when pages or folders move, and by the
 * broken-link report.
 */
final class LinkRewriter
{
    private const INLINE = '/(\]\(\s*)(<[^>\n]*>|[^)\s]+)/';
    private const REFDEF = '/^( {0,3}\[[^\]\n]+\]:[ \t]*)(<[^>\n]*>|\S+)/m';
    private const HTML = '/(\b(?:href|src)\s*=\s*)("[^"\n]*"|\'[^\'\n]*\')/i';
    /** {{include path}} lines (MarkdownRenderer) */
    private const INCLUDE = '/(^ {0,3}\{\{\s*include[:\s]\s*)([^\s}]+)(?=\s*\}\})/m';

    /**
     * Calls $fn for every link destination outside code; $fn returns the replacement
     * destination (or null to keep it).
     * @param callable(string):?string $fn
     */
    public static function each(string $markdown, callable $fn): string
    {
        $out = '';
        $buf = '';
        $fence = null;
        foreach (preg_split('/(?<=\n)/', $markdown) ?: [] as $line) {
            if ($fence === null && preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $m)) {
                $out .= self::process($buf, $fn);
                $buf = '';
                $fence = $m[1];
                $out .= $line;
                continue;
            }
            if ($fence !== null) {
                $out .= $line;
                if (preg_match('/^ {0,3}' . preg_quote($fence[0], '/') . '{' . strlen($fence) . ',}\s*$/', $line)) {
                    $fence = null;
                }
                continue;
            }
            $buf .= $line;
        }
        return $out . self::process($buf, $fn);
    }

    /** Text without fenced code: skip inline code spans, then replace destinations. */
    private static function process(string $text, callable $fn): string
    {
        if ($text === '') {
            return '';
        }
        // protect inline code spans with placeholders
        $codes = [];
        $text = preg_replace_callback('/(?<!`)(`+)(?!`).+?(?<!`)\1(?!`)/s', static function ($m) use (&$codes) {
            $codes[] = $m[0];
            return "\x00C" . (count($codes) - 1) . "\x00";
        }, $text) ?? $text;
        $replace = static function (array $m) use ($fn): string {
            $raw = $m[2];
            $wrapped = $raw[0] === '<' || $raw[0] === '"' || $raw[0] === "'";
            $url = $wrapped ? substr($raw, 1, -1) : $raw;
            $new = $fn($url);
            if ($new === null || $new === $url) {
                return $m[0];
            }
            return $m[1] . ($wrapped ? $raw[0] . $new . substr($raw, -1) : (str_contains($new, ' ') ? '<' . $new . '>' : $new));
        };
        $text = preg_replace_callback(self::INLINE, $replace, $text) ?? $text;
        $text = preg_replace_callback(self::REFDEF, $replace, $text) ?? $text;
        $text = preg_replace_callback(self::HTML, $replace, $text) ?? $text;
        $text = preg_replace_callback(self::INCLUDE, $replace, $text) ?? $text;
        return preg_replace_callback("/\x00C(\d+)\x00/", static fn($m) => $codes[(int)$m[1]], $text) ?? $text;
    }

    public static function isExternal(string $url): bool
    {
        return $url === '' || $url[0] === '#' || $url[0] === '?' || str_starts_with($url, '//')
            || (bool)preg_match('/^[a-z][a-z0-9+.\-]*:/i', $url);
    }

    /**
     * Resolves a link destination relative to a folder.
     * @return array{target:string,kind:string,fragment:string,md:bool,slash:bool,abs:bool}|null kind = page | media
     */
    public static function resolve(string $url, string $folder): ?array
    {
        if (self::isExternal($url)) {
            return null;
        }
        // "/guides/install" is relative to the site root
        $abs = str_starts_with($url, '/');
        $fragment = '';
        if (($p = strpos($url, '#')) !== false) {
            $fragment = substr($url, $p);
            $url = substr($url, 0, $p);
        }
        $url = preg_replace('/\?.*$/', '', $url) ?? $url;
        $decoded = rawurldecode($url);
        $md = (bool)preg_match('/\.md$/i', $decoded);
        $slash = str_ends_with($decoded, '/');
        $path = PathGuard::resolveRelative($folder, $md ? substr($decoded, 0, -3) : $decoded);
        if ($path === null || $path === '') {
            return null;
        }
        $kind = preg_match('#(^|/)' . PageRepository::MEDIA_DIR . '/[^/]+$#', $path) ? 'media' : 'page';
        if ($kind === 'page' && PathGuard::basename($path) === PageRepository::INDEX) {
            $path = PathGuard::parent($path);
            if ($path === '') {
                return null;
            }
        }
        return ['target' => $path, 'kind' => $kind, 'fragment' => $fragment, 'md' => $md, 'slash' => $slash, 'abs' => $abs];
    }

    /** Relative reference from a folder to a path ("guides" → "setup/install" = "../setup/install"). */
    public static function relative(string $fromFolder, string $target): string
    {
        $f = $fromFolder === '' ? [] : explode('/', $fromFolder);
        $t = explode('/', $target);
        $i = 0;
        while ($i < count($f) && $i < count($t) - 1 && $f[$i] === $t[$i]) {
            $i++;
        }
        return str_repeat('../', count($f) - $i) . implode('/', array_slice($t, $i));
    }

    /**
     * Rewrites the links of a page that moves from $oldFolder to $newFolder and/or whose
     * targets moved: $map returns the new path of a target (null = unchanged).
     * @param callable(string,string):?string $map (target path, kind) → new path
     */
    public static function rewrite(string $markdown, string $oldFolder, string $newFolder, callable $map): string
    {
        return self::each($markdown, static function (string $url) use ($oldFolder, $newFolder, $map): ?string {
            $r = self::resolve($url, $oldFolder);
            if ($r === null) {
                return null;
            }
            $target = $map($r['target'], $r['kind']) ?? $r['target'];
            if ($target === $r['target'] && ($oldFolder === $newFolder || $r['abs'])) {
                return null;
            }
            $rel = $r['abs'] ? '/' . $target : self::relative($newFolder, $target);
            if ($r['md']) {
                $rel .= '.md';
            } elseif ($r['slash']) {
                $rel .= '/';
            }
            return str_replace(' ', '%20', $rel) . $r['fragment'];
        });
    }

    /**
     * All internal link targets of a page.
     * @return list<array{url:string,target:string,kind:string}>
     */
    public static function targets(string $markdown, string $folder): array
    {
        $out = [];
        self::each($markdown, static function (string $url) use ($folder, &$out): ?string {
            $r = self::resolve($url, $folder);
            if ($r !== null) {
                $out[] = ['url' => $url, 'target' => $r['target'], 'kind' => $r['kind']];
            }
            return null;
        });
        return $out;
    }
}
