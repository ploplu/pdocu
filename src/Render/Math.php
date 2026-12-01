<?php
declare(strict_types=1);

namespace Pdocu\Render;

/**
 * Math formulas for KaTeX (drawn in the browser):
 *   inline   $E = mc^2$          (no space after the opening / before the closing $,
 *                                 the closing $ not followed by a digit: "$5 and $10" stays text)
 *   display  $$ … $$  (one or several lines)   or   ```math fenced blocks
 * The formulas are taken out before the Markdown is parsed (so "_" and "*" stay as they are)
 * and put back as <span class="math-inline"> / <div class="math-display"> with the TeX source.
 */
final class Math
{
    private const TOKEN = 'PDOCUMATH';

    /** @return array{0:string,1:list<array{tex:string,display:bool}>} */
    public static function extract(string $markdown): array
    {
        if (!str_contains($markdown, '$') && !preg_match('/^ {0,3}(`{3,}|~{3,})\s*math\s*$/mi', $markdown)) {
            return [$markdown, []];
        }
        $found = [];
        $token = static function (string $tex, bool $display) use (&$found): string {
            $found[] = ['tex' => trim($tex), 'display' => $display];
            return self::TOKEN . (count($found) - 1) . 'X';
        };
        $out = [];
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $markdown));
        $n = count($lines);
        for ($i = 0; $i < $n; $i++) {
            $line = $lines[$i];
            // ```math … ```
            if (preg_match('/^( {0,3})(`{3,}|~{3,})\s*math\s*$/i', $line, $m)) {
                $buf = [];
                $close = '/^ {0,3}' . preg_quote($m[2][0], '/') . '{' . strlen($m[2]) . ',}\s*$/';
                for ($i++; $i < $n && !preg_match($close, $lines[$i]); $i++) {
                    $buf[] = $lines[$i];
                }
                $out[] = '';
                $out[] = $m[1] . $token(implode("\n", $buf), true);
                $out[] = '';
                continue;
            }
            // other fenced code: untouched
            if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $m)) {
                $out[] = $line;
                $close = '/^ {0,3}' . preg_quote($m[1][0], '/') . '{' . strlen($m[1]) . ',}\s*$/';
                for ($i++; $i < $n; $i++) {
                    $out[] = $lines[$i];
                    if (preg_match($close, $lines[$i])) {
                        break;
                    }
                }
                continue;
            }
            // indented code
            if (preg_match('/^( {4,}|\t)/', $line) && ($out === [] || trim((string)end($out)) === '')) {
                $out[] = $line;
                continue;
            }
            // $$ … $$ display formulas (prefix such as "> " for quotes is kept)
            if (preg_match('/^((?: {0,3}>)* {0,3})\$\$(.*)$/', $line, $m)) {
                $prefix = $m[1];
                $rest = $m[2];
                if (preg_match('/^(.*)\$\$\s*$/', $rest, $one) && trim($one[1]) !== '') {
                    $out[] = $prefix . $token($one[1], true);
                    continue;
                }
                $buf = [$rest];
                $closed = false;
                for ($j = $i + 1; $j < $n; $j++) {
                    $l = preg_replace('/^' . preg_quote($prefix, '/') . '/', '', $lines[$j]) ?? $lines[$j];
                    if (preg_match('/^(.*)\$\$\s*$/', $l, $end)) {
                        $buf[] = $end[1];
                        $closed = true;
                        break;
                    }
                    $buf[] = $l;
                }
                if ($closed) {
                    $i = $j;
                    $out[] = $prefix . $token(implode("\n", $buf), true);
                    continue;
                }
            }
            $out[] = self::inline($line, $token);
        }
        return [implode("\n", $out), $found];
    }

    private static function inline(string $line, callable $token): string
    {
        if (!str_contains($line, '$')) {
            return $line;
        }
        // keep inline code spans as they are
        $parts = preg_split('/(`+[^`]*?`+)/', $line, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$line];
        foreach ($parts as $k => $p) {
            if ($p === '' || $p[0] === '`') {
                continue;
            }
            $parts[$k] = preg_replace_callback('/(?<![\\\\$\w])\$(?=[^\s$])([^$\n]*?[^\s\\\\$])\$(?![\d$])/',
                static fn($m) => $token($m[1], false), $p) ?? $p;
            // single character formulas: $x$
            $parts[$k] = preg_replace_callback('/(?<![\\\\$\w])\$([^\s$\\\\])\$(?![\d$])/',
                static fn($m) => $token($m[1], false), $parts[$k]) ?? $parts[$k];
        }
        return implode('', $parts);
    }

    /** Puts the formulas back into the rendered HTML. */
    public static function restore(string $html, array $found): string
    {
        if ($found === []) {
            return $html;
        }
        $html = preg_replace_callback('#<p>' . self::TOKEN . '(\d+)X</p>#', static function ($m) use ($found) {
            $f = $found[(int)$m[1]] ?? null;
            return $f === null ? $m[0] : '<div class="math-display">' . htmlspecialchars($f['tex'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>';
        }, $html) ?? $html;
        return preg_replace_callback('#' . self::TOKEN . '(\d+)X#', static function ($m) use ($found) {
            $f = $found[(int)$m[1]] ?? null;
            if ($f === null) {
                return $m[0];
            }
            $tex = htmlspecialchars($f['tex'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            return $f['display'] ? '<span class="math-display">' . $tex . '</span>' : '<span class="math-inline">' . $tex . '</span>';
        }, $html) ?? $html;
    }
}
