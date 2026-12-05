<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\Acl;
use Pdocu\Content\InvalidPathException;
use Pdocu\Content\LinkRewriter;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\Content\TextBlocks;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Site\SiteContext;
use Pdocu\Site\SiteServices;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Site admin tools for the content: recycle bin, page templates and snippets,
 * find & replace across the site, and the reports (links, review dates, usage).
 */
final class ContentAdminController extends BaseController
{
    private const MAX_REPLACE_PAGES = 500;

    public function __construct(
        private readonly SiteContext $ctx,
        private readonly SiteServices $svc,
        private readonly Acl $acl,
        private readonly View $view,
        private readonly Translator $t,
    ) {
        parent::__construct($ctx->linkBase());
    }

    private function guard(ServerRequestInterface $req): void
    {
        if (!$this->acl->isAdmin($this->user($req))) {
            $this->deny($req, $this->t->t('err_admin_only'));
        }
    }

    private function site(): \Pdocu\Site\Site
    {
        return $this->ctx->site();
    }

    private function repo(): PageRepository
    {
        return $this->svc->repo($this->site());
    }

    // --- Recycle bin -------------------------------------------------------------------

    public function trash(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $history = $this->svc->history($this->site());
        $trashed = $this->svc->trash($this->site())->all();
        $inTrash = array_flip(array_column($trashed, 'path'));
        // pages deleted before the recycle bin existed: only their history is left
        $older = [];
        foreach ($history->allPaths() as $p) {
            if (!$this->repo()->pageExists($p) && !isset($inTrash[$p])) {
                $revs = $history->list($p);
                $older[] = ['path' => $p, 'title' => $revs[0]['descriptor']->title ?? $p, 'last' => $revs[0]['id'] ?? ''];
            }
        }
        return $this->view->render($req, $res, 'admin/trash.twig', ['items' => $trashed, 'older' => $older]);
    }

    public function trashAction(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $trash = $this->svc->trash($this->site());
        $id = $this->str($b, 'id');
        switch ($this->str($b, 'action')) {
            case 'restore':
                try {
                    $paths = $trash->restore($id, $this->repo());
                } catch (InvalidPathException $e) {
                    View::flash('error', $this->t->t($e->getMessage() === 'exists' ? 'err_restore_exists'
                        : ($e->getMessage() === 'parent' ? 'err_restore_parent' : 'err_restore')));
                    return $this->redirect($res, '/admin/trash');
                }
                $writer = $this->svc->writer($this->site());
                foreach ($paths as $p) {
                    if (($page = $this->repo()->load($p)) !== null) {
                        $writer->index($page);
                    }
                }
                \Pdocu\Ops\GitSync::markDirty($this->site()->id);
                $this->audit($req, 'trash.restore', ['path' => $paths[0] ?? '', 'pages' => count($paths)]);
                View::flash('success', $this->t->t('restored_from_trash'));
                break;
            case 'purge':
                $trash->purge($id);
                $this->audit($req, 'trash.purge', ['id' => $id]);
                View::flash('success', $this->t->t('deleted'));
                break;
            case 'empty':
                $n = 0;
                foreach ($trash->all() as $i) {
                    $trash->purge($i['id']);
                    $n++;
                }
                $this->audit($req, 'trash.empty', ['items' => $n]);
                View::flash('success', $this->t->t('trash_emptied'));
                break;
        }
        return $this->redirect($res, '/admin/trash');
    }

    // --- Templates & snippets ----------------------------------------------------------

    private function blocks(string $kind): TextBlocks
    {
        return $kind === 'snippet' ? $this->svc->snippets($this->site()) : $this->svc->templates($this->site(), $this->t->lang());
    }

    public function blocksIndex(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        return $this->view->render($req, $res, 'admin/blocks.twig', [
            'templates' => $this->blocks('template')->all(),
            'snippets' => $this->blocks('snippet')->all(),
        ]);
    }

