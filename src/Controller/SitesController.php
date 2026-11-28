<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\Role;
use Pdocu\Auth\RoleConfig;
use Pdocu\Content\Descriptor;
use Pdocu\Content\FolderMeta;
use Pdocu\Content\InvalidPathException;
use Pdocu\Content\Page;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Site\Site;
use Pdocu\Site\SiteContext;
use Pdocu\Site\SiteRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Site overview (/sites) and site management (/admin/sites, global admins only). */
final class SitesController extends BaseController
{
    public function __construct(
        private readonly SiteContext $ctx,
        private readonly View $view,
        private readonly Translator $t,
        private readonly string $dataDir,
        private readonly \Pdocu\Export\PdfLayoutStore $layouts,
        private readonly \Pdocu\Theme\ThemeRegistry $themes,
        private readonly string $root = '',
        private readonly array $config = [],
    ) {
        // site independent: redirects are relative to the application base path
        parent::__construct($ctx->basePath());
    }

    private function registry(): SiteRegistry
    {
        return $this->ctx->registry();
    }

    private function guard(ServerRequestInterface $req): void
    {
        if (!$this->user($req)->isGlobalAdmin()) {
            $this->deny($req, $this->t->t('err_admin_only'));
        }
    }

    /**
     * GET /start — neutral entry page when no site could be selected.
     * Sites are never listed: people reach a site through its own address.
     */
    public function start(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        return $this->view->render($req, $res, 'start.twig', ['no_site' => true]);
    }

    /** GET /admin/sites */
    public function index(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $rows = [];
        foreach ($this->registry()->all() as $s) {
            $dir = $s->dataDir($this->dataDir);
            $rows[] = ['site' => $s, 'url' => $this->ctx->urlFor($s, $req->getUri()->getHost()),
                'prefix_url' => $this->ctx->basePath() . '/s/' . $s->id . '/',
                'dir' => $dir,
                'paths' => array_map(fn(string $sub) => self::pathInfo($dir . '/' . $sub, $sub),
                    ['content', 'history', 'index', 'locks'])];
        }
        return $this->view->render($req, $res, 'admin/sites.twig', [
            'rows' => $rows,
            'data_paths' => $this->dataPaths(),
            'default_id' => $this->registry()->defaultId(),
            'host_patterns' => $this->registry()->hostPatterns,
            'implicit' => $this->registry()->isImplicit(),
            'no_site' => true,
        ]);
    }

    /**
     * Where this installation keeps its files (shown to global admins only).
     * @return list<array{label:string,path:string,exists:bool,writable:bool,kind:string}>
     */
    private function dataPaths(): array
    {
        $c = $this->config;
        $d = $this->dataDir;
        $root = $this->root;
        $session = isset($c['session_dir']) && $c['session_dir'] !== null && $c['session_dir'] !== ''
            ? (string)$c['session_dir'] : (session_save_path() ?: sys_get_temp_dir());
        $list = [
            'path_install' => $root,
            'path_data' => $d,
            'path_sites_file' => (string)($c['sites_file'] ?? $root . '/config/sites.xml'),
            'path_roles_file' => (string)($c['roles_file'] ?? $root . '/config/roles.xml'),
            'path_settings_file' => (string)($c['settings_file'] ?? $root . '/config/settings.json'),
            'path_pdf_layouts' => (string)($c['pdf_layouts_file'] ?? $root . '/config/pdf-layouts.xml'),
            'path_pdf_assets' => $d . '/pdf',
            'path_users' => $d . '/auth/users.json',
            'path_preferences' => $d . '/auth/preferences.json',
            'path_audit' => $d . '/audit.log',
            'path_cache' => $d . '/cache',
            'path_sessions' => $session,
            'path_themes' => (string)($c['themes_dir'] ?? $root . '/themes'),
        ];
        $out = [];
        foreach ($list as $label => $path) {
            $out[] = self::pathInfo($path, $label) + ['needs_write' => !in_array($label, ['path_install', 'path_themes'], true)];
        }
        return $out;
    }

    /** @return array{label:string,path:string,exists:bool,writable:bool,kind:string} */
    private static function pathInfo(string $path, string $label): array
    {
        $path = \Pdocu\Util\Paths::norm($path);
        $exists = file_exists($path);
        // a missing file is fine as long as its folder can be written (it is created on first save)
        $probe = $exists ? $path : dirname($path);
        return [
            'label' => $label,
            'path' => $path,
            'exists' => $exists,
            'writable' => is_writable($probe),
            'kind' => $exists ? (is_dir($path) ? 'dir' : 'file') : '',
        ];
    }

    /** GET /admin/sites/edit[?id=] */
    public function form(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $id = (string)($req->getQueryParams()['id'] ?? '');
        $site = $id !== '' ? $this->registry()->get($id) : null;
        if ($id !== '' && $site === null) {
            $this->notFound($req);
        }
        return $this->renderForm($req, $res, $site ?? new Site('new'), $site === null);
    }

    private function renderForm(ServerRequestInterface $req, ResponseInterface $res, Site $site, bool $isNew, ?string $error = null): ResponseInterface
    {
        return $this->view->render($req, $res, 'admin/site_edit.twig', [
            's' => $site,
            'is_new' => $isNew,
            'is_default' => $this->registry()->defaultId() === $site->id,
            'roles' => Role::ALL,
            'layouts' => $this->layouts->all(),
            'themes' => $this->themes->all(),
            'error' => $error,
            'no_site' => true,
        ], $error ? 400 : 200);
    }

