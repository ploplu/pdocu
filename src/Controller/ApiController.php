<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\Acl;
use Pdocu\Content\Descriptor;
use Pdocu\Content\InvalidPathException;
use Pdocu\Content\Page;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Render\MarkdownRenderer;
use Pdocu\Render\WebLinkResolver;
use Pdocu\Site\SiteContext;
use Pdocu\Site\SiteServices;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API of a site (authorization: "Bearer <token>" from Admin → API tokens):
 *   GET  /api/v1/pages                  all readable pages
 *   GET  /api/v1/pages/{path}           one page (Markdown, metadata; ?format=html adds HTML)
 *   PUT  /api/v1/pages/{path}           create / update a page (token scope "write")
 *   GET  /api/v1/search?q=…             full-text search
 * Errors: {"error": "..."} with a matching HTTP status.
 */
final class ApiController extends BaseController
{
    private const MAX_BYTES = 4 * 1024 * 1024;

    public function __construct(
        private readonly SiteContext $ctx,
        private readonly SiteServices $svc,
        private readonly Acl $acl,
        private readonly MarkdownRenderer $renderer,
        private readonly WebLinkResolver $links,
        private readonly Translator $t,
        private readonly View $view,
    ) {
        parent::__construct($ctx->linkBase());
    }

    private function repo(): PageRepository
    {
        return $this->svc->repo($this->ctx->site());
    }

    private function error(ResponseInterface $res, int $status, string $message): ResponseInterface
    {
        return $this->json($res, ['error' => $message], $status);
    }

    private function denied(ServerRequestInterface $req, ResponseInterface $res): ?ResponseInterface
    {
        if (!$this->svc->apiEnabled()) {
            return $this->error($res, 404, 'The API is switched off');
        }
        $user = $this->user($req);
        if (!$user->isAuthenticated()) {
            return $this->error($res, 401, 'Authorization required (Bearer token)')
                ->withHeader('WWW-Authenticate', 'Bearer realm="pdocu"');
        }
        if (!$user->hasRole($this->ctx->site()->readRole)) {
            return $this->error($res, 403, 'No access to this site');
        }
        return null;
    }

    private function pageUrl(string $path): string
    {
        $view = PathGuard::basename($path) === PageRepository::INDEX ? PathGuard::parent($path) : $path;
        return $this->ctx->linkBase() . ($view === '' ? '/' : '/p/' . $view);
    }

    private function meta(string $path, Descriptor $d): array
    {
        return [
            'path' => $path,
            'title' => $d->title !== '' ? $d->title : PathGuard::basename($path),
            'tags' => $d->tags,
            'status' => $d->status,
            'version' => $d->versionLabel(),
            'revision' => $d->revision,
            'modified_by' => $d->modifiedBy,
            'modified_at' => $d->modifiedAt,
            'review_due' => $d->reviewDue,
            'url' => $this->pageUrl($path),
        ];
    }

    public function pages(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        if ($r = $this->denied($req, $res)) {
            return $r;
        }
        $user = $this->user($req);
        $out = [];
        foreach ($this->repo()->allPagePaths() as $p) {
            if ($this->acl->canRead($user, $p)) {
                $out[] = $this->meta($p, $this->repo()->descriptor($p));
            }
        }
        return $this->json($res, ['site' => $this->ctx->site()->id, 'pages' => $out]);
    }

    private function apiPath(ServerRequestInterface $req, array $args): ?string
    {
        try {
            $path = PathGuard::normalize(rawurldecode((string)($args['path'] ?? '')));
        } catch (InvalidPathException) {
            return null;
        }
        if ($path === '' || $this->repo()->folderExists($path)) {
            $path = PathGuard::join($path, PageRepository::INDEX);
        }
        return $path;
    }

    public function page(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        if ($r = $this->denied($req, $res)) {
            return $r;
        }
        $path = $this->apiPath($req, $args);
        $page = $path !== null ? $this->repo()->load($path) : null;
        if ($page === null) {
            return $this->error($res, 404, 'Page not found');
        }
        if (!$this->acl->canRead($this->user($req), $path)) {
            return $this->error($res, 403, 'No read access to this page');
        }
        $data = $this->meta($path, $page->descriptor) + ['markdown' => $page->markdown];
        if (($req->getQueryParams()['format'] ?? '') === 'html') {
            $data['html'] = $this->renderer->render($page->markdown, $page->folder(), $this->links)['html'];
        }
        return $this->json($res, $data);
    }

