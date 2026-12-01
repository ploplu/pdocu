<?php
declare(strict_types=1);

namespace Pdocu\Http;

use Pdocu\Auth\RoleResolver;
use Pdocu\Auth\UserResolver;
use Pdocu\I18n\Translator;
use Pdocu\Site\SiteContext;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Resolves the current user + role (for the active site) and the UI language.
 * The user is available as request attribute "user".
 * Services are fetched lazily because they depend on the site chosen before.
 */
final class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly ContainerInterface $c)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        /** @var SiteContext $ctx */
        $ctx = $this->c->get(SiteContext::class);
        /** @var RoleResolver $roles */
        $roles = $this->c->get(RoleResolver::class);
        /** @var Translator $translator */
        $translator = $this->c->get(Translator::class);

        // REST API with a token of this site (Admin → API tokens): no session, no cookies needed
        if (preg_match('#/api/v1(/|$)#', $request->getUri()->getPath())
            && !($this->c->get('config')['api']['enabled'] ?? true)) {
            $r = (new \Slim\Psr7\Factory\ResponseFactory())->createResponse(404)->withHeader('Content-Type', 'application/json; charset=utf-8');
            $r->getBody()->write('{"error":"The API is switched off"}');
            return $r;
        }
        if (preg_match('#/api/v1(/|$)#', $request->getUri()->getPath())
            && preg_match('/^Bearer\s+(\S+)$/i', $request->getHeaderLine('Authorization'), $m)) {
            $tok = $ctx->isResolved() ? $this->c->get(\Pdocu\Site\SiteServices::class)->apiTokens($ctx->site())->verify($m[1]) : null;
            if ($tok === null) {
                $r = (new \Slim\Psr7\Factory\ResponseFactory())->createResponse(401)
                    ->withHeader('Content-Type', 'application/json; charset=utf-8')
                    ->withHeader('WWW-Authenticate', 'Bearer realm="pdocu", error="invalid_token"');
                $r->getBody()->write('{"error":"Invalid or expired token"}');
                return $r;
            }
            $name = 'api-' . (\Pdocu\Content\PathGuard::slugify($tok['name']) ?: $tok['id']);
            $apiUser = new \Pdocu\Auth\User($name, '', 'API: ' . $tok['name'], 'api');
            $apiUser->displayName = 'API: ' . $tok['name'];
            $apiUser->role = $tok['scope'] === 'write' ? \Pdocu\Auth\Role::EDITOR : \Pdocu\Auth\Role::READER;
            $apiUser->globalRole = \Pdocu\Auth\Role::PUBLIC;
            $this->remember($apiUser);
            return $handler->handle($request->withAttribute('user', $apiUser)->withAttribute('api_token', $tok));
        }

        $user = $this->c->get(UserResolver::class)->resolve($request);
        if ($user->isLocal()) {
            $account = $this->c->get(\Pdocu\Auth\LocalUserStore::class)->get($user->name);
            // account deleted / disabled / password changed elsewhere → end this session
            if ($account === null || !$account->active
                || !hash_equals($account->sessionVersion(), (string)($_SESSION['pdocu_local_ver'] ?? ''))) {
                unset($_SESSION['pdocu_local'], $_SESSION['pdocu_local_ver']);
                session_regenerate_id(true);
                $user = \Pdocu\Auth\User::anonymous();
            } else {
                $user->localRole = $account->role;
                $user->displayName = $account->displayName;
                if ($account->mustChange && !$this->allowedDuringPasswordChange($request, $ctx->basePath())) {
                    return (new \Slim\Psr7\Factory\ResponseFactory())->createResponse(303)
                        ->withHeader('Location', $ctx->basePath() . '/account');
                }
            }
        }
        $sso = $_SESSION['pdocu_sso'] ?? null;
        if (is_array($sso) && $user->source === 'session' && ($sso['name'] ?? null) === $user->name && ($sso['display'] ?? '') !== '') {
            $user->displayName = (string)$sso['display'];
        }
        // MFA made mandatory while this person was signed in without it: sign in again
        if (empty($_SESSION['pdocu_mfa_ok']) && \Pdocu\Auth\Mfa::kindOf($user) !== null) {
            $mfa = $this->c->get(\Pdocu\Auth\Mfa::class);
            if (in_array($mfa->mode(), ['admins', 'all'], true) && $mfa->requiredFor($user)) {
                unset($_SESSION['pdocu_local'], $_SESSION['pdocu_local_ver'], $_SESSION['pdocu_user'], $_SESSION['pdocu_auth']);
                session_regenerate_id(true);
                View::flash('info', $translator->t('mfa_signin_again'));
                $user = \Pdocu\Auth\User::anonymous();
            }
        }
        // guest access through magic links: re-checked on every request (revoked / expired → gone)
        if (!empty($_SESSION['pdocu_grants']) && is_array($_SESSION['pdocu_grants'])) {
            $links = $this->c->get(\Pdocu\Auth\MagicLinkStore::class);
            $enabled = (bool)($this->c->get('config')['magic_links']['enabled'] ?? true);
            foreach ($_SESSION['pdocu_grants'] as $siteId => $linkId) {
                $l = $enabled ? $links->get((string)$linkId) : null;
                if ($l === null || $l['site'] !== (string)$siteId || !\Pdocu\Auth\MagicLinkStore::isActive($l)) {
                    unset($_SESSION['pdocu_grants'][$siteId]);
                    continue;
                }
                $user->grants[(string)$siteId] = (string)$l['label'];
            }
        }
        $user->globalRole = $roles->roleFor($user);
        $user->role = $ctx->isResolved() ? $roles->roleFor($user, $ctx->site()) : $user->globalRole;
        // frozen versions are read-only for everyone
        if ($ctx->isResolved() && $ctx->site()->isVersion() && \Pdocu\Auth\Role::atLeast($user->role, \Pdocu\Auth\Role::READER)) {
            $user->role = \Pdocu\Auth\Role::READER;
        }

        // Language: ?lang= → account (signed in) → session → site default → Accept-Language → config default
        $prefs = $this->c->get(\Pdocu\Auth\UserPreferences::class);
        $mine = $prefs->get($user, 'lang');
        $mine = in_array($mine, $translator->languages(), true) ? $mine : null;
        $lang = $request->getQueryParams()['lang'] ?? null;
        if (is_string($lang) && in_array($lang, $translator->languages(), true)) {
            $_SESSION['pdocu_lang'] = $lang;
            // the language menu also updates a signed-in user's saved language
            if ($user->isAuthenticated() && $mine !== null && $mine !== $lang) {
                $prefs->set($user, ['lang' => $lang]);
                $mine = $lang;
            }
        }
        $lang = $mine
            ?? $_SESSION['pdocu_lang']
            ?? ($ctx->isResolved() && $ctx->site()->lang !== '' ? $ctx->site()->lang : null)
            ?? $translator->negotiate($request->getHeaderLine('Accept-Language'));
        if (is_string($lang)) {
            $translator->setLang($lang);
        }

        $this->remember($user);
        return $handler->handle($request->withAttribute('user', $user));
    }

    /** The reader of this request, for services without access to the request ({{include}} checks). */
    private function remember(\Pdocu\Auth\User $user): void
    {
        if ($this->c instanceof \DI\Container) {
            $this->c->set('current_user', $user);
        }
    }

    /** While a password change is required only the account page and sign-out are reachable. */
    private function allowedDuringPasswordChange(ServerRequestInterface $request, string $base): bool
    {
        $path = $request->getUri()->getPath();
        $rel = $base !== '' && str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
        return in_array($rel, ['/account', '/logout'], true);
    }
}
