<?php
declare(strict_types=1);

namespace Pdocu\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Hardened PHP session: strict mode (no session fixation with forged ids),
 * cookies only, HttpOnly + SameSite=Lax (+ Secure on HTTPS), idle and absolute timeout.
 * With $persistent the cookie outlives the browser (until the absolute timeout); sessions
 * started before $signedOutBefore (Admin → "Sign out everyone") are ended.
 */
final class SessionMiddleware implements MiddlewareInterface
{
    /** cookie name when the session is shared across subdomains (separate from host-only cookies) */
    public const SHARED_NAME = 'PDOCUSID';
    public const HOST_NAME = 'PDOCUSESSID';

    /**
     * @param string|null $cookieDomain "auto" = shared parent domain of the site hosts,
     *                                  null/'' = host-only, otherwise an explicit domain
     * @param list<string> $siteHosts concrete host names of all sites (for "auto")
     */
    public function __construct(
        private readonly string $basePath,
        private readonly ?string $savePath = null,
        private readonly ?string $cookieDomain = 'auto',
        private readonly int $idleTimeout = 28800,       // 8 h
        private readonly int $absoluteTimeout = 86400,   // 24 h
        private readonly array $siteHosts = [],
        private readonly bool $persistent = false,
        private readonly int $signedOutBefore = 0,
    ) {
    }

    /** Cookie domain for a request host, or '' for a host-only cookie. */
    public function domainFor(string $host): string
    {
        $host = strtolower(preg_replace('/:\d+$/', '', trim($host)) ?? '');
        if ($this->cookieDomain === null || $this->cookieDomain === '') {
            return '';
        }
        if ($this->cookieDomain !== 'auto') {
            $d = ltrim(strtolower($this->cookieDomain), '.');
            // only valid if the request actually is on that domain
            return $host === $d || str_ends_with($host, '.' . $d) ? $d : '';
        }
        return self::sharedDomain($host, $this->siteHosts);
    }

    /**
     * Shortest parent domain that the request host shares with another site host,
     * e.g. erp.docs.example.com + admin.docs.example.com → docs.example.com.
     * @param list<string> $hosts
     */
    public static function sharedDomain(string $host, array $hosts): string
    {
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) || !str_contains($host, '.')) {
            return '';
        }
        $mine = array_reverse(explode('.', $host));
        $best = '';
        foreach ($hosts as $other) {
            $other = strtolower($other);
            if ($other === $host || filter_var($other, FILTER_VALIDATE_IP)) {
                continue;
            }
            $theirs = array_reverse(explode('.', $other));
            $common = [];
            foreach ($mine as $i => $label) {
                if (($theirs[$i] ?? null) !== $label) {
                    break;
                }
                $common[] = $label;
            }
            if (count($common) < 2) {
                continue;
            }
            $domain = implode('.', array_reverse($common));
            // never a public suffix like co.uk / com.au (browsers would drop the cookie)
            if (count($common) === 2 && preg_match('/^(co|com|net|org|gov|edu|ac|or|ne|go|gv)\.[a-z]{2}$/', $domain)) {
                continue;
            }
            if ($best === '' || strlen($domain) < strlen($best)) {
                $best = $domain;
            }
        }
        return $best;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            $server = $request->getServerParams();
            $https = (!empty($server['HTTPS']) && strtolower((string)$server['HTTPS']) !== 'off')
                || $request->getUri()->getScheme() === 'https';
            if ($this->savePath !== null) {
                \Pdocu\Util\AtomicFile::ensureDir($this->savePath);
                session_save_path($this->savePath);
            }
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');
            ini_set('session.use_trans_sid', '0');
            // caching headers are set per response (SecurityMiddleware / asset controllers)
            session_cache_limiter('');
            // PHP's garbage collection must not remove sessions before the idle timeout (default: 24 min)
            ini_set('session.gc_maxlifetime', (string)max(1440, $this->idleTimeout));
            $domain = $this->domainFor($request->getUri()->getHost());
            session_name($domain !== '' ? self::SHARED_NAME : self::HOST_NAME);
            session_set_cookie_params([
                'lifetime' => $this->persistent ? $this->absoluteTimeout : 0,
                'path' => $this->basePath === '' ? '/' : $this->basePath . '/',
                'domain' => $domain,
                'secure' => $https,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_start();

            $now = time();
            $last = (int)($_SESSION['pdocu_last'] ?? $now);
            $start = (int)($_SESSION['pdocu_start'] ?? $now);
            if ($now - $last > $this->idleTimeout || $now - $start > $this->absoluteTimeout
                || ($this->signedOutBefore > 0 && $start < $this->signedOutBefore)) {
                $_SESSION = [];
                session_regenerate_id(true);
                $start = $now;
            }
            $_SESSION['pdocu_last'] = $now;
            $_SESSION['pdocu_start'] = $start;
        }
        return $handler->handle($request);
    }
}
