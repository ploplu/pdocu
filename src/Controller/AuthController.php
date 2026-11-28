<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\LocalUserStore;
use Pdocu\Auth\LoginThrottle;
use Pdocu\Auth\UserPreferences;
use Pdocu\Auth\UserResolver;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Sign-in options:
 *  - /login/  : integrated authentication by the web server (IIS Windows auth / Kerberos …);
 *               the detected name is remembered in the session.
 *  - /signin  : form for local accounts (data/auth/users.json).
 *  - /account : local users change their password.
 */
final class AuthController extends BaseController
{
    public function __construct(
        string $basePath,
        private readonly UserResolver $users,
        private readonly Translator $t,
        private readonly View $view,
        private readonly LocalUserStore $local,
        private readonly LoginThrottle $throttle,
        private readonly array $config,
        private readonly \Pdocu\Auth\UserPreferences $prefs,
        private readonly \Pdocu\Theme\ThemeRegistry $themes,
        private readonly \Pdocu\Settings\Settings $settings,
    ) {
        parent::__construct($basePath);
    }

    private function localEnabled(): bool
    {
        return (bool)($this->config['local_users']['enabled'] ?? true);
    }

    private function windowsEnabled(): bool
    {
        return (bool)($this->config['auth']['login_route'] ?? true);
    }

    private function returnTo(ServerRequestInterface $req): string
    {
        $r = $req->getQueryParams()['return'] ?? $this->body($req)['return'] ?? '/';
        $r = is_string($r) ? $r : '/';
        // Only allow local paths below the base path (no open redirects).
        if (!str_starts_with($r, '/') || str_starts_with($r, '//') || str_contains($r, '\\') || preg_match('/[\x00-\x1f]/', $r)) {
            return '/';
        }
        if ($this->basePath !== '' && str_starts_with($r, $this->basePath)) {
            $r = substr($r, strlen($this->basePath)) ?: '/';
        }
        if (in_array(strtok($r, '?'), ['/signin', '/logout', '/login', '/login/'], true)) {
            return '/';
        }
        return $r;
    }

    private static function clearIdentity(): void
    {
        unset($_SESSION['pdocu_user'], $_SESSION['pdocu_local'], $_SESSION['pdocu_local_ver']);
        foreach (array_keys($_SESSION) as $k) {
            if (str_starts_with((string)$k, 'pdocu_groups_')) {
                unset($_SESSION[$k]);
            }
        }
    }

    /** GET /login/ — protected by the web server's integrated authentication. */
    public function login(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $raw = $this->users->fromServer($req->getServerParams());
        if ($raw === null || $raw === '') {
            View::flash('error', $this->t->t('login_failed'));
        } else {
            self::clearIdentity();
            session_regenerate_id(true);
            $_SESSION['pdocu_user'] = $raw;
            $this->audit($req, 'login.windows', ['account' => $raw]);
        }
        return $this->redirect($res, $this->returnTo($req));
    }

    /** GET /signin — choice of sign-in methods / local sign-in form. */
    public function signinForm(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        return $this->renderSignin($req, $res);
    }

    private function renderSignin(ServerRequestInterface $req, ResponseInterface $res, ?string $error = null, int $status = 200): ResponseInterface
    {
        if (!$this->localEnabled()) {
            return $this->redirect($res, '/login/?return=' . rawurlencode($this->basePath . $this->returnTo($req)));
        }
        return $this->view->render($req, $res, 'signin.twig', [
            'return' => $this->basePath . $this->returnTo($req),
            'windows_enabled' => $this->windowsEnabled(),
            'username' => $this->str($this->body($req), 'username'),
            'error' => $error,
            'no_site' => true,
        ], $status);
    }

    /** POST /signin */
    public function signin(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        if (!$this->localEnabled()) {
            $this->notFound($req);
        }
        $b = $this->body($req);
        $name = LocalUserStore::normalizeName($this->str($b, 'username'));
        $password = is_string($b['password'] ?? null) ? $b['password'] : '';
        $ip = (string)($req->getServerParams()['REMOTE_ADDR'] ?? '');

        $wait = $this->throttle->blockedFor($name, $ip);
        if ($wait > 0) {
            $this->audit($req, 'login.blocked', ['account' => $name]);
            return $this->renderSignin($req, $res, $this->t->t('login_locked', ['minutes' => (int)ceil($wait / 60)]), 429);
        }
        $account = ($name !== '' && $password !== '' && strlen($password) <= 1024) ? $this->local->verify($name, $password) : null;
        if ($account === null) {
            $this->throttle->failure($name, $ip);
            $this->audit($req, 'login.failed', ['account' => mb_substr($name, 0, 64)]);
            usleep(random_int(150_000, 400_000));
            return $this->renderSignin($req, $res, $this->t->t('login_invalid'), 401);
        }

        $this->throttle->success($name, $ip);
        self::clearIdentity();
        session_regenerate_id(true);
        $_SESSION['pdocu_local'] = $account->username;
        $_SESSION['pdocu_local_ver'] = $account->sessionVersion();
        $_SESSION['pdocu_start'] = time();
        $account->lastLogin = self::now();
        $this->local->save($account);
        $this->audit($req, 'login.local', ['account' => $account->username]);

        if ($account->mustChange) {
            View::flash('info', $this->t->t('pw_change_required'));
            return $this->redirect($res, '/account');
        }
        return $this->redirect($res, $this->returnTo($req));
    }

    /** GET /account */
    public function account(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        return $this->renderAccount($req, $res);
    }

