<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\Acl;
use Pdocu\Auth\Role;
use Pdocu\Auth\User;
use Pdocu\Content\Descriptor;
use Pdocu\Content\FolderMeta;
use Pdocu\Content\InvalidPathException;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Lock\LockManager;
use Pdocu\Render\MarkdownRenderer;
use Pdocu\Render\WebLinkResolver;
use Pdocu\Search\SearchIndex;
use Pdocu\Site\SiteContext;
use Pdocu\Site\SiteServices;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class PageController extends BaseController
{
    public function __construct(
        string $basePath,
        private readonly PageRepository $repo,
        private readonly Acl $acl,
        private readonly View $view,
        private readonly MarkdownRenderer $renderer,
        private readonly WebLinkResolver $links,
        private readonly LockManager $locks,
        private readonly SearchIndex $search,
        private readonly Translator $t,
        private readonly \Pdocu\Export\PdfLayoutStore $layouts,
        private readonly ?SiteContext $ctx = null,
        private readonly ?SiteServices $svc = null,
        private readonly ?\Pdocu\Auth\UserLists $lists = null,
    ) {
        parent::__construct($basePath);
    }

    private function site(): ?\Pdocu\Site\Site
    {
        return $this->ctx?->site();
    }

    public function home(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        return $this->folder($req, $res, '');
    }

    public function show(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $path = $this->path($req, $args);
        if ($this->repo->folderExists($path)) {
            return $this->folder($req, $res, $path);
        }
        if (PathGuard::basename($path) === PageRepository::INDEX) {
            return $this->redirectToPage($res, PathGuard::parent($path));
        }
        $user = $this->user($req);
        $page = $this->repo->load($path);
        if ($page === null) {
            $site = $this->site();
            // moved or renamed: the old address leads to the new place
            $to = $site !== null ? $this->svc?->redirects($site)->resolve($path) : null;
            if ($to !== null && ($this->repo->pageExists($to) || $this->repo->folderExists($to))) {
                $q = $req->getUri()->getQuery();
                return $res->withStatus(301)->withHeader('Location', $this->basePath . '/p/' . $to . ($q !== '' ? '?' . $q : ''));
            }
            $parent = PathGuard::parent($path);
            // a new page that waits for review
            if ($site !== null && $this->svc?->review($site)->has($path) && $this->acl->canEditFolder($user, $parent)) {
                return $this->redirect($res, '/review/' . $path);
            }
            if ($this->repo->folderExists($parent) && $this->acl->canEditFolder($user, $parent)) {
                return $this->view->render($req, $res, 'missing.twig', [
                    'path' => $path, 'active_path' => $path,
                    'suggested_title' => ucfirst(str_replace(['-', '_'], ' ', PathGuard::basename($path))),
                    'breadcrumbs' => $this->view->breadcrumbs($parent),
                ], 404);
            }
            $this->notFound($req);
        }
        if (!$this->acl->canRead($user, $path)) {
            $this->deny($req, $this->t->t('err_no_read'));
        }
        $this->recordView($req, $path);
        $this->rememberVisit($user, $path, $page->title());
        $rendered = $this->renderer->render($page->markdown, $page->folder(), $this->links, ['anchors' => true]);
        $canEdit = $this->acl->canEdit($user, $path);
        $languages = $this->languages($page, $user);
        // the other language versions are in the language bar, not among the related pages
        $siblings = array_flip(array_column($languages['list'], 'path'));
        return $this->view->render($req, $res, 'page.twig', [
            'page' => $page,
            'd' => $page->descriptor,
            'fav_path' => $path,
            'html' => $rendered['html'],
            'toc' => $rendered['toc'],
            'path' => $path,
            'active_path' => $path,
            'breadcrumbs' => $this->view->breadcrumbs($path),
            'can_edit' => $canEdit,
            'can_delete' => $this->acl->canDelete($user),
            'can_move' => $this->canMove($user, $path, false),
            'pdf_layouts' => $this->layouts->all(),
            'lock' => $this->locks->get($path),
            'attachments' => $this->links->attachments($page->folder(), $page->descriptor->attachments),
            'pending' => $canEdit ? $this->pending($path) : null,
            'review_overdue' => $canEdit && $page->descriptor->reviewOverdue(),
            'nav' => $this->siblings($user, $path),
            'languages' => $languages,
            'can_translate' => $canEdit && $this->acl->canEditFolder($user, PathGuard::parent($path)) && !($this->site()?->isVersion()),
            'related' => array_map(static fn(array $r) => $r + ['view' => PathGuard::basename($r['path']) === PageRepository::INDEX
                ? PathGuard::parent($r['path']) : $r['path']], $this->search->related($path, $page->descriptor->tags,
                fn(string $p): bool => !isset($siblings[$p]) && $this->repo->pageExists($p) && $this->acl->canRead($user, $p), 5)),
        ]);
    }

    /** Language of a page: its own, else the site's, else the installation default. */
    private function pageLang(Descriptor $d): string
    {
        return $d->lang !== '' ? $d->lang : ($this->site()?->lang ?: $this->t->defaultLang());
    }

    private static function viewPath(string $path): string
    {
        return PathGuard::basename($path) === PageRepository::INDEX ? PathGuard::parent($path) : $path;
    }

    /**
     * The language versions of a page (original + translations) the user may read.
     * @return array{list:list<array>,outdated:?array,suggest:?array}
     */
    private function languages(\Pdocu\Content\Page $page, User $user): array
    {
        $none = ['list' => [], 'outdated' => null, 'suggest' => null];
        $d = $page->descriptor;
        $source = $d->translationOf !== '' && $this->repo->pageExists($d->translationOf) ? $d->translationOf : $page->path;
        $paths = [$source];
        foreach ($this->search->translations($source) as $tr) {
            $paths[] = $tr['path'];
        }
        if (!in_array($page->path, $paths, true)) {
            $paths[] = $page->path;
        }
        if (count($paths) < 2) {
            return $none;
        }
        $src = $source === $page->path ? $d : $this->repo->descriptor($source);
        $list = [];
        foreach (array_unique($paths) as $p) {
            if (!$this->repo->pageExists($p) || !$this->acl->canRead($user, $p)) {
                continue;
            }
            $pd = $p === $page->path ? $d : $this->repo->descriptor($p);
            if ($p !== $source && $pd->translationOf !== $source) {
                continue;                       // index entry out of date
            }
            $lang = $this->pageLang($pd);
            $list[] = [
                'path' => self::viewPath($p),
                'lang' => $lang,
                'name' => $this->t->langName($lang),
                'current' => $p === $page->path,
                'original' => $p === $source,
                'outdated' => $p !== $source && $pd->translationRev < $src->revision,
            ];
        }
        if (count($list) < 2) {
            return $none;
        }
        usort($list, static fn($a, $b) => [$a['original'] ? 0 : 1, $a['name']] <=> [$b['original'] ? 0 : 1, $b['name']]);
        $outdated = null;
        if ($source !== $page->path && $d->translationRev < $src->revision) {
            $outdated = ['source' => self::viewPath($source), 'source_path' => $source, 'rev' => $d->translationRev, 'now' => $src->revision];
        }
        $suggest = null;
        $ui = $this->t->lang();
        if ($this->pageLang($d) !== $ui) {
            foreach ($list as $l) {
                if ($l['lang'] === $ui && !$l['current']) {
                    $suggest = $l;
                    break;
                }
            }
        }
        return ['list' => $list, 'outdated' => $outdated, 'suggest' => $suggest];
    }

    /** Deleting / moving changes files without a new revision: let Git sync pick it up. */
    private function gitDirty(): void
    {
        if ($this->site() !== null) {
            \Pdocu\Ops\GitSync::markDirty($this->site()->id);
        }
    }

    private function pending(string $path): ?array
    {
        $site = $this->site();
        return $site !== null ? $this->svc?->review($site)->info($path) : null;
    }

    /** "Recently viewed" of signed-in users (not for frozen versions). */
    private function rememberVisit(User $user, string $path, string $title): void
    {
        $site = $this->site();
        if ($this->lists !== null && $site !== null && $user->isAuthenticated() && !$site->isVersion()) {
            try {
                $this->lists->visit($user, $site->id, $path, $title);
            } catch (\Throwable) {
                // a full disk must not break reading
            }
        }
    }

    /** POST /favorite — adds or removes the page / folder (field "path") from the user's favorites. */
    public function favorite(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $user = $this->user($req);
        $site = $this->site();
        if (!$user->isAuthenticated() || $this->lists === null || $site === null) {
            $this->deny($req);
        }
        try {
            $path = PathGuard::normalize($this->str($this->body($req), 'path'));
        } catch (InvalidPathException) {
            $this->notFound($req);
        }
        $isFolder = $this->repo->folderExists($path);
        if (!$isFolder && !$this->repo->pageExists($path)) {
            $this->notFound($req);
        }
        if (!($isFolder ? $this->acl->canReadFolder($user, $path) : $this->acl->canRead($user, $path))) {
            $this->deny($req);
        }
        $on = $this->lists->toggleFavorite($user, $site->id, $path, $this->repo->titleOf($path));
        View::flash('success', $this->t->t($on ? 'favorite_added' : 'favorite_removed'));
        return $this->redirectToPage($res, $path);
    }

    /** Anonymous view counter (site setting "statistics"). */
    private function recordView(ServerRequestInterface $req, string $path): void
    {
        $site = $this->site();
        if ($site === null || $this->svc === null || !$site->stats || $req->getMethod() !== 'GET'
            || \Pdocu\Stats\StatsLog::isBot($req->getHeaderLine('User-Agent'))) {
            return;
        }
        $this->svc->stats($site)->view($path);
    }

    /**
     * Previous / next readable page in the same folder (folder order).
     * @return array{prev:?array,next:?array}
     */
    private function siblings(User $user, string $path): array
    {
        $pages = [];
        $folder = PathGuard::parent($path);
        foreach ($this->repo->children($folder) as $c) {
            if ($c['type'] === 'page' && $this->acl->canRead($user, $c['path'])
                && ($c['path'] === $path || !PageRepository::isSideTranslation($c, $folder))) {
                $pages[] = $c;
            }
        }
        $i = array_search($path, array_column($pages, 'path'), true);
        if ($i === false) {
            return ['prev' => null, 'next' => null];
        }
        return ['prev' => $pages[$i - 1] ?? null, 'next' => $pages[$i + 1] ?? null];
    }

    /** Pages: editors of page and folder (admins only while review is on); folders: admins. */
    private function canMove(User $user, string $path, bool $folder): bool
    {
        if ($folder) {
            return $path !== '' && $this->acl->isAdmin($user);
        }
        if ($this->site()?->review && !$this->acl->isAdmin($user)) {
            return false;
        }
        return $this->acl->canEdit($user, $path) && $this->acl->canEditFolder($user, PathGuard::parent($path));
    }

    private function folder(ServerRequestInterface $req, ResponseInterface $res, string $path): ResponseInterface
    {
        $user = $this->user($req);
        if (!$this->acl->canReadFolder($user, $path)) {
            $this->deny($req, $this->t->t('err_no_read'));
        }
        $indexPath = PathGuard::join($path, PageRepository::INDEX);
        $index = $this->repo->load($indexPath);
        $html = '';
        $toc = [];
        if ($index !== null && $this->acl->canRead($user, $indexPath)) {
            $r = $this->renderer->render($index->markdown, $path, $this->links, ['anchors' => true]);
            $html = $r['html'];
            $toc = $r['toc'];
        } else {
            $index = null;
        }
        $this->recordView($req, $path === '' ? PageRepository::INDEX : $path);
        $this->rememberVisit($user, $path, $index?->title() ?: $this->repo->titleOf($path));
        $children = [];
        foreach ($this->repo->children($path) as $c) {
            $ok = $c['type'] === 'folder' ? $this->acl->canReadFolder($user, $c['path']) : $this->acl->canRead($user, $c['path']);
            if ($ok && !(PageRepository::isSideTranslation($c, $path) && $this->repo->pageExists($c['tof']))) {
                $children[] = $c;
            }
        }
        [$minRead, $minEdit] = $this->acl->folderRequirements($path);
        $canEdit = $this->acl->canEditFolder($user, $path);
        $site = $this->site();
        return $this->view->render($req, $res, 'folder.twig', [
            'path' => $path,
            'active_path' => $path,
            'index' => $index,
            'd' => $index?->descriptor,
            'attachments' => $index !== null ? $this->links->attachments($path, $index->descriptor->attachments) : [],
            'html' => $html,
            'toc' => $toc,
            'children' => $children,
            'meta' => $this->repo->folderMeta($path),
            'min_read' => $minRead,
            'min_edit' => $minEdit,
            'approvals_effective' => $this->repo->approvalsRequired($path),
            'roles' => Role::ALL,
            'breadcrumbs' => $this->view->breadcrumbs($path),
            'can_edit' => $canEdit,
            'can_delete' => $this->acl->canDelete($user) && $path !== '',
            'folder_empty' => $path === '' || $this->repo->folderIsEmpty($path),
            'can_move' => $this->canMove($user, $path, true),
            'pdf_layouts' => $this->layouts->all(),
            'is_root' => $path === '',
            'fav_path' => $path,
            'page_templates' => $canEdit && $site !== null && $this->svc !== null
                ? $this->svc->templates($site, $this->t->lang())->all() : [],
            'pending' => $canEdit && $index !== null ? $this->pending($indexPath) : null,
            'languages' => $index !== null ? $this->languages($index, $user) : ['list' => [], 'outdated' => null, 'suggest' => null],
            'can_translate' => $index !== null && $canEdit && !($site?->isVersion()),
        ]);
    }

    /** POST /new — create page or folder below "parent". */
    public function create(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $b = $this->body($req);
        $user = $this->user($req);
        try {
            $parent = PathGuard::normalize($this->str($b, 'parent'));
        } catch (InvalidPathException) {
            $this->notFound($req);
        }
        if (!$this->repo->folderExists($parent)) {
            $this->notFound($req);
        }
        if (!$this->acl->canEditFolder($user, $parent)) {
            $this->deny($req, $this->t->t('err_no_edit'));
        }
        $title = $this->str($b, 'title');
        if ($title === '') {
            View::flash('error', $this->t->t('err_title_required'));
            return $this->redirectToPage($res, $parent);
        }
        $slug = $this->str($b, 'slug');
        $slug = PathGuard::slugify($slug !== '' ? $slug : $title);
        $path = PathGuard::join($parent, $slug);

        if ($this->repo->pageExists($path) || $this->repo->folderExists($path)) {
            View::flash('error', $this->t->t('err_exists', ['path' => $path]));
            return $this->redirectToPage($res, $parent);
        }

        if ($this->str($b, 'type') === 'folder') {
            $meta = new FolderMeta();
            $meta->title = $title;
            $this->repo->createFolder($path, $meta);
            $this->audit($req, "folder.create", ["path" => $path]);
            View::flash('success', $this->t->t('folder_created'));
            return $this->redirectToPage($res, $path);
        }
        $template = $this->str($b, 'template');
        return $this->redirect($res, '/edit/' . $path . '?title=' . rawurlencode($title)
            . ($template !== '' && \Pdocu\Content\TextBlocks::validName($template) ? '&template=' . $template : ''));
    }

    /** POST /order — new sort order of a folder's contents (drag and drop in the navigation). */
    public function order(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $b = $this->body($req);
        $user = $this->user($req);
        try {
            $folder = PathGuard::normalize($this->str($b, 'folder'));
        } catch (InvalidPathException) {
            return $this->json($res, ['error' => 'Invalid folder'], 400);
        }
        if (!$this->repo->folderExists($folder)) {
            return $this->json($res, ['error' => 'Not found'], 404);
        }
        if (!$user->hasRole(Role::EDITOR) || !$this->acl->canEditFolder($user, $folder)) {
            return $this->json($res, ['error' => $this->t->t('err_no_edit')], 403);
        }
        $names = array_values(array_filter(is_array($b['names'] ?? null) ? $b['names'] : [], 'is_string'));
        $changed = $this->repo->reorder($folder, array_slice($names, 0, 2000));
        if ($changed > 0) {
            $this->gitDirty();
            $this->audit($req, 'folder.order', ['path' => $folder, 'items' => count($names)]);
        }
        return $this->json($res, ['ok' => true, 'changed' => $changed]);
    }

    /** POST /folder/{path} — folder settings. */
    public function folderSettings(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $path = $this->path($req, $args);
        $user = $this->user($req);
        if (!$this->repo->folderExists($path)) {
            $this->notFound($req);
        }
        if (!$this->acl->canEditFolder($user, $path)) {
            $this->deny($req, $this->t->t('err_no_edit'));
        }
        $b = $this->body($req);
        $meta = $this->repo->folderMeta($path);
        $meta->title = $this->str($b, 'title', $meta->title);
        $meta->order = (int)$this->str($b, 'order', (string)$meta->order);
        if ($this->acl->isAdmin($user)) {
            $r = $this->str($b, 'acl_read');
            $e = $this->str($b, 'acl_edit');
            $meta->aclRead = Role::isValid($r) ? $r : null;
            $meta->aclEdit = Role::isValid($e) ? $e : null;
            $meta->approvals = max(0, min(3, (int)$this->str($b, 'approvals', (string)$meta->approvals)));
        }
        $this->repo->saveFolderMeta($path, $meta);
        $this->audit($req, "folder.settings", ["path" => $path]);
        View::flash('success', $this->t->t('saved'));
        return $this->redirectToPage($res, $path);
    }

    /** POST /delete/{path} — admin only. Pages and folders go to the recycle bin; the history is kept. */
    public function delete(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $path = $this->path($req, $args);
        $user = $this->user($req);
        if (!$this->acl->canDelete($user)) {
            $this->deny($req, $this->t->t('err_admin_only'));
        }
        $site = $this->site();
        $trash = $site !== null ? $this->svc?->trash($site) : null;
        if ($this->repo->folderExists($path)) {
            if ($path === '') {
                $this->deny($req);
            }
            $pages = $this->repo->allPagePaths($path);
            foreach ($pages as $p) {
                if ($this->locks->isLockedByOther($p, $user->name)) {
                    View::flash('error', $this->t->t('err_locked', ['user' => (string)($this->locks->get($p)['user'] ?? '')]));
                    return $this->redirectToPage($res, $path);
                }
            }
            try {
                if ($trash !== null) {
                    $trash->putFolder($this->repo, $path, $user->name);
                } else {
                    $this->repo->deleteFolder($path);
                }
            } catch (InvalidPathException) {
                View::flash('error', $this->t->t('err_folder_not_empty'));
                return $this->redirectToPage($res, $path);
            }
            foreach ($pages as $p) {
                $this->search->remove($p);
                $this->locks->release($p, $user->name, true);
            }
            $this->gitDirty();
            $this->audit($req, "folder.delete", ["path" => $path, "pages" => count($pages)]);
            if ($site !== null && $this->svc !== null) {
                foreach ($pages as $p) {
                    $this->svc->contributions($site)->record('delete', $user->name, $p);
                }
            }
            View::flash('success', $this->t->t($trash !== null ? 'moved_to_trash' : 'deleted'));
            return $this->redirectToPage($res, PathGuard::parent($path));
        }
        if (!$this->repo->pageExists($path)) {
            $this->notFound($req);
        }
        if ($trash !== null) {
            $trash->putPage($this->repo, $path, $user->name);
        } else {
            $this->repo->deletePage($path);
        }
        $this->search->remove($path);
        $this->locks->release($path, $user->name, true);
        $this->gitDirty();
        $this->audit($req, "page.delete", ["path" => $path]);
        if ($site !== null && $this->svc !== null) {
            $this->svc->contributions($site)->record('delete', $user->name, $path);
        }
        View::flash('success', $this->t->t($trash !== null ? 'moved_to_trash' : 'deleted'));
        return $this->redirectToPage($res, PathGuard::parent($path));
    }

    /** The original of a page's language group (the page itself when it is not a translation). */
    private function sourceOf(string $path): string
    {
        $tof = $this->repo->descriptor($path)->translationOf;
        return $tof !== '' && $this->repo->pageExists($tof) ? $tof : $path;
    }

    private function translateGuard(ServerRequestInterface $req, string $path): string
    {
        $user = $this->user($req);
        if ($this->repo->folderExists($path) && PathGuard::basename($path) !== PageRepository::INDEX) {
            $path = PathGuard::join($path, PageRepository::INDEX);
        }
        if (!$this->repo->pageExists($path) || $this->site()?->isVersion()) {
            $this->notFound($req);
        }
        if (!$this->acl->canRead($user, $path) || !$user->hasRole(Role::EDITOR)) {
            $this->deny($req, $this->t->t('err_no_edit'));
        }
        return $this->sourceOf($path);
    }

    /** GET /translate/{path} — create a translation of a page. */
    public function translateForm(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $source = $this->translateGuard($req, $this->path($req, $args));
        $user = $this->user($req);
        $have = [$this->pageLang($this->repo->descriptor($source)) => true];
        foreach ($this->search->translations($source) as $tr) {
            $have[$tr['lang'] !== '' ? $tr['lang'] : $this->pageLang(new Descriptor())] = true;
        }
        $langs = [];
        foreach ($this->t->languages() as $l) {
            $langs[] = ['code' => $l, 'name' => $this->t->langName($l), 'exists' => isset($have[$l])];
        }
        $name = PathGuard::basename($source);
        return $this->view->render($req, $res, 'translate.twig', [
            'source' => $source,
            'path' => self::viewPath($source),
            'active_path' => $source,
            'title' => $this->repo->titleOf($source),
            'source_lang' => $this->t->langName($this->pageLang($this->repo->descriptor($source))),
            'langs' => $langs,
            'name' => $name === PageRepository::INDEX ? PathGuard::basename(PathGuard::parent($source)) ?: 'home' : $name,
            'parent' => PathGuard::parent($source),
            'folders' => $this->folderChoices($user, null),
            'translations' => $this->search->translations($source),
            'breadcrumbs' => $this->view->breadcrumbs($source),
        ]);
    }

    /** POST /translate/{path} — copies the original as the start of a translation and opens the editor. */
    public function translate(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $source = $this->translateGuard($req, $this->path($req, $args));
        $user = $this->user($req);
        $b = $this->body($req);
        $lang = Descriptor::validLang($this->str($b, 'lang_other') !== '' ? $this->str($b, 'lang_other') : $this->str($b, 'lang'));
        try {
            $folder = PathGuard::normalize($this->str($b, 'folder'));
            $slug = PathGuard::slugify($this->str($b, 'name'));
            $to = PathGuard::join($folder, $slug);
        } catch (InvalidPathException) {
            $to = '';
            $folder = '';
        }
        if ($lang === '' || $to === '' || $slug === '') {
            View::flash('error', $this->t->t('err_translation_input'));
            return $this->redirect($res, '/translate/' . $source);
        }
        if (!$this->repo->folderExists($folder) || !$this->acl->canEditFolder($user, $folder)) {
            View::flash('error', $this->t->t('err_move_target'));
            return $this->redirect($res, '/translate/' . $source);
        }
        if ($this->repo->pageExists($to) || $this->repo->folderExists($to)) {
            View::flash('error', $this->t->t('err_exists', ['path' => $to]));
            return $this->redirect($res, '/translate/' . $source);
        }
        $orig = $this->repo->load($source);
        $d = new Descriptor();
        $d->title = $orig->title();
        $d->tags = $orig->descriptor->tags;
        $d->status = 'draft';
        $d->lang = $lang;
        $d->translationOf = $source;
        $d->translationRev = 0;
        $d->comment = $this->t->t('translation_started', ['lang' => $this->t->langName($lang)]);
        // links and images keep working from the new folder
        $md = \Pdocu\Content\LinkRewriter::rewrite($orig->markdown, PathGuard::parent($source), $folder, static fn() => null);
        $page = new \Pdocu\Content\Page($to, $md, $d);
        $site = $this->site();
        if ($site === null || $this->svc === null) {
            $this->deny($req);
        }
        $r = $this->svc->writer($site)->submit($page, $user, $site->review, $this->repo->approvalsRequired($to));
        $this->audit($req, 'page.translate', ['path' => $to, 'of' => $source, 'lang' => $lang]);
        if ($r['state'] !== 'review') {
            $this->svc->contributions($site)->record('create', $user->name, $to);
        }
        View::flash('success', $this->t->t('translation_created', ['lang' => $this->t->langName($lang)]));
        return $this->redirect($res, '/edit/' . $to);
    }

    /** GET /move/{path} — rename / move form. */
    public function moveForm(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $path = $this->path($req, $args);
        $user = $this->user($req);
        $isFolder = $this->repo->folderExists($path);
        if (!$isFolder && !$this->repo->pageExists($path)) {
            $this->notFound($req);
        }
        if (!$this->canMove($user, $path, $isFolder)) {
            $this->deny($req, $this->t->t('err_no_edit'));
        }
        return $this->view->render($req, $res, 'move.twig', [
            'path' => $path,
            'active_path' => $path,
            'is_folder' => $isFolder,
            'title' => $this->repo->titleOf($path),
            'name' => PathGuard::basename($path),
            'parent' => PathGuard::parent($path),
            'folders' => $this->folderChoices($user, $isFolder ? $path : null),
            'breadcrumbs' => $this->view->breadcrumbs($path),
        ]);
    }

    /** POST /move/{path} */
    public function move(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $path = $this->path($req, $args);
        $user = $this->user($req);
        $isFolder = $this->repo->folderExists($path);
        if (!$isFolder && !$this->repo->pageExists($path)) {
            $this->notFound($req);
        }
        if (!$this->canMove($user, $path, $isFolder) || $this->svc === null || $this->site() === null) {
            $this->deny($req, $this->t->t('err_no_edit'));
        }
        $b = $this->body($req);
        try {
            $parent = PathGuard::normalize($this->str($b, 'parent'));
            $name = PathGuard::slugify($this->str($b, 'name') ?: PathGuard::basename($path));
            $to = PathGuard::join($parent, $name);
        } catch (InvalidPathException) {
            View::flash('error', $this->t->t('err_move_target'));
            return $this->redirect($res, '/move/' . $path);
        }
        if (!$this->repo->folderExists($parent) || !$this->acl->canEditFolder($user, $parent)) {
            View::flash('error', $this->t->t('err_move_target'));
            return $this->redirect($res, '/move/' . $path);
        }
        foreach ($isFolder ? $this->repo->allPagePaths($path) : [$path] as $p) {
            if ($this->locks->isLockedByOther($p, $user->name)) {
                View::flash('error', $this->t->t('err_locked', ['user' => (string)($this->locks->get($p)['user'] ?? '')]));
                return $this->redirect($res, '/move/' . $path);
            }
        }
        @set_time_limit(300);
        try {
            $mover = $this->svc->mover($this->site());
            $r = $isFolder ? $mover->moveFolder($path, $to, $user->name) : $mover->movePage($path, $to, $user->name);
        } catch (InvalidPathException $e) {
            View::flash('error', $this->t->t(match ($e->getMessage()) {
                'exists' => 'err_move_exists',
                'same' => 'err_move_same',
                'inside' => 'err_move_inside',
                default => 'err_move_target',
            }));
            return $this->redirect($res, '/move/' . $path);
        }
        $this->locks->release($path, $user->name, true);
        $this->gitDirty();
        $this->audit($req, $isFolder ? 'folder.move' : 'page.move', ['path' => $path, 'to' => $r['path'], 'links' => count($r['updated'])]);
        View::flash('success', $this->t->t('moved', ['count' => count($r['updated'])]));
        return $this->redirectToPage($res, $r['path']);
    }

    /**
     * Folders the user may create pages in, as an indented list (without $exclude and below).
     * @return list<array{path:string,label:string,depth:int}>
     */
    private function folderChoices(User $user, ?string $exclude): array
    {
        $out = [];
        $walk = function (string $folder, int $depth) use (&$walk, &$out, $user, $exclude): void {
            if ($depth > 15) {
                return;
            }
            if ($this->acl->canEditFolder($user, $folder)) {
                $out[] = ['path' => $folder, 'label' => $this->repo->titleOf($folder), 'depth' => $depth, 'indent' => str_repeat('— ', $depth)];
            }
            foreach ($this->repo->children($folder) as $c) {
                if ($c['type'] === 'folder' && $c['path'] !== $exclude && $this->acl->canReadFolder($user, $c['path'])) {
                    $walk($c['path'], $depth + 1);
                }
            }
        };
        $walk('', 0);
        return $out;
    }

    /** Helper used by tests / other controllers. */
    public static function newDescriptor(string $title, string $user): Descriptor
    {
        $d = new Descriptor();
        $d->title = $title;
        $d->createdBy = $user;
        $d->createdAt = self::now();
        return $d;
    }
}