    public function blockForm(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $q = $req->getQueryParams();
        $kind = ($q['kind'] ?? '') === 'snippet' ? 'snippet' : 'template';
        $name = is_string($q['name'] ?? null) ? $q['name'] : '';
        $blocks = $this->blocks($kind);
        $meta = $name !== '' ? $blocks->meta($name) : null;
        return $this->view->render($req, $res, 'admin/block_edit.twig', [
            'kind' => $kind,
            'name' => $name,
            'is_new' => $name === '' || ($meta !== null && !$meta['own'] && !$meta['builtin']),
            'meta' => $meta,
            'text' => $name !== '' ? ($blocks->get($name) ?? '') : ($kind === 'template' ? "# {{title}}\n\n" : ''),
        ]);
    }

    public function blockSave(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $kind = $this->str($b, 'kind') === 'snippet' ? 'snippet' : 'template';
        $title = mb_substr($this->str($b, 'title'), 0, 120);
        $name = $this->str($b, 'name');
        $name = $name !== '' ? PathGuard::slugify($name) : PathGuard::slugify($title);
        $text = is_string($b['text'] ?? null) ? self::utf8((string)$b['text']) : '';
        if (!TextBlocks::validName($name) || strlen($text) > 1_000_000) {
            View::flash('error', $this->t->t('err_block_name'));
            return $this->redirect($res, '/admin/templates/edit?kind=' . $kind);
        }
        $this->blocks($kind)->save($name, $title !== '' ? $title : $name, mb_substr($this->str($b, 'description'), 0, 300), $text);
        $this->audit($req, $kind . '.save', ['name' => $name]);
        View::flash('success', $this->t->t('saved'));
        return $this->redirect($res, '/admin/templates');
    }

    public function blockDelete(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $kind = $this->str($b, 'kind') === 'snippet' ? 'snippet' : 'template';
        $name = $this->str($b, 'name');
        $this->blocks($kind)->delete($name);
        $this->audit($req, $kind . '.delete', ['name' => $name]);
        View::flash('success', $this->t->t('deleted'));
        return $this->redirect($res, '/admin/templates');
    }

    // --- Find & replace ----------------------------------------------------------------

    /**
     * @return \Closure(string):array{0:string,1:int}|null replacement function, null = invalid pattern
     */
    private static function replacer(string $find, string $with, bool $regex, bool $case): ?\Closure
    {
        if ($find === '') {
            return null;
        }
        if ($regex) {
            $pattern = '~' . str_replace('~', '\~', $find) . '~u' . ($case ? '' : 'i');
            if (@preg_match($pattern, '') === false) {
                return null;
            }
            return static function (string $s) use ($pattern, $with): array {
                $n = 0;
                $out = preg_replace($pattern, $with, $s, -1, $n);
                return [$out ?? $s, $out === null ? 0 : $n];
            };
        }
        return static function (string $s) use ($find, $with, $case): array {
            $n = 0;
            $out = $case ? str_replace($find, $with, $s, $n) : str_ireplace($find, $with, $s, $n);
            return [$out, $n];
        };
    }

    public function replaceForm(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $q = $req->getQueryParams();
        $find = is_string($q['find'] ?? null) ? mb_substr($q['find'], 0, 500) : '';
        $with = is_string($q['with'] ?? null) ? mb_substr($q['with'], 0, 2000) : '';
        $regex = ($q['regex'] ?? '') === '1';
        $case = ($q['case'] ?? '') === '1';
        $folder = is_string($q['folder'] ?? null) ? trim($q['folder'], '/') : '';
        $results = null;
        $error = null;
        if ($find !== '') {
            $fn = self::replacer($find, $with, $regex, $case);
            if ($fn === null) {
                $error = $this->t->t('err_regex');
            } else {
                $results = $this->matches($fn, $find, $regex, $case, $folder);
            }
        }
        return $this->view->render($req, $res, 'admin/replace.twig', [
            'find' => $find, 'with' => $with, 'regex' => $regex, 'case' => $case, 'folder' => $folder,
            'results' => $results, 'error' => $error,
        ]);
    }

