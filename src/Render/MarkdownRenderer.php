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

    public function __construct()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
            ->allowRelativeLinks()
            ->allowRelativeMedias()
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowMediaSchemes(['http', 'https', 'data', 'file'])
            ->allowAttribute('class', ['code', 'pre', 'span', 'div', 'li', 'ul', 'td', 'th', 'table'])
            ->allowAttribute('id', ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'])
            ->allowAttribute('align', ['td', 'th'])
            ->allowElement('input', ['type', 'checked', 'disabled'])
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->forceAttribute('input', 'disabled', 'disabled')
            ->withMaxInputLength(10_000_000);
        $this->sanitizer = new HtmlSanitizer($config);
    }

    /**
     * @return array{html:string,toc:list<array{level:int,id:string,text:string}>}
     */
    public function render(string $markdown, string $folder, LinkResolver $links): array
    {
        $toc = [];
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
        return ['html' => $this->sanitizer->sanitize($html), 'toc' => $toc];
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
