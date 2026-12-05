<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\Acl;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\History\Diff;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Render\MarkdownRenderer;
use Pdocu\Render\WebLinkResolver;
use Pdocu\Site\SiteContext;
use Pdocu\Site\SiteServices;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Review and approval (site setting): editors' changes wait in a queue until a site admin
 * approves (publishes) or rejects them. Authors can see and withdraw their own changes.
 */
final class ReviewController extends BaseController
{
    public function __construct(
        private readonly SiteContext $ctx,
        private readonly SiteServices $svc,
        private readonly Acl $acl,
        private readonly View $view,
        private readonly MarkdownRenderer $renderer,
        private readonly WebLinkResolver $links,
        private readonly Translator $t,
    ) {
        parent::__construct($ctx->linkBase());
    }

    private function store(): \Pdocu\Review\ReviewStore
    {
        return $this->svc->review($this->ctx->site());
    }

    private function repo(): PageRepository
    {
        return $this->svc->repo($this->ctx->site());
    }

    /** GET /review — admins see every pending change, editors their own. */
    public function index(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $user = $this->user($req);
        if (!$user->hasRole('editor')) {
            $this->deny($req, $this->t->t('err_no_edit'));
        }
        $admin = $this->acl->isAdmin($user);
        $items = [];
        foreach ($this->store()->all() as $i) {
            if ($admin || $i['author'] === $user->name) {
                $i['title'] = $this->store()->get($i['path'])?->title() ?? $i['path'];
                $items[] = $i;
            }
        }
        $decisions = [];
        foreach ($this->store()->decisions() as $path => $d) {
            if ($admin || ($d['author'] ?? '') === $user->name) {
                $decisions[] = $d + ['path' => (string)$path];
            }
        }
        return $this->view->render($req, $res, 'review.twig', [
            'items' => $items,
            'decisions' => array_slice($decisions, 0, 30),
            'is_reviewer' => $admin,
            'review_on' => $this->ctx->site()->review,
        ]);
    }

    /** GET /review/{path} — the pending version, rendered, and what it changes. */
    public function show(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $path = $this->path($req, $args);
        $user = $this->user($req);
        $info = $this->store()->info($path);
        $page = $this->store()->get($path);
        if ($info === null || $page === null) {
            View::flash('info', $this->t->t('review_none'));
            return $this->redirectToPage($res, self::viewPath($path));
        }
        $admin = $this->acl->isAdmin($user);
        $parent = PathGuard::parent($path);
        $canSee = $admin || $info['author'] === $user->name
            || ($this->repo()->pageExists($path) ? $this->acl->canEdit($user, $path) : $this->acl->canEditFolder($user, $parent));
        if (!$canSee) {
            $this->deny($req, $this->t->t('err_no_edit'));
        }
        $current = $this->repo()->load($path);
        $ops = Diff::lines($current?->markdown ?? '', $page->markdown);
        $rendered = $this->renderer->render($page->markdown, $parent, $this->links);
        return $this->view->render($req, $res, 'review_show.twig', [
            'path' => $path,
            'view_path' => self::viewPath($path),
            'active_path' => $path,
            'info' => $info,
            'page' => $page,
            'd' => $page->descriptor,
            'current' => $current,
            'html' => $rendered['html'],
            'ops' => Diff::withContext($ops, 3),
            'stats' => Diff::stats($ops),
            'changed_since' => $current !== null && $current->descriptor->revision !== $info['base'],
            'is_reviewer' => $admin && $info['author'] !== $user->name,
            'is_author' => $info['author'] === $user->name,
            'approved_by_me' => in_array($user->name, array_column($info['approvals'], 'by'), true),
            'breadcrumbs' => $this->view->breadcrumbs($path),
        ]);
    }

    public function approve(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $path = $this->path($req, $args);
        $user = $this->user($req);
        if (!$this->acl->isAdmin($user)) {
            $this->deny($req, $this->t->t('err_admin_only'));
        }
        $info = $this->store()->info($path);
        $page = $this->store()->get($path);
        if ($info === null || $page === null) {
            $this->notFound($req);
        }
        if (!$this->repo()->folderExists(PathGuard::parent($path))) {
            View::flash('error', $this->t->t('err_move_target'));
            return $this->redirect($res, '/review/' . $path);
        }
        // four-eyes principle: nobody approves their own change
        if ($info['author'] === $user->name) {
            View::flash('error', $this->t->t('review_own'));
            return $this->redirect($res, '/review/' . $path);
        }
        $note = mb_substr($this->str($this->body($req), 'note'), 0, 500);
        $approvers = array_column($info['approvals'], 'by');
        if ($info['needed'] > 1) {
            if (in_array($user->name, $approvers, true)) {
                View::flash('info', $this->t->t('review_already_approved'));
                return $this->redirect($res, '/review/' . $path);
            }
            $count = $this->store()->addApproval($path, $user->name, $note);
            $this->audit($req, 'review.approval', ['path' => $path, 'author' => $info['author'], 'count' => $count, 'needed' => $info['needed']]);
            if ($count < $info['needed']) {
                View::flash('success', $this->t->t('review_approval_recorded', ['count' => $count, 'needed' => $info['needed']]));
                return $this->redirect($res, '/review/' . $path);
            }
            $approvers[] = $user->name;
        } else {
            $approvers = [$user->name];
        }
        $c = trim($page->descriptor->comment);
        $page->descriptor->comment = mb_substr(($c !== '' ? $c . ' · ' : '') . $this->t->t('approved_by', ['user' => implode(', ', array_unique($approvers))]), 0, 500);
        $isNew = !$this->svc->repo($this->ctx->site())->pageExists($path);
        $rev = $this->svc->writer($this->ctx->site())->commit($page, $info['author']);
        $this->svc->contributions($this->ctx->site())->record(\Pdocu\Stats\ContributionLog::kindOf($isNew, $page->descriptor->minorEdit), (string)$info['author'], $path);
        $this->store()->remove($path);
        $this->store()->decide($path, 'approved', $user->name, $note, $info['author']);
        $this->svc->locks($this->ctx->site())->release($path, '', true);
        $this->audit($req, 'review.approve', ['path' => $path, 'author' => $info['author'], 'rev' => $rev]);
        View::flash('success', $this->t->t('review_approved', ['rev' => $rev]));
        return $this->redirect($res, '/review');
    }

    public function reject(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $path = $this->path($req, $args);
        $user = $this->user($req);
        $info = $this->store()->info($path);
        if ($info === null) {
            $this->notFound($req);
        }
        $withdraw = $info['author'] === $user->name;
        if (!$withdraw && !$this->acl->isAdmin($user)) {
            $this->deny($req, $this->t->t('err_admin_only'));
        }
        $note = mb_substr($this->str($this->body($req), 'note'), 0, 500);
        $this->store()->remove($path);
        $this->store()->decide($path, $withdraw ? 'withdrawn' : 'rejected', $user->name, $note, $info['author']);
        $this->audit($req, $withdraw ? 'review.withdraw' : 'review.reject', ['path' => $path, 'author' => $info['author']]);
        View::flash('success', $this->t->t($withdraw ? 'review_withdrawn' : 'review_rejected'));
        return $this->redirect($res, '/review');
    }

    private static function viewPath(string $path): string
    {
        return PathGuard::basename($path) === PageRepository::INDEX ? PathGuard::parent($path) : $path;
    }
}
