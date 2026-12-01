<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\Role;
use Pdocu\Auth\RoleResolver;
use Pdocu\Auth\User;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\Http\View;
use Pdocu\Site\Site;
use Pdocu\Site\SiteContext;
use Pdocu\Site\SiteServices;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Full-text search in the active site or across all sites the user may read.
 * Every site is filtered with its own ACL and the user's role on that site.
 */
final class SearchController extends BaseController
{
    private const MAX_RESULTS = 100;

    public function __construct(
        string $basePath,
        private readonly SiteContext $ctx,
        private readonly SiteServices $services,
        private readonly RoleResolver $roles,
        private readonly View $view,
    ) {
        parent::__construct($basePath);
    }

    public function search(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $params = $req->getQueryParams();
        $q = is_string($params['q'] ?? null) ? mb_substr(trim($params['q']), 0, 200) : '';
        $user = $this->user($req);
        $multi = count($this->ctx->registry()->all()) > 1 && !$this->ctx->isHostBound();
        $all = $multi && (!$this->ctx->isResolved() || ($params['scope'] ?? '') === 'all');

        $sites = $all ? array_values($this->ctx->registry()->all()) : [$this->ctx->site()];
        $results = [];
        $tags = [];
        foreach ($sites as $site) {
            $siteUser = $this->userOn($user, $site);
            if (!Role::atLeast($siteUser->role, $site->readRole)) {
                continue;
            }
            $repo = $this->services->repo($site);
            $acl = $this->services->acl($site);
            $index = $this->services->index($site);
            if (!$index->exists()) {
                $index->rebuild($repo);
            }
            $filter = static fn(string $p): bool => $repo->pageExists($p) && $acl->canRead($siteUser, $p);
            if ($q !== '') {
                foreach ($index->search($q, $filter, self::MAX_RESULTS) as $r) {
                    $r['site'] = $site;
                    $r['url'] = $this->pageUrl($req, $site, $r['path']);
                    $results[] = $r;
                }
            }
            foreach ($index->tagCloud($filter) as $tag => $n) {
                $tags[$tag] = ($tags[$tag] ?? 0) + $n;
            }
        }
        usort($results, static fn($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['title'], $b['title']));
        // anonymous statistics: what people search for, and what finds nothing
        if ($q !== '' && $this->ctx->isResolved() && $this->ctx->site()->stats && !str_starts_with($q, 'tag:')
            && !\Pdocu\Stats\StatsLog::isBot($req->getHeaderLine('User-Agent'))) {
            $this->services->stats($this->ctx->site())->search($q, count($results));
        }
        ksort($tags);

        return $this->view->render($req, $res, 'search.twig', [
            'q' => $q,
            'scope' => $all ? 'all' : 'site',
            'can_search_all' => $multi,
            'results' => array_slice($results, 0, self::MAX_RESULTS),
            'tags' => $tags,
            'no_site' => !$this->ctx->isResolved(),
        ]);
    }

    private function userOn(User $user, Site $site): User
    {
        if ($this->ctx->isResolved() && $site->id === $this->ctx->site()->id) {
            return $user;
        }
        $u = clone $user;
        $u->role = $this->roles->roleFor($user, $site);
        return $u;
    }

    private function pageUrl(ServerRequestInterface $req, Site $site, string $path): string
    {
        $view = PathGuard::basename($path) === PageRepository::INDEX ? PathGuard::parent($path) : $path;
        if ($this->ctx->isResolved() && $site->id === $this->ctx->site()->id) {
            return $this->ctx->linkBase() . ($view === '' ? '/' : '/p/' . $view);
        }
        return $this->ctx->urlFor($site, $req->getUri()->getHost()) . ($view === '' ? '' : 'p/' . $view);
    }
}
