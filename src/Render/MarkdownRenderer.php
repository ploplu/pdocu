<?php
declare(strict_types=1);

namespace Pdocu\Render;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\StringContainerHelper;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Markdown → sanitized HTML, rewriting relative page links and "_media/" images.
 */
final class MarkdownRenderer
{
    private HtmlSanitizer $sanitizer;

    public const CALLOUTS = ['NOTE', 'TIP', 'IMPORTANT', 'WARNING', 'CAUTION'];

    /** @var (callable(string):string)|null translations (callout titles, "Contents") */
    private $label;
    /** @var (callable(string):?string)|null text of a reusable snippet by name */
    private $snippet;
    /** @var (callable(string):?string)|null Markdown of another page of the site (no access check) */
    private $include;
    /** @var (callable(string):bool)|null may the reader see that page? (default for {{include}}) */
    private $canRead;

    public function __construct(?callable $label = null, ?callable $snippet = null, ?callable $include = null, ?callable $canRead = null)
    {
        $this->label = $label;
        $this->snippet = $snippet;
        $this->include = $include;
        $this->canRead = $canRead;
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
            ->allowRelativeLinks()
            ->allowRelativeMedias()
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowMediaSchemes(['http', 'https', 'data', 'file'])
            ->allowAttribute('class', ['code', 'pre', 'span', 'div', 'li', 'ul', 'td', 'th', 'table', 'blockquote', 'p', 'a', 'img'])
            ->allowAttribute('aria-hidden', ['a'])
            ->allowAttribute('loading', ['img'])
            ->allowAttribute('id', ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'])
            ->allowAttribute('align', ['td', 'th'])
            ->allowElement('input', ['type', 'checked', 'disabled'])
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->forceAttribute('input', 'disabled', 'disabled')
            ->withMaxInputLength(10_000_000);
        $this->sanitizer = new HtmlSanitizer($config);
    }

    /**
     * Options: anchors = "#" permalink next to every heading (web view).
     * Diagrams: ```mermaid blocks are drawn in the browser; ```plantuml blocks become an image
     * when the link resolver offers diagramUrl() (a PlantUML server is configured).
     *
     * {{include path}} inserts another page (relative or "/absolute" path) when the reader may read it;
     * opts['can_read'] replaces the reader check (exports for another audience).
     *
     * @param array{anchors?:bool,can_read?:callable} $opts
     * @return array{html:string,toc:list<array{level:int,id:string,text:string}>}
     */
    public function render(string $markdown, string $folder, LinkResolver $links, array $opts = []): array
    {
        $toc = [];
        $markdown = $this->expandSnippets($markdown, [], $folder, $opts['can_read'] ?? $this->canRead);
        [$markdown, $math] = Math::extract($markdown);
        $env = new Environment([
            'html_input' => 'allow',          // sanitized afterwards
            // file:/data: image URLs are needed for exports; the HTML sanitizer below
            // enforces the allowed schemes (links: http/https/mailto only).
            'allow_unsafe_links' => true,
            'max_nesting_level' => 50,
        ]);
        $env->addExtension(new CommonMarkCoreExtension());
        $env->addExtension(new GithubFlavoredMarkdownExtension());
        $env->addEventListener(DocumentParsedEvent::class, function (DocumentParsedEvent $e) use ($folder, $links, &$toc) {
            $used = [];
            foreach ($e->getDocument()->iterator() as $node) {
                if ($node instanceof Image) {
                    $node->setUrl(self::rewriteMedia($node->getUrl(), $folder, $links));
                } elseif ($node instanceof Link) {
                    $node->setUrl(self::rewriteLink($node->getUrl(), $folder, $links));
                } elseif ($node instanceof Heading) {
                    $text = StringContainerHelper::getChildText($node);
                    $id = PathGuard::slugify($text);
                    $base = $id;
                    $n = 1;
                    while (isset($used[$id])) {
                        $id = $base . '-' . (++$n);
                    }
                    $used[$id] = true;
                    $node->data->set('attributes/id', $id);
                    $toc[] = ['level' => $node->getLevel(), 'id' => $id, 'text' => $text];
                }
            }
        });
        $html = (string)(new MarkdownConverter($env))->convert($markdown);
        $html = $this->callouts($html);
        $html = $this->diagrams($html, $links);
        $html = $this->tocPlaceholder($html, $toc);
        $html = Math::restore($html, $math);
        if ($opts['anchors'] ?? false) {
            $html = preg_replace_callback('#<h([1-6]) id="([^"]+)">(.*?)</h\1>#s', static fn($m) =>
                '<h' . $m[1] . ' id="' . $m[2] . '">' . $m[3] . '<a class="heading-anchor" href="#' . $m[2] . '" aria-hidden="true">#</a></h' . $m[1] . '>',
                $html) ?? $html;
        }
        return ['html' => $this->sanitizer->sanitize($html), 'toc' => $toc];
    }

    private function t(string $key, string $fallback): string
    {
        if ($this->label === null) {
            return $fallback;
        }
        $v = ($this->label)($key);
        return $v !== '' && $v !== $key ? $v : $fallback;
    }

    /**
     * Lines "{{snippet name}}" and "{{include path}}" (outside code blocks) are replaced by the
     * snippet's text or the other page's text (its links rebased to $folder, a leading "# title" left out).
     */
    public function expandSnippets(string $markdown, array $seen = [], string $folder = '', ?callable $canRead = null): string
    {
        if (($this->snippet === null && $this->include === null) || count($seen) > 3 || !str_contains($markdown, '{{')) {
            return $markdown;
        }
        $out = [];
        $fence = null;
        foreach (explode("\n", $markdown) as $line) {
            if ($fence === null && preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $m)) {
                $fence = $m[1];
            } elseif ($fence !== null && preg_match('/^ {0,3}' . preg_quote($fence[0], '/') . '{' . strlen($fence) . ',}\s*$/', $line)) {
                $fence = null;
            } elseif ($fence === null && $this->snippet !== null && preg_match('/^ {0,3}\{\{\s*snippet[:\s]\s*([a-z0-9][a-z0-9_-]*)\s*\}\}\s*$/', $line, $m)
                && !in_array($m[1], $seen, true)) {
                $text = ($this->snippet)($m[1]);
                $line = $text === null
                    ? "> [!CAUTION]\n> " . $this->t('snippet_missing', 'Snippet not found') . ': ' . $m[1]
                    : rtrim($this->expandSnippets(str_replace(["\r\n", "\r"], "\n", $text), [...$seen, $m[1]], $folder, $canRead));
            } elseif ($fence === null && $this->include !== null && preg_match('/^ {0,3}\{\{\s*include[:\s]\s*([^\s}]+)\s*\}\}\s*$/', $line, $m)) {
                $line = $this->includePage($m[1], $seen, $folder, $canRead);
            }
            $out[] = $line;
        }
        return implode("\n", $out);
    }