    /** @return list<array{path:string,title:string,count:int,samples:list<array{0:string,1:string,2:string}>}> */
    private function matches(\Closure $fn, string $find, bool $regex, bool $case, string $folder): array
    {
        $out = [];
        $pattern = $regex ? '~' . str_replace('~', '\~', $find) . '~u' . ($case ? '' : 'i') : '~' . preg_quote($find, '~') . '~u' . ($case ? '' : 'i');
        try {
            $paths = $this->repo()->allPagePaths($folder !== '' ? PathGuard::normalize($folder) : '');
        } catch (InvalidPathException) {
            $paths = [];
        }
        foreach ($paths as $p) {
            $page = $this->repo()->load($p);
            if ($page === null) {
                continue;
            }
            [, $n] = $fn($page->markdown);
            if ($n === 0) {
                continue;
            }
            $samples = [];
            if (preg_match_all($pattern, $page->markdown, $m, PREG_OFFSET_CAPTURE) && $m[0] !== []) {
                foreach (array_slice($m[0], 0, 3) as [$text, $off]) {
                    $before = substr($page->markdown, max(0, $off - 50), min(50, $off));
                    $after = substr($page->markdown, $off + strlen($text), 50);
                    $samples[] = [mb_scrub($before), $text, mb_scrub($after)];
                }
            }
            $out[] = ['path' => $p, 'title' => $page->title(), 'count' => $n, 'samples' => $samples];
            if (count($out) >= self::MAX_REPLACE_PAGES) {
                break;
            }
        }
        return $out;
    }

    public function replaceApply(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $find = mb_substr((string)($b['find'] ?? ''), 0, 500);
        $with = mb_substr((string)($b['with'] ?? ''), 0, 2000);
        $regex = $this->str($b, 'regex') === '1';
        $case = $this->str($b, 'case') === '1';
        $fn = self::replacer($find, $with, $regex, $case);
        $selected = array_filter((array)($b['pages'] ?? []), 'is_string');
        if ($fn === null || $selected === []) {
            View::flash('error', $this->t->t($fn === null ? 'err_regex' : 'replace_none_selected'));
            return $this->redirect($res, '/admin/replace');
        }
        @set_time_limit(300);
        $user = $this->user($req);
        $locks = $this->svc->locks($this->site());
        $writer = $this->svc->writer($this->site());
        $done = 0;
        $skipped = [];
        foreach (array_slice($selected, 0, self::MAX_REPLACE_PAGES) as $p) {
            try {
                $p = PathGuard::normalize($p);
            } catch (InvalidPathException) {
                continue;
            }
            $page = $this->repo()->load($p);
            if ($page === null) {
                continue;
            }
            if ($locks->isLockedByOther($p, $user->name)) {
                $skipped[] = $p;
                continue;
            }
            [$md, $n] = $fn($page->markdown);
            if ($n === 0 || $md === $page->markdown) {
                continue;
            }
            $page->markdown = $md;
            $page->descriptor->comment = mb_substr($this->t->t('replace_comment', ['find' => $find, 'with' => $with]), 0, 500);
            $writer->commit($page, $user->name);
            $done++;
        }
        $this->audit($req, 'content.replace', ['find' => mb_substr($find, 0, 100), 'pages' => $done]);
        View::flash('success', $this->t->t('replace_done', ['count' => $done]));
        if ($skipped !== []) {
            View::flash('error', $this->t->t('replace_skipped', ['pages' => implode(', ', $skipped)]));
        }
        return $this->redirect($res, '/admin/replace');
    }

    // --- Reports -----------------------------------------------------------------------

    public function reports(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $q = $req->getQueryParams();
        $tab = in_array($q['tab'] ?? '', ['links', 'review', 'usage', 'contrib'], true) ? (string)$q['tab'] : 'links';
        $data = match ($tab) {
            'links' => $this->linkReport(),
            'review' => $this->reviewReport((int)($q['days'] ?? 30), (int)($q['stale'] ?? 12)),
            'usage' => $this->usageReport((int)($q['days'] ?? 30), ($q['all'] ?? '') === '1'),
            'contrib' => $this->contributionReport((int)($q['days'] ?? 30)),
        };
        return $this->view->render($req, $res, 'admin/reports.twig', ['tab' => $tab] + $data);
    }

