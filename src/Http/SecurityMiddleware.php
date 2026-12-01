<?php
declare(strict_types=1);

namespace Pdocu\Http;

use Pdocu\Site\SiteRegistry;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Default security rules applied to every response / request:
 *  - Content-Security-Policy (no inline scripts, no plugins, no framing by other sites)
 *  - X-Content-Type-Options, Referrer-Policy, Permissions-Policy, COOP, X-Frame-Options
 *  - HSTS on HTTPS (configurable)
 *  - optional host allow-list (protects against Host header injection)
 *  - same-origin check for state changing requests (in addition to the CSRF token)
 *  - no caching of pages for signed-in users
 */
final class SecurityMiddleware implements MiddlewareInterface
{
    /** @param array<string,mixed> $config "security" config section */
    public function __construct(
        private readonly array $config,
        private readonly SiteRegistry $sites,
        private readonly ResponseFactoryInterface $responses,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $host = strtolower($request->getUri()->getHost());
        if (!$this->hostAllowed($host)) {
            return $this->plain(400, 'Unknown host');
        }
        if (!in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true) && !$this->sameOrigin($request)
            && !str_ends_with($request->getUri()->getPath(), '/saml/acs')) {
            return $this->plain(403, 'Cross-site request blocked');
        }

        $response = $handler->handle($request);
        return $this->headers($request, $response);
    }

    public function hostAllowed(string $host): bool
    {
        $allowed = array_map('strtolower', (array)($this->config['trusted_hosts'] ?? []));
        if ($allowed === []) {
            return true;
        }
        if (in_array($host, $allowed, true) || $this->sites->byHost($host) !== null) {
            return true;
        }
        foreach ($allowed as $a) {
            if (str_starts_with($a, '*.') && str_ends_with($host, substr($a, 1))) {
                return true;
            }
        }
        return false;
    }

    /** Browsers send Origin / Sec-Fetch-Site on POST; reject other sites. */
    public function sameOrigin(ServerRequestInterface $request): bool
    {
        $fetchSite = strtolower($request->getHeaderLine('Sec-Fetch-Site'));
        if ($fetchSite === 'cross-site') {
            return false;
        }
        $origin = $request->getHeaderLine('Origin');
        if ($origin === '' || $origin === 'null') {
            return $origin === '' ; // "null" origins (sandboxed frames, file://) are rejected
        }
        // Compare host names only: behind TLS-terminating proxies scheme and port differ.
        $o = parse_url($origin);
        return strcasecmp((string)($o['host'] ?? ''), $request->getUri()->getHost()) === 0;
    }

    private function headers(ServerRequestInterface $request, ResponseInterface $r): ResponseInterface
    {
        $imgSrc = "'self' data: blob:" . (($this->config['external_images'] ?? true) ? ' https:' : '');
        // a page that embeds an external editor (draw.io on the edit page) names its origin
        $frame = "'self'";
        $extra = $r->getHeaderLine('X-Pdocu-Frame-Src');
        if (preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $extra)) {
            $frame .= ' ' . $extra;
        }
        $r = $r->withoutHeader('X-Pdocu-Frame-Src');
        $csp = (string)($this->config['csp'] ?? '') ?: implode('; ', [
            "default-src 'self'",
            "script-src 'self'",
            // Toast UI and the editor set inline style attributes
            "style-src 'self' 'unsafe-inline'",
            "img-src $imgSrc",
            "font-src 'self' data:",
            "connect-src 'self'",
            "frame-src $frame",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ]);
        if (!$r->hasHeader('Content-Security-Policy')) {
            $r = $r->withHeader('Content-Security-Policy', $csp);
        }
        $r = $r->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'SAMEORIGIN')
            ->withHeader('Referrer-Policy', 'same-origin')
            ->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()')
            ->withHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->withHeader('Cross-Origin-Resource-Policy', 'same-origin')
            ->withoutHeader('X-Powered-By');

        $https = $request->getUri()->getScheme() === 'https';
        $hsts = (int)($this->config['hsts_max_age'] ?? 31536000);
        if ($https && $hsts > 0) {
            $r = $r->withHeader('Strict-Transport-Security', 'max-age=' . $hsts);
        }
        // Pages may contain restricted content: never store them in shared caches.
        if (!$r->hasHeader('Cache-Control') || str_contains($r->getHeaderLine('Content-Type'), 'text/html')) {
            $r = $r->withHeader('Cache-Control', 'private, no-store, max-age=0');
        }
        if (function_exists('header_remove')) {
            @header_remove('X-Powered-By');
        }
        return $r;
    }

    private function plain(int $status, string $message): ResponseInterface
    {
        $r = $this->responses->createResponse($status)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        $r->getBody()->write($message);
        return $r;
    }
}
