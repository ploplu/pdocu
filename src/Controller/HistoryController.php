<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\Acl;
use Pdocu\Content\Page;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\History\Diff;
use Pdocu\History\HistoryStore;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Lock\LockManager;
use Pdocu\Render\MarkdownRenderer;
use Pdocu\Render\WebLinkResolver;
use Pdocu\Search\SearchIndex;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class HistoryController extends BaseController
{
    public function __construct(
        string $basePath,
        private readonly PageRepository $repo,
        private readonly HistoryStore $history,
        private readonly Acl $acl,
        private readonly View $view,
        private readonly MarkdownRenderer $renderer,
        private readonly WebLinkResolver $links,
        private readonly SearchIndex $search,
        private readonly LockManager $locks,
        private readonly Translator $t,
        private readonly ?\Pdocu\Stats\ContributionLog $contrib = null,
    ) {
        parent::__construct($basePath);
    }

    private function pagePath(ServerRequestInterface $req, array $args): string
    {
        $path = $this->path($req, $args);
        if ($path === '' || $this->repo->folderExists($path)) {
            $path = PathGuard::join($path, PageRepository::INDEX);
        }
        $user = $this->user($req);
        // Admin → Site settings can limit the history to editors or admins
        $site = $req->getAttribute('site');
        if ($site instanceof \Pdocu\Site\Site && !$site->historyVisibleTo($user->role)) {
            $this->deny($req, $this->t->t('err_history_hidden'));
        }
        // Deleted pages: history readable by admins only.
        $ok = $this->repo->pageExists($path) ? $this->acl->canRead($user, $path) : $this->acl->isAdmin($user);
        if (!$ok) {
            $this->deny($req, $this->t->t('err_no_read'));
        }
        return $path;
    }

    /**
     * GET /history/{path}            → revision list
     * GET /history/{path}?rev=ID     → view revision (?raw=1 for markdown source)
     * GET /history/{path}?a=ID&b=ID  → diff (b may be "current")
     */
    public function index(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $path = $this->pagePath($req, $args);
        $q = $req->getQueryParams();
        $revisions = $this->history->list($path);
        if ($revisions === [] && !$this->repo->pageExists($path)) {
            $this->notFound($req);
        }
        $viewPath = PathGuard::basename($path) === PageRepository::INDEX ? PathGuard::parent($path) : $path;
        $user = $this->user($req);
        $common = [
            'path' => $path,
            'view_path' => $viewPath,
            'active_path' => $viewPath,
            'title' => $this->repo->pageExists($path) ? $this->repo->titleOf($path) : ($revisions[0]['descriptor']->title ?? $path),
            'breadcrumbs' => $this->view->breadcrumbs($path),
            'exists' => $this->repo->pageExists($path),
            'can_restore' => $this->repo->pageExists($path) ? $this->acl->canEdit($user, $path) : $this->acl->isAdmin($user),
        ];

        if (isset($q['a'], $q['b']) && is_string($q['a']) && is_string($q['b'])) {
            $a = $this->history->get($path, $q['a']);
            $b = $q['b'] === 'current' ? $this->currentAsRevision($path) : $this->history->get($path, $q['b']);
            if ($a === null || $b === null) {
                $this->notFound($req);
            }
            $ops = Diff::lines($a[0], $b[0]);
            return $this->view->render($req, $res, 'diff.twig', $common + [
                'a' => ['id' => $q['a'], 'd' => $a[1]],
                'b' => ['id' => $q['b'], 'd' => $b[1]],
                'ops' => Diff::withContext($ops, 3),
                'stats' => Diff::stats($ops),
                'meta_changes' => self::metaChanges($a[1], $b[1]),
            ]);
        }

        if (isset($q['rev']) && is_string($q['rev'])) {
            $rev = $this->history->get($path, $q['rev']);
            if ($rev === null) {
                $this->notFound($req);
            }
            if (($q['raw'] ?? '') === '1') {
                $res->getBody()->write($rev[0]);
                return $res->withHeader('Content-Type', 'text/plain; charset=utf-8');
            }
            $rendered = $this->renderer->render($rev[0], PathGuard::parent($path), $this->links);
            return $this->view->render($req, $res, 'revision.twig', $common + [
                'rev' => $q['rev'],
                'd' => $rev[1],
                'html' => $rendered['html'],
            ]);
        }

        return $this->view->render($req, $res, 'history.twig', $common + ['revisions' => $revisions]);
    }

    /** POST /restore/{path} (rev=ID) — saves an old revision as a new revision. */
    public function restore(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $path = $this->pagePath($req, $args);
        $user = $this->user($req);
        $exists = $this->repo->pageExists($path);
        if (!($exists ? $this->acl->canEdit($user, $path) : $this->acl->isAdmin($user))) {
            $this->deny($req, $this->t->t('err_no_edit'));
        }
        if (!$this->repo->folderExists(PathGuard::parent($path))) {
            View::flash('error', $this->t->t('err_parent_missing'));
            return $this->redirect($res, '/history/' . $path);
        }
        if ($this->locks->isLockedByOther($path, $user->name)) {
            View::flash('error', $this->t->t('err_locked', ['user' => (string)($this->locks->get($path)['user'] ?? '')]));
            return $this->redirect($res, '/history/' . $path);
        }
        $revId = $this->str($this->body($req), 'rev');
        $rev = $this->history->get($path, $revId);
        if ($rev === null) {
            $this->notFound($req);
        }
        [$md, $d] = $rev;
        $current = $exists ? $this->repo->descriptor($path) : null;
        $d->revision = ($current?->revision ?? max(array_map(static fn($r) => $r['descriptor']->revision, $this->history->list($path)) ?: [0])) + 1;
        $d->modifiedBy = $user->name;
        $d->modifiedAt = self::now();
        $d->comment = $this->t->t('restored_from', ['rev' => $revId]);
        $d->minorEdit = false;
        if ($current !== null) {
            $d->createdBy = $current->createdBy;
            $d->createdAt = $current->createdAt;
        }
        $this->repo->save(new Page($path, $md, $d));
        $this->history->record($path, $md, $d);
        $this->search->update($path, $d->title, $d->tags, $md . "
" . $d->attachmentText(), $d->status, \Pdocu\Search\SearchIndex::extra($d));
        $this->audit($req, "page.restore", ["path" => $path, "from" => $revId]);
        $this->contrib?->record('revert', $user->name, $path);
        View::flash('success', $this->t->t('restored'));
        $viewPath = PathGuard::basename($path) === PageRepository::INDEX ? PathGuard::parent($path) : $path;
        return $this->redirectToPage($res, $viewPath);
    }

    /** @return array{0:string,1:\Pdocu\Content\Descriptor}|null */
    private function currentAsRevision(string $path): ?array
    {
        $p = $this->repo->load($path);
        return $p === null ? null : [$p->markdown, $p->descriptor];
    }

    /** @return list<array{field:string,old:string,new:string}> */
    private static function metaChanges(\Pdocu\Content\Descriptor $a, \Pdocu\Content\Descriptor $b): array
    {
        $out = [];
        $cmp = [
            'title' => [$a->title, $b->title],
            'tags' => [implode(', ', $a->tags), implode(', ', $b->tags)],
            'version' => [$a->versionLabel(), $b->versionLabel()],
            'status' => [$a->status, $b->status],
        ];
        foreach ($cmp as $f => [$o, $n]) {
            if ($o !== $n) {
                $out[] = ['field' => $f, 'old' => $o, 'new' => $n];
            }
        }
        return $out;
    }
}
