<?php
declare(strict_types=1);

namespace Pdocu\Export;

use Dompdf\Dompdf;
use Dompdf\Options;
use Pdocu\Content\Descriptor;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\Render\MarkdownRenderer;

final class PdfExporter
{
    public function __construct(
        private readonly PageRepository $repo,
        private readonly MarkdownRenderer $renderer,
        private readonly PdfLayoutStore $layouts,
        private readonly string $tempDir,
        private readonly ?\Pdocu\I18n\Translator $t = null,
    ) {
    }

    /**
     * Renders a page, or a folder (all readable pages, depth-first) into one PDF.
     * @param callable(string):bool $canRead
     * @param array{app:string,site:string} $ctx
     */
    public function export(string $path, string $siteUrl, callable $canRead, PdfLayout $layout, array $ctx): string
    {
        $links = new ExportLinkResolver($this->repo, $siteUrl, 'file');
        $isFolder = $this->repo->folderExists($path);
        $paths = $isFolder ? array_values(array_filter($this->repo->allPagePaths($path), $canRead)) : [$path];

        $sections = [];
        foreach ($paths as $p) {
            $page = $this->repo->load($p);
            if ($page === null) {
                continue;
            }
            $html = self::localPaths($this->renderer->render($page->markdownWithAttachments($this->t?->t('attachments') ?? 'Attachments'), $page->folder(), $links)['html']);
            $sections[] = [
                'title' => $page->title(),
                'depth' => substr_count($p, '/') - substr_count($path, '/') - ($isFolder ? 0 : 0),
                'html' => $html,
                'd' => $page->descriptor,
            ];
        }

        $title = $isFolder ? $this->repo->titleOf($path) : ($sections[0]['title'] ?? $path);
        $main = $isFolder
            ? ($this->repo->load(PathGuard::join($path, PageRepository::INDEX))?->descriptor ?? null)
            : ($sections[0]['d'] ?? null);

        return $this->renderDocument($layout, $title, $path, $sections, $main, $ctx, $isFolder && count($sections) > 1);
    }

    /** Renders sample content to preview a layout. */
    public function preview(PdfLayout $layout, array $ctx): string
    {
        $d = new Descriptor();
        $d->title = 'Sample document';
        $d->major = 1;
        $d->minor = 2;
        $d->revision = 7;
        $d->modifiedBy = 'jdoe';
        $d->modifiedAt = gmdate('Y-m-d\TH:i:s\Z');
        $para = '<p>' . str_repeat('Lorem ipsum dolor sit amet, consectetur adipiscing elit. Integer posuere erat a ante. ', 12) . '</p>';
        $sections = [];
        foreach (['Introduction', 'Installation', 'Configuration'] as $i => $t) {
            $sections[] = ['title' => $t, 'depth' => $i === 0 ? 0 : 1, 'd' => $d,
                'html' => "<h1>$t</h1>$para<h2>Details</h2>$para<table><tr><th>Key</th><th>Value</th></tr><tr><td>A</td><td>1</td></tr></table>$para"];
        }
        return $this->renderDocument($layout, 'Sample document', 'sample', $sections, $d, $ctx, true);
    }

