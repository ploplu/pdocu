<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\Acl;
use Pdocu\Auth\Role;
use Pdocu\Auth\User;
use Pdocu\Content\InvalidPathException;
use Pdocu\Export\StaticSiteExporter;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Ops\Storage;
use Pdocu\Render\MarkdownRenderer;
use Pdocu\Site\SiteContext;
use Pdocu\Site\SiteServices;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Site admin tools: documentation versions, storage (disk usage, history cleanup)
 * and the static HTML export of the whole site.
 */
final class SiteToolsController extends BaseController
{
    public function __construct(
        private readonly SiteContext $ctx,
        private readonly SiteServices $svc,
        private readonly Acl $acl,
        private readonly View $view,
        private readonly Translator $t,
        private readonly MarkdownRenderer $renderer,
        private readonly string $root,
        private readonly string $dataDir,
    ) {
        parent::__construct($ctx->linkBase());
    }

    private function guard(ServerRequestInterface $req): void
    {
        if (!$this->acl->isAdmin($this->user($req)) || $this->ctx->site()->isVersion()) {
            $this->deny($req, $this->t->t('err_admin_only'));
        }
    }

    // --- Versions --------------------------------------------------------------------

    public function versions(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $store = $this->svc->versions($this->ctx->site());
        $items = [];
        foreach ($store->all() as $v) {
            $items[] = $v + ['size' => Storage::dirSize($store->dir($v['slug']))['bytes']];
        }
        return $this->view->render($req, $res, 'admin/versions.twig', [
            'items' => $items,
            'current_label' => $store->currentLabel(),
            'live_pages' => count($this->svc->repo($this->ctx->site())->allPagePaths()),
        ]);
    }

    public function versionAction(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $store = $this->svc->versions($this->ctx->site());
        $slug = strtolower($this->str($b, 'slug'));
        switch ($this->str($b, 'action')) {
            case 'create':
                @set_time_limit(600);
                try {
                    $v = $store->create($slug, $this->str($b, 'label'), $this->user($req)->name, $this->svc->repo($this->ctx->site()));
                } catch (InvalidPathException $e) {
                    View::flash('error', $this->t->t($e->getMessage() === 'exists' ? 'version_exists' : 'version_slug_invalid'));
                    return $this->redirect($res, '/admin/versions');
                }
                if ($this->str($b, 'next_label') !== '') {
                    $store->setCurrentLabel($this->str($b, 'next_label'));
                }
                $this->audit($req, 'version.create', ['version' => $slug, 'pages' => $v['pages']]);
                View::flash('success', $this->t->t('version_created', ['version' => $v['label'] ?: $slug, 'count' => $v['pages']]));
                break;
            case 'label':
                if ($store->get($slug) !== null) {
                    $store->setLabel($slug, $this->str($b, 'label'));
                    View::flash('success', $this->t->t('saved'));
                }
                break;
            case 'current':
                $store->setCurrentLabel($this->str($b, 'label'));
                View::flash('success', $this->t->t('saved'));
                break;
            case 'delete':
                if ($store->get($slug) !== null) {
                    $store->delete($slug);
                    $this->audit($req, 'version.delete', ['version' => $slug]);
                    View::flash('success', $this->t->t('version_deleted'));
                }
                break;
        }
        return $this->redirect($res, '/admin/versions');
    }

    // --- Storage ---------------------------------------------------------------------

    public function storage(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $site = $this->ctx->site();
        $storage = $this->svc->storage($site);
        $user = $this->user($req);
        return $this->view->render($req, $res, 'admin/storage.twig', [
            'usage' => $storage->usage(),
            'parts' => Storage::PARTS,
            'rules' => $storage->rules(),
            'preview' => $storage->prune($this->svc->history($site), true),
            'backups' => $user->isSuperadmin() ? Storage::dirSize($this->dataDir . '/backups') : null,
            'free' => @disk_free_space($this->dataDir) ?: null,
        ]);
    }

    public function storageAction(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $site = $this->ctx->site();
        $storage = $this->svc->storage($site);
        if ($this->str($b, 'action') === 'rules') {
            $storage->saveRules((int)$this->str($b, 'keep'), (int)$this->str($b, 'days'), $this->str($b, 'auto') === '1');
            $this->audit($req, 'history.rules', $storage->rules());
            View::flash('success', $this->t->t('saved'));
        } elseif ($this->str($b, 'action') === 'cleanup') {
            $r = $storage->prune($this->svc->history($site));
            $this->audit($req, 'history.cleanup', $r);
            View::flash('success', $this->t->t('history_cleaned', ['count' => $r['revisions'], 'pages' => $r['pages']]));
        }
        return $this->redirect($res, '/admin/storage');
    }

    // --- Static export ---------------------------------------------------------------

    public function exportForm(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        return $this->view->render($req, $res, 'admin/export_site.twig', [
            'roles' => [Role::PUBLIC, Role::READER, Role::EDITOR, Role::ADMIN],
        ]);
    }

    public function export(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $role = $this->str($b, 'role', Role::PUBLIC);
        $role = in_array($role, Role::ALL, true) ? $role : Role::PUBLIC;
        // never more than the exporting admin may read
        $as = User::anonymous();
        $as->role = Role::atLeast($this->user($req)->role, $role) ? $role : $this->user($req)->role;
        @set_time_limit(600);
        $site = $this->ctx->site();
        $exporter = self::exporter($this->svc, $site, $this->renderer, $this->t, $this->root . '/public/assets', $as,
            $this->str($b, 'drafts') !== '1');
        $uri = $req->getUri();
        $siteUrl = $uri->getScheme() . '://' . $uri->getAuthority() . $this->ctx->linkBase();
        $r = $exporter->toZip($siteUrl);
        $this->audit($req, 'export.static', ['role' => $as->role, 'pages' => $r['pages']]);
        $data = (string)file_get_contents($r['file']);
        @unlink($r['file']);
        $res->getBody()->write($data);
        return $res->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $site->id . '-static-' . date('Ymd') . '.zip"')
            ->withHeader('Content-Length', (string)strlen($data));
    }

    /** Shared with the command line (export:static). */
    public static function exporter(SiteServices $svc, \Pdocu\Site\Site $site, MarkdownRenderer $renderer, Translator $t,
                                    string $assetsDir, User $as, bool $publishedOnly): StaticSiteExporter
    {
        $acl = $svc->acl($site);
        $repo = $svc->repo($site);
        return new StaticSiteExporter($repo, $renderer, $assetsDir,
            $repo->titleOf('') !== 'Home' ? $repo->titleOf('') : $site->title(),
            static fn(string $p): bool => $acl->canRead($as, $p),
            static fn(string $f): bool => $acl->canReadFolder($as, $f),
            $publishedOnly,
            ['contents' => $t->t('contents'), 'attachments' => $t->t('attachments'), 'search' => $t->t('search'),
                'navigation' => $t->t('navigation')],
            $t->lang());
    }
}
