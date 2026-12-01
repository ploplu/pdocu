<?php
declare(strict_types=1);

namespace Pdocu\Import;

use Pdocu\Auth\LocalUser;
use Pdocu\Auth\LocalUserStore;
use Pdocu\Auth\Role;
use Pdocu\Content\Descriptor;
use Pdocu\Content\FolderMeta;
use Pdocu\Content\MediaStore;
use Pdocu\Content\Page;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\Util\AtomicFile;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Imports a Typemill installation (https://typemill.net) into a pdocu site.
 *
 * Typemill layout (v1 and v2):
 *   content/index.md                   home page
 *   content/01-guides/index.md         folder landing page ("01-" = sort prefix)
 *   content/01-guides/02-setup.md      page; meta data in 02-setup.yaml next to it
 *   content/01-guides/03-draft.txt     unpublished page (JSON list of markdown blocks)
 *   media/live|original|files/…        images and files referenced as "media/live/x.png"
 *   settings/settings.yaml             site title, author, language
 *   settings/users/<name>.yaml         accounts (bcrypt password hashes)
 *
 * Mapping:
 *   - folders/pages keep their order (prefix) and get clean slugs ("01-Getting Started" → "getting-started")
 *   - meta navtitle/title → descriptor title (else the first "# heading", which is then removed
 *     because pdocu shows the title itself), author/created → descriptor
 *   - images are copied into the page folder's "_media/" and links rewritten
 *   - other linked files (media/files/manual.pdf) become attachments of the page that links
 *     them, checked like uploads (allowed types, content, size); refused ones keep their link
 *   - internal links "/guides/setup" (or "<base-url>/guides/setup") → pdocu paths
 *   - Typemill extras: notices ("! text") → blockquotes, "{.class}" attributes and [TOC] removed,
 *     shortcodes "[:name … :]" removed (reported)
 */
final class TypemillImporter
{
    private const IMAGE_EXT = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'];
    private const IMAGE_MIME = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/svg+xml', 'image/svg', 'text/xml'];

    private string $content;
    private string $mediaRoot;
    private string $prefix;
    private bool $overwrite;
    private bool $dryRun;
    /** @var list<string> */
    private array $baseUrls;
    private string $defaultAuthor;
    private bool $allowSvg;
    private int $maxBytes;

    /** @var array<string,string> Typemill URL path ("guides/setup") → pdocu path ("guides/setup" / "guides" for folders) */
    private array $urlMap = [];
    /** @var list<array{src:string,dst:string,kind:string,order:int,title:string}> */
    private array $items = [];
    /** @var array<string,string> "<folder>|<source file>" → media file name (reuse per folder) */
    private array $mediaDone = [];
    /** @var array<string,true> per folder: used media names */
    private array $mediaNames = [];

    private ImportReport $report;
    /** stores and checks attachments (same rules as uploads); null = attachments not imported */
    private ?MediaStore $media;
    /** @var array<string,array{file:string,name:string,size:int,src:string}> "<folder>|<source file>" → stored attachment */
    private array $attachmentDone = [];
    /** @var array<string,array{file:string,name:string,size:int,src:string}> attachments of the page being converted */
    private array $pageAttachments = [];

    /**
     * @param array{overwrite?:bool,dry_run?:bool,base_urls?:list<string>,author?:string,target?:string,allow_svg?:bool,max_bytes?:int,
     *               attachments?:bool,attachment_max_bytes?:int,attachment_types?:list<string>|null} $options
     */
    public function __construct(
        private readonly string $source,
        private readonly PageRepository $repo,
        array $options = [],
        ?MediaStore $media = null,
    ) {
        $root = \Pdocu\Util\Paths::norm($source);
        $this->content = $root . '/content';
        $this->mediaRoot = $root . '/media';
        if (!is_dir($this->content)) {
            throw new RuntimeException("Not a Typemill installation (no content/ folder): $source");
        }
        $this->overwrite = (bool)($options['overwrite'] ?? false);
        $this->dryRun = (bool)($options['dry_run'] ?? false);
        $this->baseUrls = array_values(array_filter(array_map(
            static fn($u) => rtrim(strtolower((string)$u), '/'), $options['base_urls'] ?? [])));
        $this->defaultAuthor = (string)($options['author'] ?? 'typemill-import');
        $this->prefix = PathGuard::normalize((string)($options['target'] ?? ''));
        $this->allowSvg = (bool)($options['allow_svg'] ?? false);
        $this->maxBytes = (int)($options['max_bytes'] ?? 10 * 1024 * 1024);
        $this->report = new ImportReport();
        // non-image files linked from pages (media/files/…) become page attachments
        $this->media = ($options['attachments'] ?? true) === false ? null
            : ($media ?? new MediaStore($repo, $this->maxBytes, $this->allowSvg,
                (int)($options['attachment_max_bytes'] ?? 20 * 1024 * 1024), $options['attachment_types'] ?? null));
        if ($this->media !== null && !$this->media->attachmentsEnabled()) {
            $this->media = null;
        }
    }

    /** Typemill site settings (title, author, language …) — empty when not found. */
    public static function settings(string $source): array
    {
        $file = \Pdocu\Util\Paths::norm($source) . '/settings/settings.yaml';
        return is_file($file) ? self::yaml($file) : [];
    }

    public function run(): ImportReport
    {
        if ($this->prefix !== '' && !$this->repo->folderExists($this->prefix)) {
            $this->ensureFolderChain($this->prefix);
        }
        // pass 1: structure and URL map (needed before links can be rewritten)
        $this->scan($this->content, $this->prefix, '');
        // pass 2: write folders, then pages
        foreach ($this->items as $it) {
            if ($it['kind'] === 'folder') {
                $this->writeFolder($it);
            }
        }
        foreach ($this->items as $it) {
            if ($it['kind'] !== 'folder') {
                $this->writePage($it);
            }
        }
        return $this->report;
    }

    // ------------------------------------------------------------------ scan

    private function scan(string $dir, string $dstFolder, string $urlFolder): void
    {
        $entries = array_values(array_filter(scandir($dir) ?: [], static fn($e) => $e[0] !== '.'));
        natcasesort($entries);
        $taken = [];
        $position = 0;

        $folders = [];
        $pages = [];
        foreach ($entries as $e) {
            $full = $dir . '/' . $e;
            if (is_dir($full)) {
                $folders[] = $e;
                continue;
            }
            $ext = strtolower(pathinfo($e, PATHINFO_EXTENSION));
            $base = pathinfo($e, PATHINFO_FILENAME);
            if ($ext === 'md' || ($ext === 'txt' && !is_file($dir . '/' . $base . '.md'))) {
                $pages[$base] = $e;
            }
        }

        // folder landing page
        if (isset($pages['index'])) {
            $this->items[] = ['src' => $dir . '/' . $pages['index'], 'dst' => PathGuard::join($dstFolder, PageRepository::INDEX),
                'kind' => 'index', 'order' => 0, 'title' => ''];
            unset($pages['index']);
        }
        $taken[PageRepository::INDEX] = true;
        $taken[PageRepository::MEDIA_DIR] = true;

        // Typemill orders folders and pages together by their prefix
        $all = [];
        foreach ($folders as $f) {
            $all[$f] = 'folder';
        }
        foreach ($pages as $base => $file) {
            $all[$base] = $file;
        }
        uksort($all, 'strnatcasecmp');

        foreach ($all as $name => $what) {
            $position++;
            $clean = self::stripPrefix($name);
            $slug = PathGuard::slugify($clean);
            $unique = $slug;
            for ($i = 2; isset($taken[$unique]); $i++) {
                $unique = $slug . '-' . $i;
            }
            $taken[$unique] = true;
            if ($unique !== $slug) {
                $this->report->warn("renamed '$name' to '$unique' (name already used in this folder)");
            }
            $dst = PathGuard::join($dstFolder, $unique);
            $url = ltrim($urlFolder . '/' . self::typemillSlug($clean), '/');
            $this->mapUrl($url, $dst);

            if ($what === 'folder') {
                $this->items[] = ['src' => $dir . '/' . $name, 'dst' => $dst, 'kind' => 'folder', 'order' => $position * 10,
                    'title' => self::humanize($clean)];
                $this->scan($dir . '/' . $name, $dst, $url);
            } else {
                $this->items[] = ['src' => $dir . '/' . $what, 'dst' => $dst, 'kind' => 'page', 'order' => $position * 10, 'title' => ''];
            }
        }
    }

    private function mapUrl(string $typemillUrl, string $pdocuPath): void
    {
        $k = self::urlKey($typemillUrl);
        $this->urlMap[$k] ??= $pdocuPath;
        // also accept the already-slugified form (links written by hand)
        $alt = implode('/', array_map([PathGuard::class, 'slugify'], array_filter(explode('/', $k), 'strlen')));
        $this->urlMap[$alt] ??= $pdocuPath;
    }

    private static function urlKey(string $url): string
    {
        return trim(mb_strtolower(rawurldecode($url)), '/');
    }

    /** "01-Getting Started" → "Getting Started"; "202301011230-news" → "news" */
    public static function stripPrefix(string $name): string
    {
        $s = preg_replace('/^\d+[-_ ]/', '', $name) ?? $name;
        return $s === '' ? $name : $s;
    }

    /** Typemill's own URL slug of a (prefix-free) name. */
    private static function typemillSlug(string $name): string
    {
        return mb_strtolower(str_replace(' ', '-', trim($name)));
    }

    private static function humanize(string $name): string
    {
        $s = trim(str_replace(['-', '_'], ' ', $name));
        return $s === '' ? $name : mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }

    // ----------------------------------------------------------------- write

    private function ensureFolderChain(string $path): void
    {
        $acc = '';
        foreach (explode('/', $path) as $seg) {
            $acc = PathGuard::join($acc, $seg);
            if (!$this->repo->folderExists($acc)) {
                $m = new FolderMeta();
                $m->title = self::humanize($seg);
                if (!$this->dryRun) {
                    $this->repo->createFolder($acc, $m);
                }
                $this->report->folders++;
            }
        }
    }

    /** @param array{src:string,dst:string,kind:string,order:int,title:string} $it */
    private function writeFolder(array $it): void
    {
        $exists = $this->repo->folderExists($it['dst']);
        if ($exists && $this->repo->pageExists($it['dst'])) {
            $this->report->warn("skipped folder {$it['dst']}: a page with this name exists");
            return;
        }
        $meta = $exists ? $this->repo->folderMeta($it['dst']) : new FolderMeta();
        if (!$exists || $this->overwrite || $meta->title === '') {
            $y = self::meta($it['src'] . '/index.yaml');
            $meta->title = self::firstString($y, ['navtitle', 'title']) ?? self::headingOf($it['src'] . '/index.md') ?? $it['title'];
            $meta->order = $it['order'];
        }
        if (!$this->dryRun) {
            if ($exists) {
                $this->repo->saveFolderMeta($it['dst'], $meta);
            } else {
                $this->repo->createFolder($it['dst'], $meta);
            }
        }
        $this->report->folders++;
    }

    /** @param array{src:string,dst:string,kind:string,order:int,title:string} $it */
    private function writePage(array $it): void
    {
        $dst = $it['dst'];
        if ($this->repo->pageExists($dst) && !$this->overwrite) {
            $this->report->skipped[] = $dst;
            return;
        }
        if ($it['kind'] === 'page' && $this->repo->folderExists($dst)) {
            $this->report->warn("skipped page $dst: a folder with this name exists");
            return;
        }

        $isDraft = str_ends_with(strtolower($it['src']), '.txt');
        $raw = (string)file_get_contents($it['src']);
        $markdown = $isDraft ? self::draftText($raw) : $raw;
        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
        if (str_starts_with($markdown, "\xEF\xBB\xBF")) {
            $markdown = substr($markdown, 3);
        }
        if (!$isDraft && is_file(substr($it['src'], 0, -3) . '.txt')) {
            $this->report->warn("$dst: unpublished Typemill changes (.txt) were not imported");
        }

        $y = self::meta(preg_replace('/\.(md|txt)$/i', '.yaml', $it['src']) ?? '');
        [$heading, $markdown] = self::takeTitleHeading($markdown);
        $folder = PathGuard::parent($dst);
        $this->pageAttachments = [];
        $markdown = $this->convert($markdown, $folder, $dst);

        $d = new Descriptor();
        $d->title = self::firstString($y, ['navtitle', 'title']) ?? $heading ?? self::humanize(PathGuard::basename($dst));
        if ($it['kind'] === 'index') {
            // landing pages are ordered by their folder
            $d->order = 100;
        } else {
            $d->order = $it['order'];
        }
        $tags = $y['tags'] ?? $y['keywords'] ?? [];
        if (is_string($tags) || is_array($tags)) {
            $d->setTags(is_array($tags) ? array_filter($tags, 'is_scalar') : $tags);
        }
        $author = self::firstString($y, ['author', 'owner']) ?? $this->defaultAuthor;
        $mtime = gmdate('Y-m-d\TH:i:s\Z', (int)filemtime($it['src']));
        $d->createdBy = $author;
        $d->createdAt = self::date($y['created'] ?? null, $y['time'] ?? null) ?? $mtime;
        $d->modifiedBy = $author;
        $d->modifiedAt = self::date($y['modified'] ?? null, null) ?? $mtime;
        $d->revision = 1;
        $d->status = $isDraft ? 'draft' : 'published';
        $d->comment = 'Imported from Typemill';
        foreach ($this->pageAttachments as $a) {
            $d->attachments[] = ['file' => $a['file'], 'name' => $a['name'], 'size' => $a['size'],
                'by' => $author, 'at' => gmdate('Y-m-d\TH:i:s\Z', (int)filemtime($a['src']))];
        }

        if (!$this->dryRun) {
            $this->repo->save(new Page($dst, $markdown, $d));
        }
        $this->report->pages++;
        if ($isDraft) {
            $this->report->drafts++;
        }
    }

    // --------------------------------------------------------------- convert

    /** Converts Typemill markdown to pdocu markdown (outside of code blocks). */
    public function convert(string $md, string $folder, string $pagePath): string
    {
        $out = [];
        $buffer = [];
        $fence = null;
        $flush = function () use (&$buffer, &$out, $folder, $pagePath) {
            if ($buffer !== []) {
                $out[] = $this->convertText(implode("\n", $buffer), $folder, $pagePath);
                $buffer = [];
            }
        };
        foreach (explode("\n", $md) as $line) {
            if ($fence === null && preg_match('/^\s{0,3}(`{3,}|~{3,})/', $line, $m)) {
                $flush();
                $fence = $m[1];
                $out[] = $line;
            } elseif ($fence !== null) {
                $out[] = $line;
                if (preg_match('/^\s{0,3}' . preg_quote($fence[0], '/') . '{' . strlen($fence) . ',}\s*$/', $line)) {
                    $fence = null;
                }
            } else {
                $buffer[] = $line;
            }
        }
        $flush();
        return trim(implode("\n", $out)) . "\n";
    }

    private function convertText(string $text, string $folder, string $page): string
    {
        // table of contents marker (pdocu builds its own)
        $text = preg_replace('/^\s*\[TOC\]\s*$/mi', '', $text) ?? $text;
        // notices: "! text" … "!!!! text" → blockquote
        $text = preg_replace('/^!{1,4}[ \t]+/m', '> ', $text) ?? $text;
        // heading attributes "## Title {#id .class}"
        $text = preg_replace('/^(#{1,6}[ \t].*?)[ \t]*\{[#.][^}\n]*\}[ \t]*$/m', '$1', $text) ?? $text;
        // attribute lists after images/links "](…){.center width=300}"
        $text = preg_replace('/(\]\([^)\n]*\))\{[^}\n]*\}/', '$1', $text) ?? $text;
        // shortcodes [:name … :]
        $text = preg_replace_callback('/\[:\s*([a-z0-9_-]+).*?:\]/is', function (array $m) use ($page) {
            $this->report->warn("$page: removed Typemill shortcode [:{$m[1]} …:]");
            return '';
        }, $text) ?? $text;

        // inline links and images: [text](url "title") / ![alt](url)
        $text = preg_replace_callback('/(!?)\[((?:[^\[\]]|\[[^\[\]]*\])*)\]\(\s*<?([^)\s>]*)>?((?:\s+"[^"]*"|\s+\'[^\']*\')?)\s*\)/',
            fn(array $m) => $m[1] . '[' . $m[2] . '](' . $this->rewriteUrl($m[3], $m[1] === '!', $folder, $page) . $m[4] . ')', $text) ?? $text;
        // reference definitions: [id]: url
        $text = preg_replace_callback('/^([ \t]{0,3}\[[^\]\n]+\]:[ \t]*)<?(\S+?)>?(?=\s|$)/m',
            fn(array $m) => $m[1] . $this->rewriteUrl($m[2], self::isImagePath($m[2]), $folder, $page), $text) ?? $text;
        // raw HTML <img src> / <a href>
        $text = preg_replace_callback('/(<(img|a)\b[^>]*?\s(src|href)=)(["\'])(.*?)\4/i',
            fn(array $m) => $m[1] . $m[4] . htmlspecialchars($this->rewriteUrl(html_entity_decode($m[5]), strtolower($m[2]) === 'img', $folder, $page), ENT_QUOTES) . $m[4], $text) ?? $text;

        return preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
    }

    private static function isImagePath(string $url): bool
    {
        return in_array(strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION)), self::IMAGE_EXT, true);
    }

    private function rewriteUrl(string $url, bool $isImage, string $folder, string $page): string
    {
        if ($url === '' || str_starts_with($url, '#') || str_starts_with($url, 'mailto:')) {
            return $url;
        }
        $local = $url;
        foreach ($this->baseUrls as $base) {
            if (str_starts_with(strtolower($local), $base . '/') || strtolower($local) === $base) {
                $local = substr($local, strlen($base)) ?: '/';
                break;
            }
        }
        if (preg_match('#^([a-z][a-z0-9+.-]*:|//)#i', $local)) {
            return $url;                                        // external
        }
        $fragment = '';
        if (($p = strpos($local, '#')) !== false) {
            $fragment = substr($local, $p);
            $local = substr($local, 0, $p);
        }
        $local = preg_replace('/\?.*$/', '', $local) ?? $local;
        $path = ltrim($local, '/');
        if (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }

        // media/live/x.png, media/original/…, media/files/…
        if (preg_match('#^media/(live|original|thumbs|files|tmp)/(.+)$#i', $path, $m)) {
            $copied = $this->copyMedia(rawurldecode($m[2]), strtolower($m[1]), $folder, $page);
            if ($copied !== null) {
                return PageRepository::MEDIA_DIR . '/' . $copied;
            }
            // keep pointing at the old site when we know where it is
            return $this->baseUrls !== [] ? $this->baseUrls[0] . '/' . $path : $url;
        }
        if ($isImage) {
            $this->report->warn("$page: image not found in Typemill media: $url");
            return $url;
        }

        $key = self::urlKey(preg_replace('/\.md$/i', '', $path) ?? $path);
        if ($key === '' || $key === 'index') {
            return '/' . $this->prefix . $fragment;
        }
        if (isset($this->urlMap[$key])) {
            $target = $this->urlMap[$key];
            if (PathGuard::basename($target) === PageRepository::INDEX) {
                $target = PathGuard::parent($target);
            }
            return '/' . $target . $fragment;
        }
        $this->report->warn("$page: link target not found: $url");
        return $url;
    }

    /** Copies a Typemill media file into "<folder>/_media/"; returns the new file name or null. */
    private function copyMedia(string $file, string $kind, string $folder, string $page): ?string
    {
        if (str_contains($file, '..') || str_contains($file, "\0")) {
            return null;
        }
        $candidates = array_unique([$kind, 'live', 'original', 'files']);
        $src = null;
        foreach ($candidates as $c) {
            $f = $this->mediaRoot . '/' . $c . '/' . $file;
            if (is_file($f)) {
                $src = $f;
                break;
            }
        }
        if ($src === null) {
            $this->report->warn("$page: media file missing: media/$kind/$file");
            return null;
        }
        $doneKey = $folder . '|' . $src;
        if (isset($this->mediaDone[$doneKey])) {
            return $this->mediaDone[$doneKey];
        }

        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $data = (string)file_get_contents($src);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data) ?: '';
        if (!in_array($ext, self::IMAGE_EXT, true)) {
            return $this->importAttachment($src, $file, $data, $folder, $page);
        }
        if (!in_array($mime, self::IMAGE_MIME, true)) {
            $this->report->warn("$page: not a valid image, not imported: media/$kind/$file");
            $this->report->unsupportedFiles++;
            return null;
        }
        if (strlen($data) > $this->maxBytes) {
            $this->report->warn("$page: image larger than the upload limit, not imported: $file");
            return null;
        }
        if ($ext === 'svg') {
            if (!$this->allowSvg || preg_match('/<script|on[a-z]+\s*=|javascript:|<foreignObject|<!ENTITY/i', $data)) {
                $this->report->warn("$page: SVG not imported (SVG disabled or active content): $file");
                return null;
            }
        } elseif (@getimagesizefromstring($data) === false) {
            $this->report->warn("$page: not a valid image: $file");
            return null;
        }

        $base = PathGuard::slugify(pathinfo($file, PATHINFO_FILENAME));
        $name = $base . '.' . $ext;
        $dir = $this->repo->mediaDir($folder);
        for ($i = 2; isset($this->mediaNames[$folder][$name]) || (!$this->overwrite && is_file($dir . '/' . $name) && !isset($this->mediaNames[$folder][$name])); $i++) {
            $name = $base . '-' . $i . '.' . $ext;
        }
        PathGuard::assertMediaFile($name);
        $this->mediaNames[$folder][$name] = true;
        if (!$this->dryRun) {
            AtomicFile::write($dir . '/' . $name, $data);
        }
        $this->report->media++;
        return $this->mediaDone[$doneKey] = $name;
    }

    /**
     * Stores a linked non-image file as attachment of the current page (same type and content
     * checks as uploads) and returns its name in _media/, or null (the link then keeps pointing
     * at the old site).
     */
    private function importAttachment(string $src, string $file, string $data, string $folder, string $page): ?string
    {
        if ($this->media === null) {
            $this->report->warn("$page: attachments are not imported, kept as link: $file");
            $this->report->unsupportedFiles++;
            return null;
        }
        $key = $folder . '|' . $src;
        if (!isset($this->attachmentDone[$key])) {
            try {
                $a = $this->media->storeAttachmentData($folder, basename($file), $data, null, !$this->dryRun);
            } catch (RuntimeException | \Pdocu\Content\InvalidPathException $e) {
                $this->report->warn("$page: attachment not imported (" . $e->getMessage() . "): $file");
                $this->report->unsupportedFiles++;
                return null;
            }
            $this->attachmentDone[$key] = $a + ['src' => $src];
            $this->report->attachments++;
        }
        $a = $this->attachmentDone[$key];
        $this->pageAttachments[$a['file']] = $a;
        return $a['file'];
    }

    // --------------------------------------------------------------- helpers

    /** Typemill .txt drafts are a JSON list of markdown blocks (older versions: plain text). */
    private static function draftText(string $raw): string
    {
        $j = json_decode($raw, true);
        if (is_array($j)) {
            return implode("\n\n", array_map(static fn($b) => is_string($b) ? $b : '', $j));
        }
        return $raw;
    }

    /** @return array{0:?string,1:string} first "# heading" (removed from the text) */
    private static function takeTitleHeading(string $md): array
    {
        if (preg_match('/\A\s*#[ \t]+(.+?)[ \t]*#*[ \t]*(?:\{[^}]*\})?[ \t]*(?:\n|\z)/', $md, $m)) {
            return [trim($m[1]), substr($md, strlen($m[0]))];
        }
        if (preg_match('/\A\s*([^\n]+)\n=+[ \t]*(?:\n|\z)/', $md, $m)) {
            return [trim($m[1]), substr($md, strlen($m[0]))];
        }
        return [null, $md];
    }

    private static function headingOf(string $file): ?string
    {
        return is_file($file) ? self::takeTitleHeading(str_replace("\r\n", "\n", (string)file_get_contents($file)))[0] : null;
    }

    /** Page meta: Typemill stores it below "meta:" in the .yaml next to the page. */
    private static function meta(string $file): array
    {
        if ($file === '' || !is_file($file)) {
            return [];
        }
        $y = self::yaml($file);
        return is_array($y['meta'] ?? null) ? $y['meta'] + $y : $y;
    }

    private static function yaml(string $file): array
    {
        try {
            // no objects, no custom tags: plain data only
            $y = Yaml::parse((string)file_get_contents($file), 0);
        } catch (ParseException) {
            return [];
        }
        return is_array($y) ? $y : [];
    }

    private static function firstString(array $a, array $keys): ?string
    {
        foreach ($keys as $k) {
            if (isset($a[$k]) && is_scalar($a[$k]) && trim((string)$a[$k]) !== '') {
                return mb_substr(trim((string)$a[$k]), 0, 200);
            }
        }
        return null;
    }

    /** "2023-05-01" + "12-30-00" → "2023-05-01T12:30:00Z" */
    private static function date(mixed $date, mixed $time): ?string
    {
        if (is_int($date)) {
            // unquoted YAML dates are parsed to timestamps
            $date = gmdate('Y-m-d', $date);
        }
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}/', $date)) {
            return null;
        }
        $t = is_string($time) && preg_match('/^(\d{1,2})[-:](\d{2})(?:[-:](\d{2}))?$/', $time, $m)
            ? sprintf('%02d:%02d:%02d', $m[1], $m[2], $m[3] ?? 0) : null;
        $ts = strtotime(substr($date, 0, 10) . ' ' . ($t ?? (strlen($date) > 10 ? substr($date, 11) : '00:00:00')) . ' UTC');
        return $ts === false ? null : gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    // ----------------------------------------------------------------- users

    /**
     * Imports Typemill accounts (settings/users/*.yaml) as local pdocu users.
     * Typemill stores PHP password_hash() values, so the existing passwords keep working.
     * The accounts get no installation-wide role: "roles" holds the Typemill role mapped to a site role,
     * for the role mapping of the site the content goes into.
     * @return array{created:list<string>,skipped:list<string>,roles:array<string,string>}
     */
    public static function importUsers(string $source, LocalUserStore $store, bool $dryRun = false): array
    {
        $dir = \Pdocu\Util\Paths::norm($source) . '/settings/users';
        $out = ['created' => [], 'skipped' => [], 'roles' => []];
        foreach (glob($dir . '/*.yaml') ?: [] as $file) {
            $y = self::yaml($file);
            $name = LocalUserStore::normalizeName((string)($y['username'] ?? pathinfo($file, PATHINFO_FILENAME)));
            if (!LocalUserStore::validName($name) || $store->get($name) !== null) {
                $out['skipped'][] = $name;
                continue;
            }
            $u = new LocalUser($name);
            $role = self::mapRole((string)($y['userrole'] ?? ''));
            $u->email = is_string($y['email'] ?? null) && filter_var($y['email'], FILTER_VALIDATE_EMAIL) ? $y['email'] : '';
            $first = is_string($y['firstname'] ?? null) ? $y['firstname'] : '';
            $last = is_string($y['lastname'] ?? null) ? $y['lastname'] : '';
            $u->displayName = mb_substr(trim($first . ' ' . $last), 0, 120);
            $hash = is_string($y['password'] ?? null) ? $y['password'] : '';
            if ($hash !== '' && password_get_info($hash)['algoName'] !== 'unknown') {
                $u->passwordHash = $hash;                  // bcrypt/argon2 — verified by password_verify()
            } else {
                // unknown format: random password, the user has to get a new one from an admin
                $store->setPassword($u, LocalUserStore::generatePassword());
                $u->mustChange = true;
            }
            $u->created = gmdate('Y-m-d\TH:i:s\Z');
            if (!$dryRun) {
                $store->save($u);
            }
            $out['created'][] = $name . ' (' . $role . ')';
            $out['roles'][$name] = $role;
        }
        return $out;
    }

    public static function mapRole(string $typemillRole): string
    {
        return match (strtolower($typemillRole)) {
            'administrator', 'admin' => Role::ADMIN,
            'manager', 'editor', 'author', 'contributor' => Role::EDITOR,
            default => Role::READER,
        };
    }
}