    /**
     * @param list<array{title:string,depth:int,html:string,d:Descriptor}> $sections
     */
    private function renderDocument(PdfLayout $layout, string $title, string $path, array $sections, ?Descriptor $main,
                                    array $ctx, bool $multi): string
    {
        $vars = self::placeholders($layout, $title, $path, $main, $ctx, $this->layouts->logoPath($layout));
        $chrome = static function (array $vars) use ($layout): string {
            $h = '';
            if ($layout->header !== '') {
                $h .= '<div id="pdf-header">' . self::fill($layout->header, $vars) . '</div>';
            }
            if ($layout->footer !== '') {
                $h .= '<div id="pdf-footer">' . self::fill($layout->footer, $vars) . '</div>';
            }
            return $h;
        };
        $body = '';
        if ($layout->cover) {
            $body .= '<div class="cover">'
                . ($vars['logo'] !== '' ? '<div class="cover-logo">' . $vars['logo'] . '</div>' : '')
                . '<div class="cover-site">' . $vars['site'] . '</div>'
                . '<h1 class="cover-title">' . $vars['title'] . '</h1>'
                . '<table class="cover-meta">'
                . ($main ? '<tr><th>Version</th><td>' . $vars['version'] . ' (rev ' . $vars['revision'] . ')</td></tr>' : '')
                . ($vars['author'] !== '' ? '<tr><th>Author</th><td>' . $vars['author'] . '</td></tr>' : '')
                . '<tr><th>Date</th><td>' . $vars['date'] . '</td></tr></table></div>'
                . '<div class="page-break"></div>';
        }
        if ($layout->toc && $multi) {
            $body .= '<div class="toc"><h1>Contents</h1><ul>';
            foreach ($sections as $i => $s) {
                $body .= '<li class="d' . min(4, $s['depth']) . '"><a href="#sec-' . $i . '">' . HtmlExporter::e($s['title']) . '</a></li>';
            }
            $body .= '</ul></div><div class="page-break"></div>';
        }
        $parts = [];
        foreach ($sections as $i => $s) {
            $heading = str_contains(substr(ltrim($s['html']), 0, 10), '<h1') ? '' : '<h1>' . HtmlExporter::e($s['title']) . '</h1>';
            $parts[] = '<a name="sec-' . $i . '"></a>' . $heading . $s['html'];
        }
        $body .= '<div class="doc">' . implode('<div class="page-break"></div>', $parts) . '</div>';

        $head = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . $vars['title'] . '</title><style>'
            . self::baseCss($layout) . "\n" . self::cleanCss($layout->css) . '</style></head><body>';

        // dompdf cannot resolve counter(pages): when {pages} is used, render once to count.
        if (str_contains($layout->header . $layout->footer, '{pages}')) {
            $count = $this->dompdf($layout, $head . $chrome($vars) . $body . '</body></html>')->getCanvas()->get_page_count();
            $vars['pages'] = (string)$count;
        }
        $pdf = $this->dompdf($layout, $head . $chrome($vars) . $body . '</body></html>');
        $pdf->addInfo('Title', html_entity_decode($vars['title'], ENT_QUOTES, 'UTF-8'));
        $pdf->addInfo('Creator', html_entity_decode($vars['app'], ENT_QUOTES, 'UTF-8'));
        return (string)$pdf->output();
    }

    private function dompdf(PdfLayout $layout, string $doc): Dompdf
    {
        \Pdocu\Util\AtomicFile::ensureDir($this->tempDir);
        $options = new Options();
        $chroot = [$this->repo->root()];
        if (is_dir($this->layouts->assetDir())) {
            $chroot[] = \Pdocu\Util\Paths::real($this->layouts->assetDir()) ?? $this->layouts->assetDir();
        }
        $options->setChroot($chroot);
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setTempDir($this->tempDir);
        $options->setFontCache($this->tempDir);

        $pdf = new Dompdf($options);
        $pdf->loadHtml($doc, 'UTF-8');
        $pdf->setPaper($layout->paper, $layout->orientation);
        $pdf->render();
        return $pdf;
    }

    /** @return array<string,string> HTML-safe placeholder values */
    public static function placeholders(PdfLayout $layout, string $title, string $path, ?Descriptor $d, array $ctx, ?string $logo): array
    {
        $e = static fn(string $s): string => HtmlExporter::e($s);
        $modified = $d && $d->modifiedAt !== '' ? date('Y-m-d', strtotime($d->modifiedAt) ?: time()) : '';
        return [
            'app' => $e((string)($ctx['app'] ?? '')),
            'site' => $e((string)($ctx['site'] ?? '')),
            'title' => $e($title),
            'path' => $e($path),
            'version' => $d ? $e($d->versionLabel()) : '',
            'revision' => $d ? (string)$d->revision : '',
            'status' => $d ? $e($d->status) : '',
            'author' => $d ? $e($d->modifiedBy) : '',
            'modified' => $e($modified),
            'date' => date('Y-m-d'),
            'datetime' => date('Y-m-d H:i'),
            'page' => '<span class="pdf-page-no"></span>',
            'pages' => '<span class="pdf-page-count"></span>',
            'logo' => $logo !== null ? '<img class="pdf-logo" src="' . $e(str_replace('\\', '/', $logo)) . '" alt="">' : '',
        ];
    }

    /** @param array<string,string> $vars */
    public static function fill(string $template, array $vars): string
    {
        return (string)preg_replace_callback('/\{([a-z]+)\}/', static fn($m) => $vars[$m[1]] ?? $m[0], self::cleanHtml($template));
    }