    /** POST /admin/sites/save */
    public function save(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $isNew = $this->str($b, 'is_new') === '1';
        $id = strtolower($this->str($b, 'id'));
        $existing = $this->registry()->get($id);

        try {
            PathGuard::assertSegment($id);
            if ($id === 's') {
                throw new InvalidPathException('reserved');
            }
        } catch (InvalidPathException) {
            return $this->renderForm($req, $res, new Site('new'), true, $this->t->t('err_site_id'));
        }
        if ($isNew && $existing !== null) {
            return $this->renderForm($req, $res, $existing, true, $this->t->t('err_exists', ['path' => $id]));
        }
        if (!$isNew && $existing === null) {
            $this->notFound($req);
        }

        $site = new Site($id);
        $site->dir = $existing?->dir;               // storage location never changes via UI
        $site->title = $this->str($b, 'title') ?: $id;
        $site->description = mb_substr($this->str($b, 'description'), 0, 1000);
        $site->order = (int)$this->str($b, 'order', '100');
        $lang = $this->str($b, 'lang');
        $site->lang = preg_match('/^[a-z]{2}$/', $lang) ? $lang : '';
        $site->readRole = Role::isValid($this->str($b, 'read')) ? $this->str($b, 'read') : Role::PUBLIC;
        $site->editRole = Role::isValid($this->str($b, 'edit')) ? $this->str($b, 'edit') : Role::EDITOR;
        $layout = $this->str($b, 'pdf_layout');
        $site->pdfLayout = $this->layouts->get($layout) !== null ? $layout : '';
        $theme = $this->str($b, 'theme');
        $site->theme = $this->themes->get($theme) !== null ? $theme : '';

        $hosts = preg_split('/[\s,;]+/', strtolower($this->str($b, 'hosts'))) ?: [];
        foreach ($hosts as $h) {
            if ($h !== '' && preg_match('/^[a-z0-9*]([a-z0-9*.-]*[a-z0-9*])?(:\d+)?$/', $h)) {
                $other = $this->registry()->byHost(str_replace('*', 'x', $h));
                if ($other !== null && $other->id !== $id && !str_contains($h, '*')) {
                    return $this->renderForm($req, $res, $site, $isNew, $this->t->t('err_host_taken', ['host' => $h, 'site' => $other->id]));
                }
                $site->hosts[] = $h;
            }
        }

        $rc = new RoleConfig();
        $rc->default = Role::isValid($this->str($b, 'role_default')) ? $this->str($b, 'role_default') : '';
        $rc->anonymous = Role::isValid($this->str($b, 'role_anonymous')) ? $this->str($b, 'role_anonymous') : '';
        foreach ((array)($b['user_name'] ?? []) as $i => $name) {
            $name = mb_strtolower(trim((string)$name));
            $role = (string)(($b['user_role'] ?? [])[$i] ?? '');
            if ($name !== '' && Role::isValid($role)) {
                $rc->users[$name] = $role;
            }
        }
        foreach ((array)($b['group_name'] ?? []) as $i => $name) {
            $name = trim((string)$name);
            $role = (string)(($b['group_role'] ?? [])[$i] ?? '');
            if ($name !== '' && Role::isValid($role)) {
                $rc->groups[$name] = $role;
            }
        }
        $site->roles = $rc;

        $wasImplicit = $this->registry()->isImplicit();
        $this->registry()->put($site);
        if ($wasImplicit && ($implicit = $this->registry()->get('default')) !== null) {
            // first explicit site: keep the legacy content as site "default"
            $this->registry()->put($implicit);
        }
        if ($this->str($b, 'is_default') === '1') {
            $this->registry()->setDefault($id);
        } elseif ($this->registry()->defaultId() === $id) {
            $this->registry()->setDefault(null);
        }
        $this->registry()->save();

        if ($isNew) {
            $this->seed($site);
        }
        $this->audit($req, "site.save", ["id" => $id]);
        View::flash('success', $this->t->t('saved'));
        return $this->redirect($res, '/admin/sites');
    }

    /** POST /admin/sites/remove — unregisters a site; its files stay on disk. */
    public function remove(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $id = $this->str($this->body($req), 'id');
        $site = $this->registry()->get($id);
        if ($site !== null) {
            if (count($this->registry()->all()) <= 1) {
                View::flash('error', $this->t->t('err_last_site'));
                return $this->redirect($res, '/admin/sites');
            }
            $this->registry()->remove($id);
            $this->registry()->save();
            $this->audit($req, "site.remove", ["id" => $id]);
            View::flash('success', $this->t->t('site_removed', ['dir' => $site->dataDir($this->dataDir)]));
        }
        return $this->redirect($res, '/admin/sites');
    }

    /** New site: root folder title + welcome page. */
    private function seed(Site $site): void
    {
        $repo = new PageRepository($site->dataDir($this->dataDir) . '/content');
        if ($repo->pageExists('index')) {
            return;
        }
        $meta = new FolderMeta();
        $meta->title = $site->title();
        $repo->saveFolderMeta('', $meta);
        $d = new Descriptor();
        $d->title = $site->title();
        $d->createdBy = $d->modifiedBy = 'system';
        $d->createdAt = $d->modifiedAt = self::now();
        $d->revision = 1;
        $repo->save(new Page('index', '# ' . $site->title() . "\n\n" . ($site->description !== '' ? $site->description . "\n" : ''), $d));
    }
}