    /** Broken internal links, pages nothing links to, files in _media nothing uses. */
    public function linkReport(): array
    {
        $repo = $this->repo();
        $pages = $repo->allPagePaths();
        $inbound = array_fill_keys($pages, 0);
        $broken = [];
        $usedMedia = [];
        foreach ($pages as $p) {
            $page = $repo->load($p);
            if ($page === null) {
                continue;
            }
            $folder = PathGuard::parent($p);
            foreach ($page->descriptor->attachments as $a) {
                $usedMedia[PathGuard::join($folder, PageRepository::MEDIA_DIR, $a['file'])] = true;
            }
            foreach (LinkRewriter::targets($page->markdown, $folder) as $l) {
                if ($l['kind'] === 'media') {
                    $usedMedia[$l['target']] = true;
                    if (!self::mediaFileExists($repo, $l['target'])) {
                        $broken[] = ['path' => $p, 'title' => $page->title(), 'url' => $l['url'], 'kind' => 'media'];
                    }
                    continue;
                }
                $t = $l['target'];
                if (!PathGuard::isValid($t)) {
                    $broken[] = ['path' => $p, 'title' => $page->title(), 'url' => $l['url'], 'kind' => 'page', 'moved' => null];
                    continue;
                }
                if ($repo->pageExists($t)) {
                    $inbound[$t] = ($inbound[$t] ?? 0) + ($t === $p ? 0 : 1);
                } elseif ($repo->folderExists($t)) {
                    $idx = PathGuard::join($t, PageRepository::INDEX);
                    if (isset($inbound[$idx]) && $idx !== $p) {
                        $inbound[$idx]++;
                    }
                } else {
                    $broken[] = ['path' => $p, 'title' => $page->title(), 'url' => $l['url'], 'kind' => 'page',
                        'moved' => $this->svc->redirects($this->site())->resolve($t)];
                }
            }
        }
        $orphans = [];
        foreach ($inbound as $p => $n) {
            if ($n === 0 && PathGuard::basename((string)$p) !== PageRepository::INDEX) {
                $orphans[] = ['path' => (string)$p, 'title' => $repo->titleOf((string)$p)];
            }
        }
        $unused = [];
        $this->walkMedia('', function (string $folder, string $file, int $size) use (&$unused, $usedMedia) {
            $key = PathGuard::join($folder, PageRepository::MEDIA_DIR, $file);
            if (!isset($usedMedia[$key])) {
                $unused[] = ['folder' => $folder, 'file' => $file, 'size' => $size];
            }
        });
        return ['broken' => $broken, 'orphans' => $orphans, 'unused' => $unused, 'page_count' => count($pages)];
    }

    /**
     * "guides/_media/x.png" exists? (fsPath() takes page and folder paths only: "_media" is not a
     * valid page path segment)
     */
    public static function mediaFileExists(PageRepository $repo, string $target): bool
    {
        if (!preg_match('#^(?:(.*)/)?' . PageRepository::MEDIA_DIR . '/([^/]+)$#', $target, $m)) {
            return false;
        }
        try {
            return is_file($repo->mediaDir($m[1] ?? '') . '/' . $m[2]);
        } catch (InvalidPathException) {
            return false;
        }
    }

