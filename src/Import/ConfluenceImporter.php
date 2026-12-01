<?php
declare(strict_types=1);

namespace Pdocu\Import;

use DOMElement;
use DOMXPath;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\Content\LinkRewriter;

/**
 * Imports a Confluence space from its HTML export (Space tools → Content tools → Export → HTML):
 * the page tree from index.html becomes folders and pages, images and attachments go into
 * _media, links between pages are rewritten, info / tip / note / warning macros become callouts
 * and code macros become fenced code blocks.
 */
final class ConfluenceImporter
{
    /** @var array<string,string> export file name → page path */
    private array $paths = [];
    private array $taken = [];

    public function __construct(private readonly string $dir, private readonly ImportTarget $target)
    {
    }

    /** The export's index.html (the shallowest one), or null. */
    public static function findIndex(string $dir): ?string
    {
        $best = null;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getFilename() === 'index.html' && ($best === null || substr_count($f->getPathname(), DIRECTORY_SEPARATOR) < substr_count($best, DIRECTORY_SEPARATOR))) {
                $html = (string)file_get_contents($f->getPathname(), false, null, 0, 200000);
                if (stripos($html, 'confluence') !== false || stripos($html, 'pageSection') !== false) {
                    $best = $f->getPathname();
                }
            }
        }
        return $best !== null ? str_replace('\\', '/', $best) : null;
    }

    public static function looksLike(string $dir): bool
    {
        return self::findIndex($dir) !== null;
    }

    public function run(): ImportReport
    {
        $index = self::findIndex($this->dir);
        if ($index === null) {
            throw new \RuntimeException('No Confluence HTML export (index.html) found');
        }
        $base = dirname($index);
        $doc = DocumentConverter::html((string)file_get_contents($index));
        $x = new DOMXPath($doc);
        // the page tree: first list in "Available Pages", else the first list at all
        $ul = $x->query('//div[contains(@class,"pageSection")]//ul')->item(0) ?? $x->query('//ul')->item(0);
        $tree = $ul instanceof DOMElement ? $this->tree($ul, $x) : [];
        if ($tree === []) {
            // flat export: every page file
            foreach (glob($base . '/*.html') ?: [] as $f) {
                if (basename($f) !== 'index.html') {
                    $tree[] = ['href' => basename($f), 'title' => '', 'children' => []];
                }
            }
        }
        $this->assign($tree, $this->target->root);
        $this->write($tree, $base);
        return $this->target->report;
    }

    /** @return list<array{href:string,title:string,children:array}> */
    private function tree(DOMElement $ul, DOMXPath $x): array
    {
        $out = [];
        foreach ($x->query('li', $ul) as $li) {
            $a = $x->query('a', $li)->item(0);
            if (!$a instanceof DOMElement) {
                continue;
            }
            $href = rawurldecode($a->getAttribute('href'));
            $sub = $x->query('ul', $li)->item(0);
            if (!str_ends_with(strtolower($href), '.html') || str_contains($href, '/') || str_contains($href, '..')) {
                continue;
            }
            $out[] = ['href' => $href, 'title' => trim($a->textContent), 'children' => $sub instanceof DOMElement ? $this->tree($sub, $x) : []];
        }
        return $out;
    }

    /** Page paths: a page with children becomes a folder whose index page holds its text. */
    private function assign(array $nodes, string $folder): void
    {
        foreach ($nodes as $n) {
            $title = $n['title'] !== '' ? $n['title'] : preg_replace('/_\d+\.html$/', '', $n['href']);
            if ($n['children'] !== []) {
                $path = $this->target->freePath($folder, (string)$title, $this->taken, true);
                $this->paths[$n['href']] = PathGuard::join($path, PageRepository::INDEX);
                $this->assign($n['children'], $path);
            } else {
                $this->paths[$n['href']] = $this->target->freePath($folder, (string)$title, $this->taken);
            }
        }
    }

    private function write(array $nodes, string $base): void
    {
        foreach ($nodes as $n) {
            $path = $this->paths[$n['href']];
            if (PathGuard::basename($path) === PageRepository::INDEX) {
                $this->target->folder(PathGuard::parent($path), $n['title']);
            }
            $file = $base . '/' . $n['href'];
            if (is_file($file)) {
                try {
                    $this->page($file, $path, $n['title'], $base);
                } catch (\Throwable $e) {
                    $this->target->report->warn($n['href'] . ': ' . $e->getMessage());
                }
            }
            $this->write($n['children'], $base);
        }
    }

    private function page(string $file, string $path, string $title, string $base): void
    {
        $doc = DocumentConverter::html((string)file_get_contents($file));
        $x = new DOMXPath($doc);
        if ($title === '') {
            $t = trim((string)$x->evaluate('string(//*[@id="title-text"])'));
            $title = trim(preg_replace('/^[^:]+:\s*/', '', $t) ?? $t) ?: basename($file, '.html');
        }
        $main = $x->query('//*[@id="main-content"]')->item(0) ?? $x->query('//body')->item(0);
        if (!$main instanceof DOMElement) {
            return;
        }
        $folder = PathGuard::parent($path);
        $attachments = [];

        // macros → callouts / code
        $kinds = ['information' => 'NOTE', 'tip' => 'TIP', 'note' => 'WARNING', 'warning' => 'CAUTION'];
        foreach (iterator_to_array($x->query('.//div[contains(@class,"confluence-information-macro")]', $main)) as $m) {
            $kind = 'NOTE';
            foreach ($kinds as $k => $v) {
                if (str_contains($m->getAttribute('class'), 'confluence-information-macro-' . $k)) {
                    $kind = $v;
                }
            }
            $body = $x->query('.//div[contains(@class,"confluence-information-macro-body")]', $m)->item(0) ?? $m;
            $bq = $doc->createElement('blockquote');
            $bq->appendChild($doc->createElement('p', '[!' . $kind . ']'));
            foreach (iterator_to_array($body->childNodes) as $c) {
                $bq->appendChild($c);
            }
            $m->parentNode?->replaceChild($bq, $m);
        }
        foreach (iterator_to_array($x->query('.//pre[@data-syntaxhighlighter-params]|.//pre[contains(@class,"syntaxhighlighter-pre")]', $main)) as $pre) {
            $lang = preg_match('/brush:\s*([a-z0-9+#-]+)/i', $pre->getAttribute('data-syntaxhighlighter-params'), $mm) ? strtolower($mm[1]) : '';
            $new = $doc->createElement('pre');
            $code = $doc->createElement('code');
            $code->appendChild($doc->createTextNode($pre->textContent));
            if ($lang !== '' && $lang !== 'none') {
                $code->setAttribute('class', 'language-' . $lang);
            }
            $new->appendChild($code);
            $pre->parentNode?->replaceChild($new, $pre);
        }
        // images and attachments
        foreach (iterator_to_array($x->query('.//img', $main)) as $img) {
            $src = rawurldecode(preg_replace('/\?.*$/', '', $img->getAttribute('src')) ?? '');
            $abs = $this->local($base, $src);
            if ($abs === null) {
                if (!preg_match('#^https?://#i', $src)) {
                    $img->parentNode?->removeChild($img);
                }
                continue;
            }
            $ref = $this->target->image($folder, basename($abs), (string)file_get_contents($abs));
            if ($ref === null) {
                $img->parentNode?->removeChild($img);
            } else {
                $img->setAttribute('src', $ref);
                $img->removeAttribute('srcset');
            }
        }
        foreach (iterator_to_array($x->query('.//a[@href]', $main)) as $a) {
            $href = rawurldecode($a->getAttribute('href'));
            $plain = preg_replace('/[?#].*$/', '', $href) ?? '';
            $frag = str_contains($href, '#') ? substr($href, strpos($href, '#')) : '';
            if (isset($this->paths[$plain])) {
                $to = $this->paths[$plain];
                $to = PathGuard::basename($to) === PageRepository::INDEX ? PathGuard::parent($to) : $to;
                $a->setAttribute('href', LinkRewriter::relative($folder, $to) . $frag);
            } elseif (($abs = $this->local($base, $plain)) !== null && !str_ends_with(strtolower($abs), '.html')) {
                $att = $this->target->attachment($folder, basename($abs), (string)file_get_contents($abs));
                if ($att !== null) {
                    $attachments[$att['file']] = $att;
                    $a->setAttribute('href', PageRepository::MEDIA_DIR . '/' . $att['file']);
                }
            }
        }
        $md = DocumentConverter::htmlToMarkdown((string)$doc->saveHTML($main));
        // a blockquote's first paragraph "[!NOTE]" is the callout marker — unescape it
        $md = preg_replace('/^> \\\\\[!(NOTE|TIP|WARNING|CAUTION|IMPORTANT)\\\\\]/m', '> [!$1]', $md) ?? $md;
        $this->target->page($path, $title, $md, [], array_values($attachments));
    }

    /** A file of the export referenced from a page (inside the export only). */
    private function local(string $base, string $ref): ?string
    {
        if ($ref === '' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $ref) || str_starts_with($ref, '/') || str_contains($ref, '..')) {
            return null;
        }
        $p = $base . '/' . $ref;
        return is_file($p) ? $p : null;
    }
}