    private function renderAccount(ServerRequestInterface $req, ResponseInterface $res, array $errors = [], int $status = 200): ResponseInterface
    {
        $user = $this->user($req);
        if (!$user->isAuthenticated()) {
            return $this->redirect($res, '/signin?return=' . rawurlencode($this->basePath . '/account'));
        }
        return $this->view->render($req, $res, 'account.twig', [
            // local accounts: profile + password; directory users: preferences only
            'account' => $user->isLocal() ? $this->local->get($user->name) : null,
            'errors' => $errors,
            'min_length' => (int)($this->config['local_users']['min_password_length'] ?? 10),
            'themes' => $this->themes->all(),
            'user_themes' => $this->userThemesAllowed(),
            'my_theme' => $this->prefs->get($user, 'theme'),
            'my_scheme' => $this->myScheme($req, $user),
            'my_lang' => $this->prefs->get($user, 'lang'),
            'no_site' => true,
        ], $status);
    }

    /** saved choice, else what this browser uses today */
    private function myScheme(ServerRequestInterface $req, \Pdocu\Auth\User $user): string
    {
        foreach ([$this->prefs->get($user, 'scheme'), (string)($req->getCookieParams()['pdocu_scheme'] ?? '')] as $s) {
            if (in_array($s, UserPreferences::SCHEMES, true)) {
                return $s;
            }
        }
        return 'auto';
    }

    private function userThemesAllowed(): bool
    {
        return $this->settings->get('user_themes') !== 'off';
    }

    /**
     * POST /account/preferences — personal theme, light/dark mode and language (every signed-in user).
     * Only the fields sent are changed: the header's appearance menu posts just "scheme"
     * (as JSON request, answered with 204).
     */
    public function savePreferences(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $user = $this->user($req);
        if (!$user->isAuthenticated()) {
            $this->deny($req);
        }
        $b = $this->body($req);
        $values = [];
        if (array_key_exists('theme', $b) && $this->userThemesAllowed()) {
            $theme = $this->str($b, 'theme');
            $values['theme'] = $this->themes->get($theme) !== null ? $theme : '';
        }
        if (array_key_exists('scheme', $b)) {
            $scheme = $this->str($b, 'scheme');
            $values['scheme'] = in_array($scheme, UserPreferences::SCHEMES, true) ? $scheme : 'auto';
        }
        if (array_key_exists('lang', $b)) {
            $lang = $this->str($b, 'lang');
            $values['lang'] = in_array($lang, $this->t->languages(), true) ? $lang : '';
            if ($values['lang'] !== '') {
                $_SESSION['pdocu_lang'] = $values['lang'];
                $this->t->setLang($values['lang']);   // the "saved" message in the new language
            } else {
                unset($_SESSION['pdocu_lang']);   // automatic: site default, then the browser
            }
        }
        if ($values !== []) {
            $this->prefs->set($user, $values);
            $this->audit($req, 'preferences.save', $values);
        }
        if (isset($values['scheme'])) {
            // keep the browser cookie in line, so the page is right even before the server is asked
            $res = $res->withAddedHeader('Set-Cookie', sprintf(
                'pdocu_scheme=%s; Path=/; Max-Age=%d; SameSite=Lax%s',
                $values['scheme'],
                $values['scheme'] === 'auto' ? 0 : 31536000,
                ($req->getUri()->getScheme() === 'https') ? '; Secure' : '',
            ));
        }
        if (str_contains($req->getHeaderLine('Accept'), 'application/json')) {
            return $res->withStatus(204);
        }
        View::flash('success', $this->t->t('saved'));
        return $this->redirect($res, '/account');
    }

    /** POST /account — change own password (and display name). */
    public function saveAccount(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $user = $this->user($req);
        $account = $user->isLocal() ? $this->local->get($user->name) : null;
        if ($account === null) {
            $this->deny($req);
        }
        $b = $this->body($req);
        $account->displayName = mb_substr($this->str($b, 'display_name'), 0, 120);

        $current = is_string($b['current_password'] ?? null) ? $b['current_password'] : '';
        $new = is_string($b['new_password'] ?? null) ? $b['new_password'] : '';
        $repeat = is_string($b['repeat_password'] ?? null) ? $b['repeat_password'] : '';
        if ($new !== '' || $account->mustChange) {
            $errors = [];
            if ($this->local->verify($account->username, $current) === null) {
                $errors[] = 'pw_current_wrong';
            }
            if ($new !== $repeat) {
                $errors[] = 'pw_mismatch';
            }
            if ($new !== '' && $current !== '' && hash_equals($current, $new)) {
                $errors[] = 'pw_same';
            }
            $errors = array_merge($errors, $this->local->checkPolicy($new, $account->username));
            if ($errors !== []) {
                $this->audit($req, 'password.change_failed');
                return $this->renderAccount($req, $res, array_values(array_unique($errors)), 422);
            }
            $this->local->setPassword($account, $new);
            $account->mustChange = false;
            // keep this session, end all others (they carry the old session version)
            session_regenerate_id(true);
            $_SESSION['pdocu_local_ver'] = $account->sessionVersion();
            $this->audit($req, 'password.change');
            View::flash('success', $this->t->t('pw_changed'));
        } else {
            View::flash('success', $this->t->t('saved'));
        }
        $this->local->save($account);
        return $this->redirect($res, '/account');
    }

    public function logout(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->audit($req, 'logout');
        self::clearIdentity();
        session_regenerate_id(true);
        View::flash('info', $this->t->t('logged_out'));
        return $this->redirect($res, '/');
    }
}
