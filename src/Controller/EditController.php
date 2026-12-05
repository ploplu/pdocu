<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\Acl;
use Pdocu\Auth\Role;
use Pdocu\Content\Descriptor;
use Pdocu\Content\InvalidPathException;
use Pdocu\Content\Page;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\History\HistoryStore;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Lock\LockManager;
use Pdocu\Render\EditorMedia;
use Pdocu\Render\WebLinkResolver;
use Pdocu\Search\SearchIndex;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class EditController extends BaseController
{
    /** maximum size of one Markdown page */
    private const MAX_PAGE_BYTES = 4 * 1024 * 1024;

    public function __construct(
        string $basePath,
        private readonly PageRepository $repo,
        private readonly Acl $acl,
        private readonly View $view,
        private readonly WebLinkResolver $links,
        private readonly LockManager $locks,
        private readonly HistoryStore $history,
        private readonly SearchIndex $search,
        private readonly Translator $t,
        private readonly int $lockTtl,
        private readonly \Pdocu\Content\MediaStore $media,
        private readonly ?\Pdocu\Site\SiteContext $ctx = null,
        private readonly ?\Pdocu\Site\SiteServices $svc = null,
        private readonly string $drawio = '',
    ) {
        parent::__construct($basePath);
    }

    /** Resolves folder paths to their index page; checks parent exists + permission. */
    private function target(ServerRequestInterface $req, array $args): string
    {
        $path = $this->path($req, $args);
        if ($path === '' || $this->repo->folderExists($path)) {
            $path = PathGuard::join($path, PageRepository::INDEX);
        }
        $user = $this->user($req);
        $exists = $this->repo->pageExists($path);
        if (!$exists && !$this->repo->folderExists(PathGuard::parent($path))) {
            $this->notFound($req);
        }
        $allowed = $exists ? $this->acl->canEdit($user, $path) : $this->acl->canEditFolder($user, PathGuard::parent($path));
        if (!$allowed) {
            $this->deny($req, $this->t->t('err_no_edit'));
        }
        return $path;
    }

    public function form(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $path = $this->target($req, $args);
        $user = $this->user($req);
        $q = $req->getQueryParams();

        $page = $this->repo->load($path);
        $isNew = $page === null;
        if ($isNew) {
            $d = new Descriptor();
            $title = is_string($q['title'] ?? null) ? trim($q['title']) : '';
            $d->title = $title !== '' ? $title : ($path === PageRepository::INDEX || PathGuard::basename($path) === PageRepository::INDEX
                ? $this->repo->titleOf(PathGuard::parent($path))
                : ucfirst(str_replace(['-', '_'], ' ', PathGuard::basename($path))));
            $text = "# {$d->title}\n\n";
            $tpl = is_string($q['template'] ?? null) ? $q['template'] : '';
            $site = $this->ctx?->site();
            if ($tpl !== '' && $site !== null && $this->svc !== null
                && ($t = $this->svc->templates($site, $this->t->lang())->get($tpl)) !== null) {
                $text = \Pdocu\Content\TextBlocks::fill($t, ['title' => $d->title, 'date' => date('Y-m-d'), 'user' => $user->label()]);
            }
            $page = new Page($path, $text, $d);
        }
        // a change waiting for review: its author (or an admin) continues from it
        $pending = $this->review()?->info($path);
        $fromPending = false;
        if ($pending !== null && ($pending['author'] === $user->name || $this->acl->isAdmin($user))) {
            $p = $this->review()->get($path);
            if ($p !== null) {
                $page = $p;
                $fromPending = true;
            }
        }

        $lock = $this->locks->acquire($path, $user->name);
        if (!$lock['ok'] && ($q['force'] ?? '') === '1' && $this->acl->isAdmin($user)) {
            $this->locks->release($path, $user->name, true);
            $lock = $this->locks->acquire($path, $user->name);
        }

        $base = $isNew ? self::baseToken(new Descriptor()) : self::baseToken($this->repo->descriptor($path));
        return $this->renderForm($req, $res, $page, $isNew, $lock['ok'] ? null : $lock['lock'], $base, null, 200,
            $fromPending ? $pending : null);
    }

    private function review(): ?\Pdocu\Review\ReviewStore
    {
        $site = $this->ctx?->site();
        return $site !== null && $this->svc !== null ? $this->svc->review($site) : null;
    }

    private function reviewOn(): bool
    {
        return (bool)$this->ctx?->site()->review;
    }

    private function renderForm(ServerRequestInterface $req, ResponseInterface $res, Page $page, bool $isNew, ?array $foreignLock,
                                string $baseModified, ?string $error = null, int $status = 200, ?array $pending = null): ResponseInterface
    {
        $folder = $page->folder();
        $prefix = $this->links->mediaPrefix($folder);
        $user = $this->user($req);
        $isIndex = PathGuard::basename($page->path) === PageRepository::INDEX;
        $res = $this->drawio !== '' && preg_match('#^(https://[^/]+)#i', $this->drawio, $o)
            ? $res->withHeader('X-Pdocu-Frame-Src', $o[1]) : $res;
        return $this->view->render($req, $res, 'edit.twig', [
            'cancel_path' => $isIndex || !$isNew ? ($isIndex ? $folder : $page->path) : $folder,
            'page' => $page,
            'd' => $page->descriptor,
            'path' => $page->path,
            'view_path' => PathGuard::basename($page->path) === PageRepository::INDEX ? $folder : $page->path,
            'active_path' => $page->path,
            'is_new' => $isNew,
            'markdown' => EditorMedia::toEditor($page->markdown, $prefix),
            'media_prefix' => $prefix,
            'foreign_lock' => $foreignLock,
            'base_modified' => $baseModified,
            'error' => $error,
            'lock_renew_seconds' => max(30, intdiv($this->lockTtl, 4)),
            'breadcrumbs' => $this->view->breadcrumbs($page->path),
            'statuses' => Descriptor::STATUSES,
            'roles' => Role::ALL,
            'can_set_acl' => $this->acl->isAdmin($user),
            'can_break_lock' => $this->acl->isAdmin($user),
            'attachments' => $this->attachmentRows($page),
            'attachments_enabled' => $this->media->attachmentsEnabled(),
            'attachment_max' => $this->media->attachmentMaxBytes(),
            'allow_svg' => $this->media->svgAllowed(),
            'attachment_types' => $this->media->attachmentTypes(),
            'pending' => $pending,
            'needs_review' => \Pdocu\Content\PageWriter::needsReview($this->reviewOn(), $user, $this->repo->approvalsRequired($page->path)),
            'approvals_needed' => $this->repo->approvalsRequired($page->path),
            'languages' => array_values(array_unique(array_filter([...$this->t->languages(), $page->descriptor->lang]))),
            'translation' => $this->translationInfo($page->descriptor),
            'drawio_url' => $this->drawioUrl(),
        ], $status);
    }

    public function save(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $path = $this->target($req, $args);
        $user = $this->user($req);
        $b = $this->body($req);

        $existing = $this->repo->load($path);
        $d = $existing?->descriptor ?? new Descriptor();
        $old = clone $d;

        $d->title = $this->str($b, 'title') ?: PathGuard::basename($path);
        $d->setTags($this->str($b, 'tags'));
        $d->major = max(0, (int)$this->str($b, 'major', (string)$d->major));
        $d->minor = max(0, (int)$this->str($b, 'minor', (string)$d->minor));
        $status = $this->str($b, 'status', $d->status);
        $d->status = in_array($status, Descriptor::STATUSES, true) ? $status : 'published';
        $d->comment = mb_substr($this->str($b, 'comment'), 0, 500);
        $d->minorEdit = $existing !== null && $this->str($b, 'minor_edit') === '1';
        $d->setReviewDue($this->str($b, 'review_due'));
        if (array_key_exists('lang', $b)) {
            $d->lang = Descriptor::validLang($this->str($b, 'lang'));
            $tof = trim($this->str($b, 'translation_of'), '/ ');
            if ($tof === '') {
                $d->translationOf = '';
                $d->translationRev = 0;
            } elseif ($tof !== $path && PathGuard::isValid($tof) && $this->repo->pageExists($tof)) {
                if ($tof !== $old->translationOf) {
                    $d->translationRev = 0;
                }
                $d->translationOf = $tof;
            }
            if ($d->translationOf !== '' && $this->str($b, 'translation_sync') === '1') {
                $d->translationRev = $this->repo->descriptor($d->translationOf)->revision;
            }
        }
        if ($this->acl->isAdmin($user)) {
            $r = $this->str($b, 'acl_read');
            $e = $this->str($b, 'acl_edit');
            $d->aclRead = Role::isValid($r) ? $r : null;
            $d->aclEdit = Role::isValid($e) ? $e : null;
        }

        $folder = PathGuard::parent($path);
        $raw = $b['content'] ?? '';
        $raw = is_string($raw) ? self::utf8($raw) : '';
        if (strlen($raw) > self::MAX_PAGE_BYTES) {
            $this->deny($req, $this->t->t('err_too_large', ['max' => intdiv(self::MAX_PAGE_BYTES, 1024 * 1024) . ' MB']));
        }
        $markdown = EditorMedia::fromEditor($raw, $this->links->mediaPrefix($folder));
        $d->attachments = $this->postedAttachments($b, $old, $folder, $user->name);
        $page = new Page($path, $markdown, $d);

        // Lost-update protection: someone else saved since this editor was opened.
        $base = $this->str($b, 'base_modified');
        if ($existing !== null && $base !== self::baseToken($old)) {
            return $this->renderForm($req, $res, $page, false, null, self::baseToken($old),
                $this->t->t('err_conflict', ['user' => $old->modifiedBy, 'date' => $old->modifiedAt]), 409);
        }
        if ($this->locks->isLockedByOther($path, $user->name)) {
            $lock = $this->locks->get($path);
            return $this->renderForm($req, $res, $page, $existing === null, $lock, $base,
                $this->t->t('err_locked', ['user' => (string)($lock['user'] ?? '')]), 409);
        }

        if ($existing !== null && $existing->markdown === str_replace(["\r\n", "\r"], "\n", $markdown)
            && self::sameMeta($old, $d) && !$this->review()?->has($path)) {
            // Nothing changed.
            $this->locks->release($path, $user->name);
            View::flash('info', $this->t->t('no_changes'));
            return $this->redirectToPage($res, PathGuard::basename($path) === PageRepository::INDEX ? $folder : $path);
        }

        if ($existing === null && $this->repo->folderExists($path) && PathGuard::basename($path) !== PageRepository::INDEX) {
            return $this->renderForm($req, $res, $page, true, null, $base, 'A folder with this name already exists', 400);
        }
        $site = $this->ctx?->site();
        $writer = $site !== null && $this->svc !== null ? $this->svc->writer($site) : null;
        try {
            if ($writer !== null) {
                $r = $writer->submit($page, $user, $this->reviewOn(), $this->repo->approvalsRequired($path));
            } else {
                $d->createdBy = $existing === null ? $user->name : $d->createdBy;
                $d->createdAt = $existing === null ? self::now() : $d->createdAt;
                $d->modifiedBy = $user->name;
                $d->modifiedAt = self::now();
                $d->revision = $old->revision + 1;
                $this->repo->save($page);
                $this->history->record($path, $page->markdown, $d);
                $this->search->update($path, $d->title, $d->tags, $page->markdown . "\n" . $d->attachmentText(), $d->status, \Pdocu\Search\SearchIndex::extra($d));
                $r = ['state' => 'published', 'revision' => $d->revision];
            }
        } catch (InvalidPathException $e) {
            return $this->renderForm($req, $res, $page, $existing === null, null, $base, $e->getMessage(), 400);
        }
        $this->locks->release($path, $user->name);

        $view = PathGuard::basename($path) === PageRepository::INDEX ? $folder : $path;
        if ($r['state'] === 'review') {
            $this->audit($req, 'review.submit', ['path' => $path]);
            View::flash('success', $this->t->t('review_submitted'));
            return $existing === null ? $this->redirect($res, '/review/' . $path) : $this->redirectToPage($res, $view);
        }
        $this->audit($req, "page.save", ["path" => $path, "rev" => $r['revision']]);
        if ($site !== null && $this->svc !== null) {
            $this->svc->contributions($site)->record(\Pdocu\Stats\ContributionLog::kindOf($existing === null, $d->minorEdit), $user->name, $path);
        }
        View::flash('success', $this->t->t('saved_rev', ['rev' => $r['revision']]));
        return $this->redirectToPage($res, $view);
    }

    /**
     * Attachments as sent by the edit form (att_file[] + att_name[], in display order).
     * Only files that really exist in the folder's _media/ are kept; uploader and date of
     * files already attached are preserved.
     *
     * @return list<array{file:string,name:string,size:int,by:string,at:string}>
     */
    private function postedAttachments(array $b, Descriptor $old, string $folder, string $user): array
    {
        if (!isset($b['att_present'])) {
            return $old->attachments;            // form without the attachments section: keep them
        }
        $files = is_array($b['att_file'] ?? null) ? $b['att_file'] : [];
        $names = is_array($b['att_name'] ?? null) ? $b['att_name'] : [];
        $known = [];
        foreach ($old->attachments as $a) {
            $known[$a['file']] = $a;
        }
        $out = [];
        $seen = [];
        foreach (array_values($files) as $i => $file) {
            $file = is_string($file) ? $file : '';
            if (isset($seen[$file]) || count($out) >= 200) {
                continue;
            }
            $abs = $this->media->fileIn($folder, $file);
            if ($abs === null) {
                continue;
            }
            $name = trim(str_replace(["\0", "\r", "\n"], '', self::utf8((string)(array_values($names)[$i] ?? ''))));
            $prev = $known[$file] ?? null;
            $out[] = [
                'file' => $file,
                'name' => mb_substr($name !== '' ? $name : ($prev['name'] ?? $file), 0, 200),
                'size' => (int)filesize($abs),
                'by' => $prev['by'] ?? $user,
                'at' => $prev['at'] ?? self::now(),
            ];
            $seen[$file] = true;
        }
        return $out;
    }

    /** @return list<array<string,mixed>> attachments with their URL, for the templates */
    private function attachmentRows(Page $page): array
    {
        return $this->links->attachments($page->folder(), $page->descriptor->attachments);
    }

    /** The original of a translation and whether the translation is behind it. */
    private function translationInfo(Descriptor $d): ?array
    {
        if ($d->translationOf === '' || !$this->repo->pageExists($d->translationOf)) {
            return null;
        }
        $src = $this->repo->descriptor($d->translationOf);
        return ['path' => $d->translationOf, 'title' => $src->title, 'rev' => $src->revision, 'outdated' => $d->translationRev < $src->revision];
    }

    /** draw.io editor (Admin → Appearance → Diagrams), '' = switched off. */
    private function drawioUrl(): string
    {
        return $this->drawio;
    }

    /** Identifies the version an editor session started from (revision numbers are strictly increasing). */
    private static function baseToken(Descriptor $d): string
    {
        return $d->revision . '|' . $d->modifiedAt;
    }

    private static function sameMeta(Descriptor $a, Descriptor $b): bool
    {
        return $a->title === $b->title && $a->tags === $b->tags && $a->major === $b->major && $a->minor === $b->minor
            && $a->status === $b->status && $a->aclRead === $b->aclRead && $a->aclEdit === $b->aclEdit && $a->reviewDue === $b->reviewDue
            && $a->lang === $b->lang && $a->translationOf === $b->translationOf && $a->translationRev === $b->translationRev
            && array_map(fn($x) => [$x['file'], $x['name']], $a->attachments) === array_map(fn($x) => [$x['file'], $x['name']], $b->attachments);
    }

    /** POST /api/lock/{path} — renew the edit lock (called periodically by the editor). */
    public function renewLock(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $path = $this->target($req, $args);
        $r = $this->locks->acquire($path, $this->user($req)->name);
        return $this->json($res, $r, $r['ok'] ? 200 : 409);
    }

    /** POST /api/unlock/{path} — release lock (sent via navigator.sendBeacon when leaving). */
    public function releaseLock(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $path = $this->target($req, $args);
        $this->locks->release($path, $this->user($req)->name);
        return $this->json($res, ['ok' => true]);
    }
}
