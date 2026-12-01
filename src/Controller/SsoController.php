<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\Oidc;
use Pdocu\Auth\Saml;
use Pdocu\Auth\UserResolver;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Single sign-on: OpenID Connect (/signin/oidc → provider → /signin/oidc/callback) and
 * SAML 2.0 (/signin/saml → identity provider → POST /saml/acs, metadata at /saml/metadata).
 * The identity provider is responsible for MFA; groups from it map to site roles.
 */
final class SsoController extends BaseController
{
    public function __construct(
        string $basePath,
        private readonly Oidc $oidc,
        private readonly Saml $saml,
        private readonly UserResolver $users,
        private readonly Translator $t,
        private readonly array $config,
    ) {
        parent::__construct($basePath);
    }

    /** Absolute address of the installation (config sso.base_url, else from the request). */
    private function baseUrl(ServerRequestInterface $req): string
    {
        $fixed = rtrim(trim((string)($this->config['sso']['base_url'] ?? '')), '/');
        if ($fixed !== '') {
            return $fixed;
        }
        $u = $req->getUri();
        $port = $u->getPort();
        return $u->getScheme() . '://' . $u->getHost() . ($port !== null && !in_array($port, [80, 443], true) ? ':' . $port : '') . $this->basePath;
    }

    private function safeReturn(string $r): string
    {
        if (!str_starts_with($r, '/') || str_starts_with($r, '//') || str_contains($r, '\\') || preg_match('/[\x00-\x1f]/', $r)) {
            return '/';
        }
        if ($this->basePath !== '' && str_starts_with($r, $this->basePath)) {
            $r = substr($r, strlen($this->basePath)) ?: '/';
        }
        return str_starts_with($r, '/signin') || str_starts_with($r, '/saml') ? '/' : $r;
    }

    private function fail(ResponseInterface $res, ServerRequestInterface $req, string $kind, string $why): ResponseInterface
    {
        $this->audit($req, 'login.failed', ['method' => $kind, 'reason' => mb_substr($why, 0, 200)]);
        View::flash('error', $this->t->t('sso_failed', ['reason' => $why]));
        return $this->redirect($res, '/signin');
    }

    /** @param array{name:string,display:string,email:string,groups:list<string>} $id */
    private function signIn(ServerRequestInterface $req, ResponseInterface $res, array $id, string $kind, string $return): ResponseInterface
    {
        $user = $this->users->normalize($id['name'], 'session');
        if ($user->name === '') {
            return $this->fail($res, $req, $kind, 'no user name in the response');
        }
        foreach (array_keys($_SESSION) as $k) {
            if (str_starts_with((string)$k, 'pdocu_') && !in_array($k, ['pdocu_lang', 'pdocu_csrf'], true)) {
                unset($_SESSION[$k]);
            }
        }
        session_regenerate_id(true);
        $_SESSION['pdocu_user'] = $id['name'];
        $_SESSION['pdocu_auth'] = $kind;
        $_SESSION['pdocu_start'] = time();
        $_SESSION['pdocu_mfa_ok'] = true;          // the identity provider handles MFA
        $_SESSION['pdocu_sso'] = ['name' => $user->name, 'display' => mb_substr($id['display'], 0, 200), 'groups' => $id['groups']];
        $this->audit($req->withAttribute('user', $user), 'login.' . $kind, ['account' => $id['name'], 'groups' => count($id['groups'])]);
        return $this->redirect($res, $return);
    }

    public function oidcStart(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        if (!$this->oidc->enabled()) {
            $this->notFound($req);
        }
        try {
            $a = $this->oidc->authorization($this->baseUrl($req) . '/signin/oidc/callback');
        } catch (\Throwable $e) {
            return $this->fail($res, $req, 'oidc', $e->getMessage());
        }
        $_SESSION['pdocu_oidc'] = ['state' => $a['state'], 'nonce' => $a['nonce'], 'verifier' => $a['verifier'], 't' => time(),
            'return' => $this->safeReturn((string)($req->getQueryParams()['return'] ?? '/'))];
        return $res->withHeader('Location', $a['url'])->withStatus(302);
    }

    public function oidcCallback(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        if (!$this->oidc->enabled()) {
            $this->notFound($req);
        }
        $q = $req->getQueryParams();
        $p = $_SESSION['pdocu_oidc'] ?? null;
        unset($_SESSION['pdocu_oidc']);
        if (isset($q['error'])) {
            return $this->fail($res, $req, 'oidc', (string)($q['error_description'] ?? $q['error']));
        }
        if (!is_array($p) || time() - (int)$p['t'] > 900 || !hash_equals((string)$p['state'], (string)($q['state'] ?? ''))) {
            return $this->fail($res, $req, 'oidc', $this->t->t('sso_state'));
        }
        try {
            $id = $this->oidc->finish((string)($q['code'] ?? ''), $this->baseUrl($req) . '/signin/oidc/callback', (string)$p['verifier'], (string)$p['nonce']);
        } catch (\Throwable $e) {
            return $this->fail($res, $req, 'oidc', $e->getMessage());
        }
        return $this->signIn($req, $res, $id, 'oidc', (string)$p['return']);
    }

    public function samlStart(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        if (!$this->saml->enabled()) {
            $this->notFound($req);
        }
        try {
            $url = $this->saml->loginUrl($this->baseUrl($req), $this->safeReturn((string)($req->getQueryParams()['return'] ?? '/')));
        } catch (\Throwable $e) {
            return $this->fail($res, $req, 'saml', $e->getMessage());
        }
        return $res->withHeader('Location', $url)->withStatus(302);
    }

    public function samlAcs(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        if (!$this->saml->enabled()) {
            $this->notFound($req);
        }
        try {
            $id = $this->saml->finish($this->baseUrl($req));
        } catch (\Throwable $e) {
            return $this->fail($res, $req, 'saml', $e->getMessage());
        }
        return $this->signIn($req, $res, $id, 'saml', $this->safeReturn((string)($this->body($req)['RelayState'] ?? '/')));
    }

    public function samlMetadata(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        if (!$this->saml->enabled() && !class_exists(\OneLogin\Saml2\Settings::class)) {
            $this->notFound($req);
        }
        try {
            $xml = $this->saml->metadata($this->baseUrl($req));
        } catch (\Throwable $e) {
            $res->getBody()->write('SAML is not configured: ' . $e->getMessage());
            return $res->withStatus(503)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        }
        $res->getBody()->write($xml);
        return $res->withHeader('Content-Type', 'application/samlmetadata+xml; charset=utf-8');
    }
}