    /** Header/footer HTML is admin-authored; still strip anything active. */
    public static function cleanHtml(string $html): string
    {
        $active = 'script|iframe|object|embed|link|meta|base|form|style|svg|math|frameset|frame|applet';
        // whole elements first, then any remaining opening/closing/self-closing tags
        $html = preg_replace('#<\s*(' . $active . ')\b[^>]*>.*?<\s*/\s*\1\s*>#is', '', $html) ?? '';
        $html = preg_replace('#<\s*/?\s*(' . $active . ')\b[^>]*>#i', '', $html) ?? '';
        $html = preg_replace('/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? '';
        return preg_replace('/(href|src)\s*=\s*(["\']?)\s*(javascript|data|https?|ftp|file):/i', '$1=$2#blocked:', $html) ?? '';
    }

    public static function cleanCss(string $css): string
    {
        // no remote/local resource loading from custom CSS
        $css = preg_replace('/@import[^;]*;?/i', '', $css) ?? '';
        $css = preg_replace('/url\s*\([^)]*\)/i', 'none', $css) ?? '';
        return str_ireplace('</style', '', $css);
    }

    public static function baseCss(PdfLayout $l): string
    {
        $hTop = max(0, $l->marginTop - 6);
        $hH = max(0, $l->marginTop - 10);
        $fBot = max(0, $l->marginBottom - 6);
        $fH = max(0, $l->marginBottom - 10);
        return "@page { margin: {$l->marginTop}mm {$l->marginRight}mm {$l->marginBottom}mm {$l->marginLeft}mm; }\n"
            . "body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5pt; line-height: 1.45; color: #1f2328; }\n"
            . "#pdf-header { position: fixed; top: -{$hTop}mm; left: 0; right: 0; height: {$hH}mm; }\n"
            . "#pdf-footer { position: fixed; bottom: -{$fBot}mm; left: 0; right: 0; height: {$fH}mm; }\n"
            . ".pdf-page-no:after { content: counter(page); }\n.pdf-page-count:after { content: counter(pages); }\n"
            . ".page-break { page-break-after: always; }\n"
            . "h1 { font-size: 18pt; margin: 0 0 4mm; } h2 { font-size: 13pt; margin: 6mm 0 2mm; } h3 { font-size: 11pt; }\n"
            . "h1, h2 { color: #111; } a { color: #1d4ed8; text-decoration: none; }\n"
            . "img { max-width: 100%; } pre { background: #f4f5f7; padding: 3mm; font-size: 8pt; white-space: pre-wrap; }\n"
            . "code { font-family: 'DejaVu Sans Mono', monospace; font-size: 8.5pt; background: #f4f5f7; }\n"
            . "table { border-collapse: collapse; margin: 3mm 0; } th, td { border: 0.5pt solid #c8ccd0; padding: 1.5mm 3mm; }\n"
            . "th { background: #f4f5f7; } blockquote { border-left: 1mm solid #d0d7de; margin: 0; padding-left: 4mm; color: #555; }\n"
            . ".meta { color: #666; font-size: 8pt; margin-bottom: 4mm; } .tag { background: #eef; padding: 0 1mm; }\n"
            . ".cover { padding-top: 45mm; } .cover-logo img { height: 18mm; } .cover-site { margin-top: 12mm; color: #666; font-size: 12pt; text-transform: uppercase; letter-spacing: 1pt; }\n"
            . ".cover-title { font-size: 28pt; margin: 4mm 0 12mm; } .cover-meta th { text-align: left; background: none; border: 0; color: #666; padding-left: 0; } .cover-meta td { border: 0; }\n"
            . ".toc ul { list-style: none; padding: 0; } .toc li { padding: 1mm 0; border-bottom: 0.3pt dotted #ccc; }\n"
            . ".toc .d1 { padding-left: 6mm; } .toc .d2 { padding-left: 12mm; } .toc .d3, .toc .d4 { padding-left: 18mm; }";
    }

    /**
     * dompdf cannot parse "file:///D:/…" URLs on Windows; give it plain local paths
     * ("D:/…" or "/var/…"). Access stays restricted by the dompdf chroot.
     */
    public static function localPaths(string $html): string
    {
        $html = preg_replace('#src="file:///([A-Za-z]:/)#', 'src="$1', $html) ?? $html;
        return str_replace('src="file://', 'src="', $html);
    }

    public static function fileName(string $path): string
    {
        return ($path === '' ? 'documentation' : str_replace('/', '_', $path));
    }
}