    private function walkMedia(string $folder, callable $fn, int $depth = 0): void
    {
        if ($depth > 20) {
            return;
        }
        $dir = $this->repo()->mediaDir($folder);
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $f) {
            if ($f[0] !== '.' && is_file($dir . '/' . $f)) {
                $fn($folder, $f, (int)filesize($dir . '/' . $f));
            }
        }
        foreach ($this->repo()->children($folder) as $c) {
            if ($c['type'] === 'folder') {
                $this->walkMedia($c['path'], $fn, $depth + 1);
            }
        }
    }

    /** POST /admin/reports/media — deletes unused media files (moved to the recycle bin? no: they are not pages). */
    public function deleteMedia(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $report = $this->linkReport();
        $allowed = [];
        foreach ($report['unused'] as $u) {
            $allowed[PathGuard::join($u['folder'], PageRepository::MEDIA_DIR, $u['file'])] = $u;
        }
        $n = 0;
        foreach ((array)($this->body($req)['media'] ?? []) as $key) {
            if (is_string($key) && isset($allowed[$key])) {
                @unlink($this->repo()->mediaDir($allowed[$key]['folder']) . '/' . $allowed[$key]['file']);
                $n++;
            }
        }
        \Pdocu\Ops\GitSync::markDirty($this->site()->id);
        $this->audit($req, 'media.cleanup', ['files' => $n]);
        View::flash('success', $this->t->t('media_deleted', ['count' => $n]));
        return $this->redirect($res, '/admin/reports?tab=links');
    }

    /** Pages whose review date is due (or due within $days), and pages not changed for $months months. */
    private function reviewReport(int $days, int $months): array
    {
        $days = max(0, min(365, $days));
        $months = max(1, min(120, $months));
        $today = date('Y-m-d');
        $soon = date('Y-m-d', strtotime('+' . $days . ' days'));
        $staleBefore = gmdate('Y-m-d', strtotime('-' . $months . ' months'));
        $due = [];
        $stale = [];
        foreach ($this->repo()->allPagePaths() as $p) {
            $d = $this->repo()->descriptor($p);
            $row = ['path' => $p, 'view' => PathGuard::basename($p) === PageRepository::INDEX ? PathGuard::parent($p) : $p,
                'title' => $d->title !== '' ? $d->title : $p, 'due' => $d->reviewDue, 'modified' => $d->modifiedAt, 'by' => $d->modifiedBy];
            if ($d->reviewDue !== '' && $d->reviewDue <= $soon) {
                $row['overdue'] = $d->reviewDue <= $today;
                $due[] = $row;
            }
            if ($d->status === 'published' && $d->modifiedAt !== '' && substr($d->modifiedAt, 0, 10) < $staleBefore) {
                $stale[] = $row;
            }
        }
        usort($due, static fn($a, $b) => strcmp($a['due'], $b['due']));
        usort($stale, static fn($a, $b) => strcmp($a['modified'], $b['modified']));
        return ['due' => $due, 'stale' => $stale, 'days' => $days, 'stale_months' => $months];
    }

    private function usageReport(int $days, bool $all = false): array
    {
        $days = in_array($days, [7, 30, 90, 365], true) ? $days : 30;
        $s = $this->svc->stats($this->site())->summary($days);
        $top = [];
        foreach ($all ? $s['views'] : array_slice($s['views'], 0, 25, true) as $p => $n) {
            $top[] = $this->pageRow((string)$p) + ['views' => $n];
        }
        return [
            'days' => $days,
            'all' => $all,
            'view_pages' => count($s['views']),
            'stats_on' => $this->site()->stats,
            'total' => $s['total'],
            'daily' => $s['daily'],
            'daily_max' => max([1, ...array_values($s['daily'])]),
            'top' => $top,
            'searches' => array_slice($s['searches'], 0, 20, true),
            'empty_searches' => array_slice($s['empty'], 0, 20, true),
        ];
    }

    /** @return array{path:string,view:string,title:string,exists:bool} */
    private function pageRow(string $p): array
    {
        $exists = $this->repo()->pageExists($p) || $this->repo()->folderExists($p);
        return ['path' => $p, 'view' => PathGuard::basename($p) === PageRepository::INDEX ? PathGuard::parent($p) : $p,
            'title' => $exists ? $this->repo()->titleOf($p) : $p, 'exists' => $exists];
    }

    /** Changes per user: created, edited, minor edits, deleted, reverted (0 days = all time). */
    private function contributionReport(int $days): array
    {
        $days = in_array($days, [7, 30, 90, 365, 0], true) ? $days : 30;
        $s = $this->svc->contributions($this->site())->summary($days);
        $pages = [];
        foreach (array_slice($s['pages'], 0, 20, true) as $p => $n) {
            $pages[] = $this->pageRow((string)$p) + ['changes' => $n];
        }
        return ['days' => $days, 'users' => $s['users'], 'totals' => $s['totals'], 'pages' => $pages];
    }
}
