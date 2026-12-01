<?php
declare(strict_types=1);

namespace Pdocu\Site;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpNotFoundException;

/**
 * Selects the active site:
 *   1. path prefix  /s/<id>/…      (always works, e.g. on the main host)
 *   2. host name    erp.docs.example.com  (sites.xml <host> / <host-pattern>)
 *   3. default site (or the only site)
 *   4. otherwise    → neutral start page (/start); sites are never listed
 * The prefix is stripped from the request path so all routes work unchanged.
 */
final class SiteMiddleware implements MiddlewareInterface
{
    /** routes that work without a site */
    private const GLOBAL_ROUTES = ['/start', '/search', '/login', '/login/', '/logout', '/signin', '/signin/mfa', '/account', '/account/preferences', '/account/mfa', '/account/mfa/disable', '/account/mfa/recovery', '/setup', '/setup/code',
        '/signin/oidc', '/signin/oidc/callback', '/signin/saml', '/saml/acs', '/saml/metadata'];

    public function __construct(
        private readonly SiteContext $ctx,
        private readonly ResponseFactoryInterface $responses,
        /** @var (\Closure(Site,string):?Site)|null frozen version of a site by slug */
        private readonly ?\Closure $versionSite = null,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $registry = $this->ctx->registry();
        $base = $this->ctx->basePath();
        $uri = $request->getUri();
        $path = $uri->getPath();
        $rel = $base !== '' && str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
        $rel = $rel === '' ? '/' : $rel;

        $this->ctx->setRequestInfo($path . ($uri->getQuery() !== '' ? '?' . $uri->getQuery() : ''), $uri->getScheme() ?: 'http', $uri->getPort());

        $prefixed = (bool)preg_match('#^/s/([a-z0-9][a-z0-9_-]*)(/.*)?$#', $rel, $m);
        $hostSite = $registry->byHost($uri->getHost());

        if ($hostSite !== null) {
            // Host-bound site: isolated from the others.
            if ($prefixed) {
                if ($m[1] !== $hostSite->id) {
                    throw new HttpNotFoundException($request, 'Not found');
                }
                return $this->responses->createResponse(301)->withHeader('Location', $base . ($m[2] ?? '/'));
            }
            if ($rel === '/start') {
                return $this->responses->createResponse(302)->withHeader('Location', $base . '/');
            }
            $this->ctx->set($hostSite, '', 'host');
        } elseif ($prefixed) {
            $site = $registry->get($m[1]);
            if ($site === null) {
                throw new HttpNotFoundException($request, 'Unknown site: ' . $m[1]);
            }
            if (!isset($m[2])) {
                return $this->responses->createResponse(301)->withHeader('Location', $base . '/s/' . $site->id . '/');
            }
            $this->ctx->set($site, '/s/' . $site->id, 'prefix');
            $request = $request->withUri($uri->withPath($base . $m[2]));
        } elseif ($site = $registry->default()) {
            $this->ctx->set($site, '', 'default');
        } elseif (!in_array($rel, self::GLOBAL_ROUTES, true) && !preg_match('#^/admin/(sites|settings|security|pdf|superadmins|users|update|backups|audit/all)(/|$)#', $rel)
            && !str_starts_with($rel, '/theme/') && !str_starts_with($rel, '/diagram/')) {
            return $this->responses->createResponse(302)->withHeader('Location', $base . '/start');
        }

        // a frozen documentation version: <site>/v/<slug>/… (read-only)
        if ($this->ctx->isResolved()) {
            $path = $request->getUri()->getPath();
            $inner = $base !== '' && str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
            if ($this->versionSite !== null && preg_match('#^/v/([a-z0-9][a-z0-9._-]{0,39})(/.*)?$#', $inner, $v)) {
                $version = ($this->versionSite)($this->ctx->site(), $v[1]);
                if ($version === null) {
                    throw new HttpNotFoundException($request, 'Unknown version: ' . $v[1]);
                }
                if (!isset($v[2])) {
                    return $this->responses->createResponse(301)->withHeader('Location', $this->ctx->linkBase() . '/v/' . $v[1] . '/');
                }
                if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
                    throw new \Slim\Exception\HttpForbiddenException($request, 'Versions are read-only');
                }
                $this->ctx->enterVersion($version);
                $inner = $v[2];
                $request = $request->withUri($request->getUri()->withPath($base . $inner));
            }
            $this->ctx->setInnerPath($inner);
        }

        return $handler->handle($request->withAttribute('site', $this->ctx->isResolved() ? $this->ctx->site() : null));
    }
}