    public function put(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        if ($r = $this->denied($req, $res)) {
            return $r;
        }
        $user = $this->user($req);
        $path = $this->apiPath($req, $args);
        if ($path === null) {
            return $this->error($res, 400, 'Invalid page path (lowercase letters, digits, "-" and "_")');
        }
        $body = $req->getParsedBody();
        if (!is_array($body) || !is_string($body['markdown'] ?? null)) {
            return $this->error($res, 400, 'JSON body with "markdown" expected');
        }
        if (strlen($body['markdown']) > self::MAX_BYTES) {
            return $this->error($res, 413, 'Page too large');
        }
        $existing = $this->repo()->load($path);
        $parent = PathGuard::parent($path);
        if ($existing === null && !$this->repo()->folderExists($parent)) {
            return $this->error($res, 404, 'Folder does not exist: /' . $parent);
        }
        $allowed = $existing !== null ? $this->acl->canEdit($user, $path) : $this->acl->canEditFolder($user, $parent);
        if (!$allowed) {
            return $this->error($res, 403, 'No write access (token scope "write" needed)');
        }
        $locks = $this->svc->locks($this->ctx->site());
        if ($locks->isLockedByOther($path, $user->name)) {
            return $this->error($res, 409, 'The page is being edited by ' . ($locks->get($path)['user'] ?? '?'));
        }
        $d = $existing?->descriptor ?? new Descriptor();
        if (isset($body['base_revision']) && $existing !== null && (int)$body['base_revision'] !== $d->revision) {
            return $this->error($res, 409, 'The page changed since revision ' . (int)$body['base_revision'] . ' (now ' . $d->revision . ')');
        }
        if (is_string($body['title'] ?? null)) {
            $d->title = mb_substr(trim($body['title']), 0, 200);
        } elseif ($existing === null) {
            $d->title = preg_match('/^#\s+(.+)$/m', $body['markdown'], $m) ? mb_substr(trim($m[1]), 0, 200)
                : ucfirst(str_replace(['-', '_'], ' ', PathGuard::basename($path)));
        }
        if (isset($body['tags']) && (is_array($body['tags']) || is_string($body['tags']))) {
            $d->setTags($body['tags']);
        }
        if (is_string($body['status'] ?? null) && in_array($body['status'], Descriptor::STATUSES, true)) {
            $d->status = $body['status'];
        }
        if (is_string($body['review_due'] ?? null)) {
            $d->setReviewDue($body['review_due']);
        }
        $d->comment = mb_substr(is_string($body['comment'] ?? null) ? $body['comment'] : 'API', 0, 500);
        $d->minorEdit = $existing !== null && !empty($body['minor']);
        $markdown = str_replace(["\r\n", "\r"], "\n", self::utf8($body['markdown']));
        if ($existing !== null && $existing->markdown === $markdown && !isset($body['title']) && !isset($body['tags']) && !isset($body['status'])) {
            return $this->json($res, ['state' => 'unchanged', 'revision' => $d->revision] + $this->meta($path, $d));
        }
        $page = new Page($path, $markdown, $d);
        try {
            $r = $this->svc->writer($this->ctx->site())->submit($page, $user, $this->ctx->site()->review, $this->repo()->approvalsRequired($path));
        } catch (InvalidPathException $e) {
            return $this->error($res, 400, $e->getMessage());
        }
        $this->audit($req, $r['state'] === 'review' ? 'review.submit' : 'page.save', ['path' => $path, 'rev' => $r['revision'], 'via' => 'api']);
        if ($r['state'] !== 'review') {
            $this->svc->contributions($this->ctx->site())->record(\Pdocu\Stats\ContributionLog::kindOf($existing === null, $d->minorEdit), $user->name, $path);
        }
        return $this->json($res, ['state' => $r['state'], 'revision' => $r['revision']] + $this->meta($path, $d), $existing === null ? 201 : 200);
    }

    public function search(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        if ($r = $this->denied($req, $res)) {
            return $r;
        }
        $q = mb_substr(trim((string)($req->getQueryParams()['q'] ?? '')), 0, 200);
        if ($q === '') {
            return $this->error($res, 400, 'Parameter q missing');
        }
        $user = $this->user($req);
        $index = $this->svc->index($this->ctx->site());
        if (!$index->exists()) {
            $index->rebuild($this->repo());
        }
        $hits = $index->search($q, fn(string $p): bool => $this->repo()->pageExists($p) && $this->acl->canRead($user, $p), 50);
        return $this->json($res, ['query' => $q, 'results' => array_map(fn($h) => [
            'path' => $h['path'], 'title' => $h['title'], 'tags' => $h['tags'], 'excerpt' => $h['excerpt'],
            'score' => $h['score'], 'url' => $this->pageUrl($h['path']),
        ], $hits)]);
    }

    // --- Admin → API tokens (site admins) --------------------------------------------

    public function tokens(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        if (!$this->acl->isAdmin($this->user($req))) {
            $this->deny($req, $this->t->t('err_admin_only'));
        }
        if (!$this->svc->apiEnabled()) {
            $this->notFound($req, $this->t->t('feature_disabled'));
        }
        $new = $_SESSION['pdocu_new_token'] ?? null;
        unset($_SESSION['pdocu_new_token']);
        $base = $req->getUri()->withPath($this->ctx->linkBase() . '/api/v1')->withQuery('')->withFragment('');
        return $this->view->render($req, $res, 'admin/api.twig', [
            'tokens' => $this->svc->apiTokens($this->ctx->site())->all(),
            'new_token' => is_array($new) ? $new : null,
            'api_base' => (string)$base,
        ]);
    }

    public function tokenAction(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $user = $this->user($req);
        if (!$this->acl->isAdmin($user)) {
            $this->deny($req, $this->t->t('err_admin_only'));
        }
        if (!$this->svc->apiEnabled()) {
            $this->notFound($req, $this->t->t('feature_disabled'));
        }
        $b = $this->body($req);
        $store = $this->svc->apiTokens($this->ctx->site());
        if ($this->str($b, 'action') === 'revoke') {
            $store->revoke($this->str($b, 'id'));
            $this->audit($req, 'api.revoke', ['id' => $this->str($b, 'id')]);
            View::flash('success', $this->t->t('api_token_revoked'));
        } else {
            $name = $this->str($b, 'name');
            $scope = $this->str($b, 'scope');
            $t = $store->create($name, $scope, $user->name, (int)$this->str($b, 'days', '0'));
            $_SESSION['pdocu_new_token'] = ['token' => $t['token'], 'name' => $name];
            $this->audit($req, 'api.create', ['id' => $t['id'], 'name' => $name, 'scope' => $scope]);
        }
        return $this->redirect($res, '/admin/api');
    }
}
