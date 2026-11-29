<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\Acl;
use Pdocu\Auth\MagicLinkStore;
use Pdocu\Content\InvalidPathException;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Site\SiteContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Magic links (guest access for readers):
 *  GET  /access/<token>[?to=page/path]  opens the site as reader for this browser session
 *  POST /access/end                     ends guest access
 *  /admin/links                         site admins create, revoke and delete the links of their site
 */
final class MagicLinkController extends BaseController
{
    public function __construct(
        string $basePath,
        private readonly SiteContext $ctx,
        private readonly MagicLinkStore $links,
        private readonly Acl $acl,
        private readonly View $view,
        private readonly Translator $t,
        private readonly PageRepository $repo,
        private readonly bool $enabled = true,
    ) {
        parent::__construct($basePath);
    }

    /** GET /access/{token} */
    public function access(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $site = $this->ctx->site();
        $link = $this->enabled ? $this->links->findByToken((string)($args['token'] ?? '')) : null;
        $res = $res->withHeader('Cache-Control', 'no-store')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
        if ($link === null || $link['site'] !== $site->id || !MagicLinkStore::isActive($link)) {
            return $this->view->render($req, $res, 'access_invalid.twig', [
                'reason' => $link === null || $link['site'] !== $site->id ? 'unknown' : MagicLinkStore::status($link),
            ], 403);
        }

        // new session id: the grant must not ride on a session id that existed before the click
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $grants = is_array($_SESSION['pdocu_grants'] ?? null) ? $_SESSION['pdocu_grants'] : [];
        $grants[$site->id] = $link['id'];
        $_SESSION['pdocu_grants'] = $grants;
        $this->links->recordUse($link['id']);

        // ?to=page/path (helpdesk deep link) → the link's own landing page → home
        $to = $req->getQueryParams()['to'] ?? null;
        $target = (is_string($to) && trim($to) !== '' ? $this->safePath($to) : null)
            ?? $this->safePath((string)$link['landing']) ?? '';
        return $this->redirectToPage($res, $target);
    }

    /** POST /access/end */
    public function end(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        unset($_SESSION['pdocu_grants']);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        View::flash('info', $this->t->t('guest_ended'));
        return $this->redirect($res, '/');
    }

    // ------------------------------------------------------------------ admin

    private function guard(ServerRequestInterface $req): void
    {
        if (!$this->acl->isAdmin($this->user($req))) {
            $this->deny($req, $this->t->t('err_admin_only'));
        }
    }

    /** GET /admin/links */
    public function index(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $site = $this->ctx->site();
        $uri = $req->getUri();
        $origin = $uri->getScheme() . '://' . $uri->getAuthority();
        $rows = [];
        foreach ($this->links->all($site->id) as $l) {
            $rows[] = $l + [
                'url' => $origin . $this->basePath . '/access/' . $l['token'],
                'status' => MagicLinkStore::status($l),
                'landing_missing' => $l['landing'] !== '' && !$this->repo->pageExists($l['landing'])
                    && !$this->repo->folderExists($l['landing']),
            ];
        }
        return $this->view->render($req, $res, 'admin/links.twig', [
            'links' => $rows,
            'enabled' => $this->enabled,
            'site_read_role' => $site->readRole,
            'pages' => $this->repo->allPagePaths(),
            'today' => gmdate('Y-m-d'),
        ]);
    }

    /** POST /admin/links/create */
    public function create(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $label = mb_substr(trim($this->str($b, 'label')), 0, 100);
        $expires = trim($this->str($b, 'expires'));
        $landing = $this->safePath($this->str($b, 'landing'));
        if ($label === '') {
            View::flash('error', $this->t->t('links_err_label'));
            return $this->redirect($res, '/admin/links');
        }
        if ($expires !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expires) || $expires < gmdate('Y-m-d'))) {
            View::flash('error', $this->t->t('links_err_expires'));
            return $this->redirect($res, '/admin/links');
        }
        if ($landing === null && trim($this->str($b, 'landing')) !== '') {
            View::flash('error', $this->t->t('links_err_landing'));
            return $this->redirect($res, '/admin/links');
        }
        $link = $this->links->create($this->ctx->site()->id, $label, $expires, $landing ?? '', $this->user($req)->name);
        $this->audit($req, 'magic_link.create', ['id' => $link['id'], 'label' => $label, 'expires' => $link['expires']]);
        View::flash('success', $this->t->t('links_created', ['label' => $label]));
        return $this->redirect($res, '/admin/links#link-' . $link['id']);
    }

    /** POST /admin/links/revoke */
    public function revoke(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        return $this->change($req, $res, 'revoke');
    }

    /** POST /admin/links/delete */
    public function delete(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        return $this->change($req, $res, 'delete');
    }

    private function change(ServerRequestInterface $req, ResponseInterface $res, string $action): ResponseInterface
    {
        $this->guard($req);
        $id = $this->str($this->body($req), 'id');
        $link = $this->links->get($id);
        if ($link === null || $link['site'] !== $this->ctx->site()->id) {
            View::flash('error', $this->t->t('links_err_unknown'));
            return $this->redirect($res, '/admin/links');
        }
        $action === 'revoke' ? $this->links->revoke($id) : $this->links->delete($id);
        $this->audit($req, 'magic_link.' . $action, ['id' => $id, 'label' => $link['label']]);
        View::flash('success', $this->t->t($action === 'revoke' ? 'links_revoked' : 'links_deleted', ['label' => $link['label']]));
        return $this->redirect($res, '/admin/links');
    }

    /** Page path inside the site ("guides/vpn"), null if invalid; "" = home. */
    private function safePath(string $p): ?string
    {
        $p = trim($p);
        $p = preg_replace('~^/?p/~', '', ltrim($p, '/')) ?? '';
        if ($p === '') {
            return '';
        }
        try {
            return PathGuard::normalize($p);
        } catch (InvalidPathException) {
            return null;
        }
    }
}