    private function includePage(string $ref, array $seen, string $folder, ?callable $canRead): string
    {
        $missing = "> [!CAUTION]
> " . $this->t('include_missing', 'Page not found') . ': ' . $ref;
        $ref = preg_replace('/\.md$/i', '', rawurldecode(preg_replace('/[#?].*$/', '', $ref) ?? $ref)) ?? $ref;
        $path = PathGuard::resolveRelative($folder, $ref);
        if ($path === null || $path === '' || !PathGuard::isValid($path)) {
            $path = $path === '' ? PageRepository::INDEX : null;
        }
        if ($path === null || in_array('page:' . $path, $seen, true)) {
            return $missing;
        }
        $md = ($this->include)($path);
        if ($md === null && PathGuard::basename($path) !== PageRepository::INDEX) {
            $path = PathGuard::join($path, PageRepository::INDEX);      // a folder: its start page
            $md = ($this->include)($path);
        }
        // pages the reader may not see are reported like missing ones (no hint that they exist)
        if ($md === null || ($canRead !== null && !$canRead($path))) {
            return $missing;
        }
        $md = str_replace(["
", ""], "
", $md);
        $md = preg_replace('/^\s*# [^
]*
+/', '', $md, 1) ?? $md;
        $md = \Pdocu\Content\LinkRewriter::rewrite($md, PathGuard::parent($path), $folder, static fn() => null);
        return rtrim($this->expandSnippets($md, [...$seen, 'page:' . $path], $folder, $canRead));
    }

    /** GitHub style callouts: "> [!NOTE]", "> [!TIP]", "> [!IMPORTANT]", "> [!WARNING]", "> [!CAUTION]". */
    private function callouts(string $html): string
    {
        $html = preg_replace_callback('#<blockquote>\s*<p>\[!(' . implode('|', self::CALLOUTS) . ')\][ \t]*(?:\n|<br\s*/?>\s*)?#i', function ($m) {
            $type = strtolower($m[1]);
            return '<blockquote class="callout callout-' . $type . '"><p class="callout-title">'
                . htmlspecialchars($this->t('callout_' . $type, ucfirst($type))) . '</p><p>';
        }, $html) ?? $html;
        return str_replace('<p></p>', '', $html);
    }

    private function diagrams(string $html, LinkResolver $links): string
    {
        $html = preg_replace('#<pre><code class="language-mermaid">(.*?)</code></pre>#s', '<pre class="mermaid">$1</pre>', $html) ?? $html;
        if (method_exists($links, 'diagramUrl')) {
            $html = preg_replace_callback('#<pre><code class="language-(?:plantuml|puml)">(.*?)</code></pre>#s', static function ($m) use ($links) {
                $url = $links->diagramUrl(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                return $url === null ? $m[0]
                    : '<p class="diagram"><img class="diagram-plantuml" src="' . htmlspecialchars($url) . '" alt="PlantUML" loading="lazy"></p>';
            }, $html) ?? $html;
        }
        return $html;
    }

    /** A paragraph with only [TOC] (or [[toc]]) becomes a table of contents of the page. */
    private function tocPlaceholder(string $html, array $toc): string
    {
        $re = '#<p>\s*\[\[?_?toc_?\]?\]\s*</p>#i';
        if (!preg_match($re, $html)) {
            return $html;
        }
        $items = array_values(array_filter($toc, static fn($h) => $h['level'] >= 2 && $h['level'] <= 4));
        $list = '';
        if ($items !== []) {
            $min = min(array_column($items, 'level'));
            $level = $min;
            $list = '<ul>';
            foreach ($items as $i => $h) {
                $l = $h['level'];
                if ($i > 0) {
                    if ($l > $level) {
                        $list .= str_repeat('<ul><li>', $l - $level - 1) . '<ul>';
                    } else {
                        $list .= '</li>' . str_repeat('</ul></li>', $level - $l);
                    }
                }
                $level = $l;
                $list .= '<li><a href="#' . htmlspecialchars($h['id']) . '">' . htmlspecialchars($h['text']) . '</a>';
            }
            $list .= '</li>' . str_repeat('</ul></li>', $level - $min) . '</ul>';
        }
        $box = '<div class="toc-inline"><p class="toc-title">' . htmlspecialchars($this->t('toc', 'Contents')) . '</p>' . $list . '</div>';
        return preg_replace($re, addcslashes($box, '\\$'), $html, 1) ?? $html;
    }

    private static function isExternal(string $url): bool
    {
        return $url === '' || $url[0] === '#' || str_starts_with($url, '//')
            || (bool)preg_match('/^[a-z][a-z0-9+.\-]*:/i', $url);
    }

    public static function rewriteLink(string $url, string $folder, LinkResolver $links): string
    {
        if (self::isExternal($url)) {
            return $url;
        }
        $fragment = '';
        if (($p = strpos($url, '#')) !== false) {
            $fragment = substr($url, $p + 1);
            $url = substr($url, 0, $p);
        }
        $url = preg_replace('/\?.*$/', '', $url) ?? $url;
        if (str_contains($url, '/' . PageRepository::MEDIA_DIR . '/') || str_starts_with($url, PageRepository::MEDIA_DIR . '/')) {
            return self::rewriteMedia($url, $folder, $links);
        }
        $url = preg_replace('/\.md$/i', '', rawurldecode($url)) ?? $url;
        $resolved = PathGuard::resolveRelative($folder, $url);
        if ($resolved === null || !PathGuard::isValid($resolved)) {
            return '#';
        }
        if (PathGuard::basename($resolved) === PageRepository::INDEX) {
            $resolved = PathGuard::parent($resolved);
        }
        return $links->pageUrl($resolved, $fragment);
    }

    public static function rewriteMedia(string $url, string $folder, LinkResolver $links): string
    {
        if (self::isExternal($url)) {
            return $url;
        }
        $resolved = PathGuard::resolveRelative($folder, rawurldecode($url));
        if ($resolved === null || !preg_match('#^(?:(.*)/)?_media/([^/]+)$#', $resolved, $m)) {
            return $url;
        }
        return $links->mediaUrl($m[1] ?? '', $m[2]);
    }
}
