<?php
declare(strict_types=1);

namespace Pdocu\Export;

use Pdocu\Content\Page;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\Render\MarkdownRenderer;

/**
 * A whole site as static HTML for offline copies or a plain web server: one file per page
 * ("guides/install.html", "guides/index.html"), navigation tree, breadcrumbs, previous / next,
 * a client-side search over titles and text, images and attachments, and the Mermaid / KaTeX
 * scripts when pages use them. Works from file:// as well (no fetch, relative links only).
 */
final class StaticSiteExporter
{
    private const STATIC = '_static';

    /** @var list<array{t:string,u:string,x:string}> */
    private array $search = [];
    private bool $mermaid = false;
    private bool $math = false;
    private int $pages = 0;

    /**
     * @param callable(string):bool $canRead      page path → may be exported
     * @param callable(string):bool $canReadFolder folder path → may be exported
     */
    public function __construct(
        private readonly PageRepository $repo,
        private readonly MarkdownRenderer $renderer,
        private readonly string $assetsDir,
        private readonly string $siteTitle,
        private $canRead,
        private $canReadFolder,
        private readonly bool $publishedOnly = true,
        private readonly array $labels = [],
        private readonly string $lang = 'en',
    ) {
    }

    private function l(string $key, string $fallback): string
    {
        return (string)($this->labels[$key] ?? $fallback);
    }

    private function pageOk(string $path, string $status): bool
    {
        return ($this->canRead)($path) && (!$this->publishedOnly || $status === 'published');
    }

