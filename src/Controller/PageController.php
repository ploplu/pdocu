<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\Acl;
use Pdocu\Auth\Role;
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
    ) {
        parent::__construct($basePath);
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
            $parent = PathGuard::parent($path);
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
        $rendered = $this->renderer->render($page->markdown, $page->folder(), $this->links);
        return $this->view->render($req, $res, 'page.twig', [
            'page' => $page,
            'd' => $page->descriptor,
            'html' => $rendered['html'],
            'toc' => $rendered['toc'],
            'path' => $path,
            'active_path' => $path,
            'breadcrumbs' => $this->view->breadcrumbs($path),
            'can_edit' => $this->acl->canEdit($user, $path),
            'can_delete' => $this->acl->canDelete($user),
            'pdf_layouts' => $this->layouts->all(),
            'lock' => $this->locks->get($path),
            'attachments' => $this->links->attachments($page->folder(), $page->descriptor->attachments),
        ]);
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
            $r = $this->renderer->render($index->markdown, $path, $this->links);
            $html = $r['html'];
            $toc = $r['toc'];
        } else {
            $index = null;
        }
        $children = [];
        foreach ($this->repo->children($path) as $c) {
            $ok = $c['type'] === 'folder' ? $this->acl->canReadFolder($user, $c['path']) : $this->acl->canRead($user, $c['path']);
            if ($ok) {
                $children[] = $c;
            }
        }
        [$minRead, $minEdit] = $this->acl->folderRequirements($path);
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
            'roles' => Role::ALL,
            'breadcrumbs' => $this->view->breadcrumbs($path),
            'can_edit' => $this->acl->canEditFolder($user, $path),
            'can_delete' => $this->acl->canDelete($user) && $path !== '' && $this->repo->folderIsEmpty($path),
            'pdf_layouts' => $this->layouts->all(),
            'is_root' => $path === '',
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
        return $this->redirect($res, '/edit/' . $path . '?title=' . rawurlencode($title));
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
        }
        $this->repo->saveFolderMeta($path, $meta);
        $this->audit($req, "folder.settings", ["path" => $path]);
        View::flash('success', $this->t->t('saved'));
        return $this->redirectToPage($res, $path);
    }

    /** POST /delete/{path} — admin only. Page history is kept. */
    public function delete(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $path = $this->path($req, $args);
        $user = $this->user($req);
        if (!$this->acl->canDelete($user)) {
            $this->deny($req, $this->t->t('err_admin_only'));
        }
        if ($this->repo->folderExists($path)) {
            try {
                $this->repo->deleteFolder($path);
            } catch (InvalidPathException) {
                View::flash('error', $this->t->t('err_folder_not_empty'));
                return $this->redirectToPage($res, $path);
            }
            $this->search->remove(PathGuard::join($path, PageRepository::INDEX));
            $this->audit($req, "folder.delete", ["path" => $path]);
            View::flash('success', $this->t->t('deleted'));
            return $this->redirectToPage($res, PathGuard::parent($path));
        }
        if (!$this->repo->pageExists($path)) {
            $this->notFound($req);
        }
        $this->repo->deletePage($path);
        $this->search->remove($path);
        $this->locks->release($path, $user->name, true);
        $this->audit($req, "page.delete", ["path" => $path]);
        View::flash('success', $this->t->t('deleted'));
        return $this->redirectToPage($res, PathGuard::parent($path));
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