    /** Writes the site to a ZIP file. @return array{file:string,pages:int} */
    public function toZip(string $siteUrl): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pdocu');
        $zip = new \ZipArchive();
        if ($tmp === false || $zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot create zip');
        }
        $this->build($siteUrl,
            static fn(string $rel, string $data) => $zip->addFromString($rel, $data),
            static fn(string $rel, string $file) => $zip->addFile($file, $rel));
        $zip->close();
        return ['file' => $tmp, 'pages' => $this->pages];
    }

    /** Writes the site into a directory (created if needed). @return int pages */
    public function toDirectory(string $dir, string $siteUrl): int
    {
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        $mk = static function (string $f): void {
            if (!is_dir(dirname($f))) {
                mkdir(dirname($f), 0775, true);
            }
        };
        $this->build($siteUrl,
            static function (string $rel, string $data) use ($dir, $mk) {
                $mk($dir . '/' . $rel);
                file_put_contents($dir . '/' . $rel, $data);
            },
            static function (string $rel, string $file) use ($dir, $mk) {
                $mk($dir . '/' . $rel);
                copy($file, $dir . '/' . $rel);
            });
        return $this->pages;
    }

    /**
     * @param callable(string,string):void $put  relative path, contents
     * @param callable(string,string):void $copy relative path, source file
     */
    public function build(string $siteUrl, callable $put, callable $copy): void
    {
        $this->search = [];
        $this->pages = 0;
        $this->mermaid = $this->math = false;
        $links = new ExportLinkResolver($this->repo, $siteUrl, 'zip', '');
        $tree = $this->tree('');
        $this->folder('', $tree, $links, $put, $copy);

        $put(self::STATIC . '/site.css', self::css());
        $put(self::STATIC . '/site.js', self::js());
        $put(self::STATIC . '/search-index.js', 'window.PDOCU_SEARCH=' . json_encode($this->search,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ';');
        if ($this->mermaid && is_file($this->assetsDir . '/vendor/mermaid/mermaid.min.js')) {
            $copy(self::STATIC . '/mermaid.min.js', $this->assetsDir . '/vendor/mermaid/mermaid.min.js');
        }
        if ($this->math && is_dir($this->assetsDir . '/vendor/katex')) {
            $copy(self::STATIC . '/katex/katex.min.js', $this->assetsDir . '/vendor/katex/katex.min.js');
            $copy(self::STATIC . '/katex/katex.min.css', $this->assetsDir . '/vendor/katex/katex.min.css');
            foreach (glob($this->assetsDir . '/vendor/katex/fonts/*.woff2') ?: [] as $f) {
                $copy(self::STATIC . '/katex/fonts/' . basename($f), $f);
            }
        }
    }

    /** @return list<array{type:string,path:string,title:string,children:array}> */
    private function tree(string $folder, int $depth = 0): array
    {
        if ($depth > 20) {
            return [];
        }
        $out = [];
        foreach ($this->repo->children($folder) as $c) {
            if ($c['type'] === 'folder') {
                if (($this->canReadFolder)($c['path'])) {
                    $out[] = ['type' => 'folder', 'path' => $c['path'], 'title' => $c['title'], 'children' => $this->tree($c['path'], $depth + 1)];
                }
            } elseif ($this->pageOk($c['path'], $c['status'])) {
                $out[] = ['type' => 'page', 'path' => $c['path'], 'title' => $c['title'], 'children' => []];
            }
        }
        return $out;
    }

    private function folder(string $folder, array $tree, ExportLinkResolver $links, callable $put, callable $copy): void
    {
        $nodes = $folder === '' ? $tree : $this->find($tree, $folder);
        // the folder page (index.md or a list of its contents)
        $links->setCurrentFolder($folder);
        $index = $this->repo->load(PathGuard::join($folder, PageRepository::INDEX));
        $title = $this->repo->titleOf($folder);
        $body = '';
        if ($index !== null && $this->pageOk($index->path, $index->descriptor->status)) {
            $title = $index->title() !== '' ? $index->title() : $title;
            $body = $this->render($index, $folder, $links);
        }
        $items = '';
        foreach ($nodes as $n) {
            $href = ExportLinkResolver::relative($folder, $n['type'] === 'folder' ? $n['path'] . '/index.html' : $n['path'] . '.html');
            $items .= '<li><a href="' . self::e($href) . '">' . ($n['type'] === 'folder' ? '📁 ' : '') . self::e($n['title']) . '</a></li>';
        }
        if ($items !== '') {
            $body .= '<h2 class="contents">' . self::e($this->l('contents', 'Contents')) . '</h2><ul class="child-list">' . $items . '</ul>';
        }
        $rel = PathGuard::join($folder, 'index.html');
        $put($rel, $this->document($title, $body, $folder, $folder, $tree, null, null));
        $this->index($title, $rel, $index?->markdown ?? '');

        $media = $this->repo->mediaDir($folder);
        if (is_dir($media)) {
            foreach (scandir($media) ?: [] as $f) {
                if (is_file($media . '/' . $f)) {
                    $copy(PathGuard::join($folder, PageRepository::MEDIA_DIR, $f), $media . '/' . $f);
                }
            }
        }

        $pages = array_values(array_filter($nodes, static fn($n) => $n['type'] === 'page'));
        foreach ($pages as $i => $n) {
            $page = $this->repo->load($n['path']);
            if ($page === null) {
                continue;
            }
            $links->setCurrentFolder($folder);
            $meta = '<div class="meta">' . self::e('v' . $page->descriptor->versionLabel()
                    . ($page->descriptor->modifiedAt !== '' ? ' · ' . substr($page->descriptor->modifiedAt, 0, 10) : '')) . '</div>';
            $content = $this->render($page, $folder, $links);
            // below the page's own title when it starts with one
            $html = preg_match('#^\s*<h1[^>]*>.*?</h1>#s', $content, $h)
                ? $h[0] . $meta . substr($content, strlen($h[0])) : $meta . $content;
            $put($n['path'] . '.html', $this->document($page->title(), $html, $folder, $n['path'], $tree,
                $pages[$i - 1] ?? null, $pages[$i + 1] ?? null));
            $this->index($page->title(), $n['path'] . '.html', $page->markdown);
        }
        foreach ($nodes as $n) {
            if ($n['type'] === 'folder') {
                $this->folder($n['path'], $tree, $links, $put, $copy);
            }
        }
    }

    private function find(array $tree, string $folder): array
    {
        foreach ($tree as $n) {
            if ($n['path'] === $folder) {
                return $n['children'];
            }
            if ($n['type'] === 'folder' && str_starts_with($folder, $n['path'] . '/')) {
                return $this->find($n['children'], $folder);
            }
        }
        return [];
    }

    private function render(Page $page, string $folder, ExportLinkResolver $links): string
    {
        $this->pages++;
        $html = $this->renderer->render($page->markdownWithAttachments($this->l('attachments', 'Attachments')), $folder, $links)['html'];
        $this->mermaid = $this->mermaid || str_contains($html, 'class="mermaid"');
        $this->math = $this->math || str_contains($html, 'class="math-');
        return $html;
    }

    private function index(string $title, string $url, string $markdown): void
    {
        $this->search[] = ['t' => $title, 'u' => $url, 'x' => mb_substr(\Pdocu\Search\SearchIndex::plainText($markdown), 0, 4000)];
    }

    private function document(string $title, string $body, string $folder, string $current, array $tree, ?array $prev, ?array $next): string
    {
        $root = $folder === '' ? '' : str_repeat('../', substr_count($folder, '/') + 1);
        $crumbs = '';
        if ($current !== '') {
            $acc = '';
            $parts = explode('/', $current);
            $crumbs = '<a href="' . self::e($root . 'index.html') . '">' . self::e($this->siteTitle) . '</a>';
            foreach ($parts as $i => $seg) {
                $acc = PathGuard::join($acc, $seg);
                if ($i === count($parts) - 1) {
                    break;
                }
                $crumbs .= ' › <a href="' . self::e(ExportLinkResolver::relative($folder, $acc . '/index.html')) . '">'
                    . self::e($this->repo->titleOf($acc)) . '</a>';
            }
            $crumbs = '<nav class="crumbs">' . $crumbs . '</nav>';
        }
        $pager = '';
        if ($prev !== null || $next !== null) {
            $pager = '<nav class="pager">'
                . ($prev !== null ? '<a class="prev" href="' . self::e(ExportLinkResolver::relative($folder, $prev['path'] . '.html')) . '">‹ ' . self::e($prev['title']) . '</a>' : '<span></span>')
                . ($next !== null ? '<a class="next" href="' . self::e(ExportLinkResolver::relative($folder, $next['path'] . '.html')) . '">' . self::e($next['title']) . ' ›</a>' : '')
                . '</nav>';
        }
        $head = '<link rel="stylesheet" href="' . $root . self::STATIC . '/site.css">';
        $scripts = '<script src="' . $root . self::STATIC . '/search-index.js"></script><script src="' . $root . self::STATIC . '/site.js"></script>';
        if (str_contains($body, 'class="mermaid"')) {
            $scripts = '<script src="' . $root . self::STATIC . '/mermaid.min.js"></script>' . $scripts;
        }
        if (str_contains($body, 'class="math-')) {
            $head .= '<link rel="stylesheet" href="' . $root . self::STATIC . '/katex/katex.min.css">';
            $scripts = '<script src="' . $root . self::STATIC . '/katex/katex.min.js"></script>' . $scripts;
        }
        return "<!DOCTYPE html>\n<html lang=\"" . self::e($this->lang) . '" data-root="' . self::e($root) . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . self::e($title . ' · ' . $this->siteTitle) . '</title>'
            . $head . '</head><body>'
            . '<header class="top"><button class="nav-toggle" type="button" aria-label="' . self::e($this->l('navigation', 'Navigation')) . '">☰</button>'
            . '<a class="brand" href="' . self::e($root . 'index.html') . '">' . self::e($this->siteTitle) . '</a>'
            . '<div class="search"><input type="search" placeholder="' . self::e($this->l('search', 'Search')) . '…" aria-label="' . self::e($this->l('search', 'Search')) . '"><ul class="results" hidden></ul></div></header>'
            . '<div class="shell"><nav class="sidebar">' . $this->treeHtml($tree, $folder, $current) . '</nav>'
            . '<main>' . $crumbs
            // pages that start with their own "# Title" need no second heading
            . (preg_match('#^\s*(<div class="meta">.*?</div>)?\s*<h1[ >]#s', $body) ? '' : '<h1>' . self::e($title) . '</h1>')
            . '<article class="body">' . $body . '</article>' . $pager . '</main></div>'
            . $scripts . '</body></html>';
    }

    private function treeHtml(array $nodes, string $folder, string $current): string
    {
        if ($nodes === []) {
            return '';
        }
        $out = '<ul>';
        foreach ($nodes as $n) {
            $active = $n['path'] === $current ? ' class="active"' : '';
            if ($n['type'] === 'folder') {
                $open = $current === $n['path'] || str_starts_with($current, $n['path'] . '/') ? ' open' : '';
                $out .= '<li><details' . $open . '><summary><a' . $active . ' href="'
                    . self::e(ExportLinkResolver::relative($folder, $n['path'] . '/index.html')) . '">' . self::e($n['title']) . '</a></summary>'
                    . $this->treeHtml($n['children'], $folder, $current) . '</details></li>';
            } else {
                $out .= '<li><a' . $active . ' href="' . self::e(ExportLinkResolver::relative($folder, $n['path'] . '.html')) . '">'
                    . self::e($n['title']) . '</a></li>';
            }
        }
        return $out . '</ul>';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function css(): string
    {
        return <<<'CSS'
:root{--bg:#fff;--fg:#1f2328;--muted:#59636e;--border:#d1d9e0;--subtle:#f6f8fa;--accent:#0969da}
@media (prefers-color-scheme:dark){:root{--bg:#0d1117;--fg:#e6edf3;--muted:#9198a1;--border:#30363d;--subtle:#161b22;--accent:#4493f8}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--fg);font:16px/1.65 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
a{color:var(--accent);text-decoration:none}a:hover{text-decoration:underline}
.top{position:sticky;top:0;z-index:5;display:flex;align-items:center;gap:14px;height:56px;padding:0 20px;background:var(--bg);border-bottom:1px solid var(--border)}
.brand{font-weight:700;color:var(--fg);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.nav-toggle{display:none;background:none;border:1px solid var(--border);border-radius:6px;color:var(--fg);font-size:18px;padding:2px 9px}
.search{position:relative;margin-left:auto;width:min(360px,50vw)}
.search input{width:100%;padding:7px 10px;border:1px solid var(--border);border-radius:6px;background:var(--subtle);color:var(--fg);font:inherit}
.results{position:absolute;right:0;left:0;top:calc(100% + 4px);max-height:70vh;overflow:auto;margin:0;padding:6px;list-style:none;background:var(--bg);border:1px solid var(--border);border-radius:8px;box-shadow:0 8px 24px rgba(0,0,0,.15)}
.results li a{display:block;padding:6px 8px;border-radius:5px;color:var(--fg)}.results li a:hover{background:var(--subtle);text-decoration:none}
.results small{display:block;color:var(--muted);font-size:.8rem}
.shell{display:flex}.sidebar{flex:none;width:270px;height:calc(100vh - 56px);position:sticky;top:56px;overflow:auto;padding:16px 10px;border-right:1px solid var(--border);font-size:.92rem}
.sidebar ul{list-style:none;margin:0;padding:0 0 0 12px}.sidebar>ul{padding:0}.sidebar li{margin:2px 0}
.sidebar a{display:inline-block;padding:2px 6px;border-radius:5px;color:var(--fg)}.sidebar a.active{background:var(--subtle);color:var(--accent);font-weight:600}
.sidebar summary{cursor:pointer}
main{flex:1;min-width:0;max-width:900px;padding:28px 40px 64px;overflow-wrap:anywhere}
.crumbs{font-size:.88rem;color:var(--muted);margin-bottom:8px}.meta{color:var(--muted);font-size:.88rem;margin:-6px 0 18px}
h1{margin:0 0 12px;line-height:1.25}
.body img{max-width:100%}.body pre{background:var(--subtle);border:1px solid var(--border);padding:12px 14px;border-radius:6px;overflow:auto}
.body code{background:var(--subtle);padding:.1em .3em;border-radius:4px;font-size:.9em}.body pre code{background:none;padding:0}
.body table{border-collapse:collapse;display:block;overflow:auto}.body td,.body th{border:1px solid var(--border);padding:6px 12px}
.body blockquote{margin:0;padding:0 1em;border-left:4px solid var(--border);color:var(--muted)}
.callout{border-left-width:4px;padding:8px 14px!important;border-radius:6px;background:var(--subtle)}.callout-title{font-weight:700;margin:0 0 4px}
.callout-note{border-color:#0969da}.callout-tip{border-color:#1a7f37}.callout-important{border-color:#8250df}.callout-warning{border-color:#9a6700}.callout-caution{border-color:#cf222e}
.toc-inline{border:1px solid var(--border);border-radius:8px;padding:8px 16px;background:var(--subtle)}.toc-title{font-weight:700;margin:4px 0}
pre.mermaid{background:none;border:0;text-align:center}.math-display{overflow-x:auto;margin:1em 0;text-align:center}
.pager{display:flex;justify-content:space-between;gap:12px;margin-top:40px;padding-top:16px;border-top:1px solid var(--border)}
.child-list{columns:2;padding-left:1.2em}
@media (max-width:800px){.nav-toggle{display:block}.sidebar{position:fixed;left:-290px;top:56px;z-index:4;background:var(--bg);transition:left .2s}
body.nav-open .sidebar{left:0}main{padding:20px 16px 48px}.child-list{columns:1}}
@media print{.top,.sidebar,.pager{display:none}main{padding:0;max-width:none}}
CSS;
    }

    private static function js(): string
    {
        return <<<'JS'
(function () {
    'use strict';
    var root = document.documentElement.getAttribute('data-root') || '';
    var t = document.querySelector('.nav-toggle');
    if (t) { t.addEventListener('click', function () { document.body.classList.toggle('nav-open'); }); }
    var input = document.querySelector('.search input'), list = document.querySelector('.search .results');
    var data = window.PDOCU_SEARCH || [];
    function esc(s) { return s.replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
    if (input && list) {
        input.addEventListener('input', function () {
            var q = input.value.trim().toLowerCase();
            if (q.length < 2) { list.hidden = true; return; }
            var words = q.split(/\s+/), hits = [];
            data.forEach(function (d) {
                var title = d.t.toLowerCase(), text = d.x.toLowerCase(), score = 0;
                for (var i = 0; i < words.length; i++) {
                    var w = words[i], inT = title.indexOf(w) >= 0, inX = text.indexOf(w) >= 0;
                    if (!inT && !inX) { return; }
                    score += (inT ? 10 : 0) + (inX ? 1 : 0);
                }
                var p = text.indexOf(words[0]);
                hits.push({ d: d, s: score, snip: d.x.substr(Math.max(0, p - 40), 140) });
            });
            hits.sort(function (a, b) { return b.s - a.s; });
            list.innerHTML = hits.slice(0, 20).map(function (h) {
                return '<li><a href="' + esc(root + h.d.u) + '">' + esc(h.d.t) + '<small>' + esc(h.snip) + '</small></a></li>';
            }).join('') || '<li><small>–</small></li>';
            list.hidden = false;
        });
        document.addEventListener('click', function (e) { if (!e.target.closest('.search')) { list.hidden = true; } });
    }
    if (window.mermaid) { window.mermaid.initialize({ startOnLoad: true, theme: matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'default' }); }
    if (window.katex) {
        document.querySelectorAll('.math-inline, .math-display').forEach(function (el) {
            try { window.katex.render(el.textContent, el, { displayMode: el.classList.contains('math-display'), throwOnError: false }); } catch (e) { /* keep source */ }
        });
    }
})();
JS;
    }
}
