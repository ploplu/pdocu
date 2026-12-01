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
        private readonly \Pdocu\Auth\Mfa $mfa,
        private readonly \Pdocu\Auth\MfaStore $mfaStore,
        private readonly ?\Pdocu\Auth\LdapAuthenticator $ldap = null,
    ) {
        parent::__construct($basePath);
    }

    /** AD username + password on the sign-in form */
    private function adEnabled(): bool
    {
        return $this->ldap !== null && !empty($this->config['ldap']['login']);
    }

    /** the sign-in form is offered when local accounts or AD sign-in are on */
    private function formEnabled(): bool
    {
        return $this->localEnabled() || $this->adEnabled();
    }

    /** @return list<array{url:string,label:string}> single sign-on buttons (OIDC / SAML) */
    private function ssoButtons(): array
    {
        $out = [];
        $o = (array)($this->config['oidc'] ?? []);
        if (!empty($o['enabled']) && ($o['issuer'] ?? '') !== '' && ($o['client_id'] ?? '') !== '') {
            $out[] = ['url' => 'signin/oidc', 'label' => trim((string)($o['label'] ?? '')) ?: $this->t->t('sso_default_label')];
        }
        $s = (array)($this->config['saml']['enabled'] ?? false ? $this->config['saml'] : []);
        if ($s !== [] && ($s['idp_sso_url'] ?? '') !== '' && ($s['idp_cert'] ?? '') !== '') {
            $out[] = ['url' => 'signin/saml', 'label' => trim((string)($s['label'] ?? '')) ?: 'SAML'];
        }
        return $out;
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
        if (in_array(strtok($r, '?'), ['/signin', '/signin/mfa', '/logout', '/login', '/login/'], true)) {
            return '/';
        }
        return $r;
    }

    private static function clearIdentity(): void
    {
        unset($_SESSION['pdocu_user'], $_SESSION['pdocu_local'], $_SESSION['pdocu_local_ver'], $_SESSION['pdocu_auth'], $_SESSION['pdocu_sso'],
            $_SESSION['pdocu_mfa_ok'], $_SESSION['pdocu_mfa_pending'], $_SESSION['pdocu_mfa_setup']);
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
            $_SESSION['pdocu_auth'] = 'windows';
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
        $sso = $this->ssoButtons();
        if (!$this->formEnabled() && $this->windowsEnabled() && $sso === []) {
            return $this->redirect($res, '/login/?return=' . rawurlencode($this->basePath . $this->returnTo($req)));
        }
        return $this->view->render($req, $res, 'signin.twig', [
            'return' => $this->basePath . $this->returnTo($req),
            'windows_enabled' => $this->windowsEnabled(),
            'form_enabled' => $this->formEnabled(),
            'ad_enabled' => $this->adEnabled(),
            'local_enabled' => $this->localEnabled(),
            'sso' => $sso,
            'username' => $this->str($this->body($req), 'username'),
            'error' => $error,
            'no_site' => true,
        ], $status);
    }

    /** POST /signin — local account or AD username + password, then the second factor if needed */
    public function signin(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        if (!$this->formEnabled()) {
            $this->notFound($req);
        }
        $b = $this->body($req);
        $input = $this->str($b, 'username');
        $name = LocalUserStore::normalizeName($input);
        $password = is_string($b['password'] ?? null) ? $b['password'] : '';
        $ip = (string)($req->getServerParams()['REMOTE_ADDR'] ?? '');
        // "CORP\jdoe", "jdoe@corp" and "jdoe" are one account for the lockout
        $throttleName = $this->adEnabled() ? (\Pdocu\Auth\LdapAuthenticator::accountName($input) ?? $name) : $name;

        $wait = $this->throttle->blockedFor($throttleName, $ip);
        if ($wait > 0) {
            $this->audit($req, 'login.blocked', ['account' => mb_substr($throttleName, 0, 64)]);
            return $this->renderSignin($req, $res, $this->t->t('login_locked', ['minutes' => (int)ceil($wait / 60)]), 429);
        }
        $identity = null;
        if ($name !== '' && $password !== '' && strlen($password) <= 1024) {
            $local = $this->localEnabled() ? $this->local->get($name) : null;
            if ($local !== null || !$this->adEnabled()) {
                // a local account with this name always wins over the directory
                $account = $this->localEnabled() ? $this->local->verify($name, $password) : null;
                $identity = $account !== null ? ['kind' => 'local', 'name' => $account->username] : null;
            } else {
                try {
                    $adName = $this->ldap->authenticate($input, $password);
                    $identity = $adName !== null ? ['kind' => 'ad', 'name' => $adName] : null;
                } catch (\RuntimeException $e) {
                    $this->audit($req, 'login.ad_error', ['error' => mb_substr($e->getMessage(), 0, 200)]);
                    return $this->renderSignin($req, $res, $this->t->t('login_ad_unavailable'), 503);
                }
            }
        }
        if ($identity === null) {
            $this->throttle->failure($throttleName, $ip);
            $this->audit($req, 'login.failed', ['account' => mb_substr($throttleName, 0, 64)]);
            usleep(random_int(150_000, 400_000));
            return $this->renderSignin($req, $res, $this->t->t('login_invalid'), 401);
        }
        $this->throttle->success($throttleName, $ip);

        $key = \Pdocu\Auth\MfaStore::key($identity['kind'], $identity['name']);
        $enrolled = $this->mfaStore->isEnrolled($key);
        if ($this->mfa->enabled() && ($enrolled || $this->mfa->requiredFor($this->identityUser($identity)))) {
            // the password is right; the identity is only set once the second factor is checked too
            self::clearIdentity();
            session_regenerate_id(true);
            $_SESSION['pdocu_mfa_pending'] = $identity + ['return' => $this->returnTo($req), 't' => time(),
                    'enroll' => !$enrolled, 'secret' => $enrolled ? null : \Pdocu\Auth\Totp::secret()];
            return $this->redirect($res, '/signin/mfa');
        }
        return $this->finishSignin($req, $res, $identity, $this->returnTo($req), false);
    }

    /** A User object for the policy check (roles) before the identity is in the session. */
    private function identityUser(array $identity): \Pdocu\Auth\User
    {
        if ($identity['kind'] === 'local') {
            $u = new \Pdocu\Auth\User($identity['name'], '', $identity['name'], 'local');
            $u->localRole = $this->local->get($identity['name'])?->role;
            return $u;
        }
        return new \Pdocu\Auth\User($identity['name'], '', $identity['name'], 'session');
    }

    private function finishSignin(ServerRequestInterface $req, ResponseInterface $res, array $identity, string $return, bool $mfaOk): ResponseInterface
    {
        self::clearIdentity();
        session_regenerate_id(true);
        $_SESSION['pdocu_start'] = time();
        $_SESSION['pdocu_mfa_ok'] = $mfaOk;
        if ($identity['kind'] === 'ad') {
            $_SESSION['pdocu_user'] = $identity['name'];
            $_SESSION['pdocu_auth'] = 'ad';
            $this->audit($req, 'login.ad', ['account' => $identity['name'], 'mfa' => $mfaOk]);
            return $this->redirect($res, $return);
        }
        $account = $this->local->get($identity['name']);
        if ($account === null || !$account->active) {
            return $this->renderSignin($req, $res, $this->t->t('login_invalid'), 401);
        }
        $_SESSION['pdocu_local'] = $account->username;
        $_SESSION['pdocu_local_ver'] = $account->sessionVersion();
        $account->lastLogin = self::now();
        $this->local->save($account);
        $this->audit($req, 'login.local', ['account' => $account->username, 'mfa' => $mfaOk]);
        if ($account->mustChange) {
            View::flash('info', $this->t->t('pw_change_required'));
            return $this->redirect($res, '/account');
        }
        return $this->redirect($res, $return);
    }

    /** @return array{kind:string,name:string,return:string,t:int,enroll:bool,secret:?string}|null */
    private static function pending(): ?array
    {
        $p = $_SESSION['pdocu_mfa_pending'] ?? null;
        if (!is_array($p) || (int)($p['t'] ?? 0) < time() - 600) {
            unset($_SESSION['pdocu_mfa_pending']);
            return null;
        }
        return $p;
    }

    /** GET /signin/mfa — code entry, or first-time set-up when MFA is required */
    public function mfaForm(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $p = self::pending();
        if ($p === null) {
            View::flash('info', $this->t->t('mfa_expired'));
            return $this->redirect($res, '/signin');
        }
        return $this->renderMfa($req, $res, $p['enroll'] ? 'enroll' : 'verify', $p['name'], (string)$p['secret'], '/signin/mfa');
    }

    private function renderMfa(ServerRequestInterface $req, ResponseInterface $res, string $mode, string $name, string $secret,
                               string $action, ?string $error = null, int $status = 200): ResponseInterface
    {
        $vars = ['mode' => $mode, 'action' => $action, 'error' => $error, 'no_site' => true, 'account_name' => $name];
        if ($secret !== '' && $mode !== 'verify') {
            $issuer = $this->mfa->issuer($this->settings->appName());
            $vars['qr'] = \Pdocu\Auth\Mfa::qrDataUri(\Pdocu\Auth\Totp::uri($issuer, $name, $secret));
            $vars['secret'] = \Pdocu\Auth\Totp::grouped($secret);
        }
        return $this->view->render($req, $res, 'mfa.twig', $vars, $status);
    }

    /** POST /signin/mfa */
    public function mfaVerify(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $p = self::pending();
        if ($p === null) {
            View::flash('info', $this->t->t('mfa_expired'));
            return $this->redirect($res, '/signin');
        }
        $ip = (string)($req->getServerParams()['REMOTE_ADDR'] ?? '');
        $code = $this->str($this->body($req), 'code');
        if (($wait = $this->throttle->blockedFor($p['name'], $ip)) > 0) {
            unset($_SESSION['pdocu_mfa_pending']);
            View::flash('error', $this->t->t('login_locked', ['minutes' => (int)ceil($wait / 60)]));
            return $this->redirect($res, '/signin');
        }
        $key = \Pdocu\Auth\MfaStore::key($p['kind'], $p['name']);
        if ($p['enroll']) {
            $step = \Pdocu\Auth\Totp::verify((string)$p['secret'], $code);
            if ($step !== null) {
                $codes = $this->mfaStore->enroll($key, (string)$p['secret'], $step);
                $this->throttle->success($p['name'], $ip);
                $this->audit($req, 'mfa.enroll', ['account' => $key]);
                $r = $this->finishSignin($req, $res, $p, '/account', true);
                $_SESSION['pdocu_recovery_codes'] = $codes;        // shown once on "My account"
                View::flash('success', $this->t->t('mfa_enabled'));
                return $r;
            }
        } else {
            $how = $this->mfaStore->verify($key, $code);
            if ($how !== null) {
                $this->throttle->success($p['name'], $ip);
                $r = $this->finishSignin($req, $res, $p, (string)$p['return'], true);
                if ($how === 'recovery') {
                    $this->audit($req, 'mfa.recovery_used', ['account' => $key]);
                    View::flash('warning', $this->t->t('mfa_recovery_used', ['n' => $this->mfaStore->recoveryLeft($key)]));
                }
                return $r;
            }
        }
        $this->throttle->failure($p['name'], $ip);
        $this->audit($req, 'mfa.failed', ['account' => $key]);
        usleep(random_int(150_000, 400_000));
        return $this->renderMfa($req, $res, $p['enroll'] ? 'enroll' : 'verify', $p['name'], (string)$p['secret'], '/signin/mfa',
            $this->t->t('mfa_wrong'), 401);
    }

    /** GET /account/mfa — set up the authenticator app (signed-in form users) */
    public function mfaSetup(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $user = $this->user($req);
        $key = $this->mfa->keyOf($user);
        if ($key === null || !$this->mfa->enabled()) {
            $this->deny($req);
        }
        if ($this->mfaStore->isEnrolled($key)) {
            return $this->redirect($res, '/account');
        }
        $_SESSION['pdocu_mfa_setup'] ??= \Pdocu\Auth\Totp::secret();
        return $this->renderMfa($req, $res, 'setup', $user->name, (string)$_SESSION['pdocu_mfa_setup'], '/account/mfa');
    }

    /** POST /account/mfa — confirm the first code */
    public function mfaSetupConfirm(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $user = $this->user($req);
        $key = $this->mfa->keyOf($user);
        $secret = (string)($_SESSION['pdocu_mfa_setup'] ?? '');
        if ($key === null || !$this->mfa->enabled() || $secret === '') {
            return $this->redirect($res, '/account');
        }
        $step = \Pdocu\Auth\Totp::verify($secret, $this->str($this->body($req), 'code'));
        if ($step === null) {
            return $this->renderMfa($req, $res, 'setup', $user->name, $secret, '/account/mfa', $this->t->t('mfa_wrong'), 422);
        }
        unset($_SESSION['pdocu_mfa_setup']);
        $_SESSION['pdocu_recovery_codes'] = $this->mfaStore->enroll($key, $secret, $step);
        $_SESSION['pdocu_mfa_ok'] = true;
        $this->audit($req, 'mfa.enroll', ['account' => $key]);
        View::flash('success', $this->t->t('mfa_enabled'));
        return $this->redirect($res, '/account');
    }

    /** POST /account/mfa/disable | /account/mfa/recovery — both need a current code from the app */
    public function mfaManage(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $user = $this->user($req);
        $key = $this->mfa->keyOf($user);
        if ($key === null || !$this->mfaStore->isEnrolled($key)) {
            return $this->redirect($res, '/account');
        }
        $disable = str_ends_with($req->getUri()->getPath(), '/disable');
        if ($disable && $this->mfa->requiredFor($user)) {
            View::flash('error', $this->t->t('mfa_required_cannot_disable'));
            return $this->redirect($res, '/account');
        }
        // only the app's code counts here (a recovery code would be used up)
        $code = preg_replace('/\s+/', '', $this->str($this->body($req), 'code')) ?? '';
        if (!preg_match('/^\d{6}$/', $code) || $this->mfaStore->verify($key, $code) !== 'totp') {
            View::flash('error', $this->t->t('mfa_wrong'));
            return $this->redirect($res, '/account');
        }
        if ($disable) {
            $this->mfaStore->remove($key);
            $this->audit($req, 'mfa.disable', ['account' => $key]);
            View::flash('success', $this->t->t('mfa_disabled'));
        } else {
            $_SESSION['pdocu_recovery_codes'] = $this->mfaStore->regenerateRecovery($key);
            $this->audit($req, 'mfa.recovery_new', ['account' => $key]);
        }
        return $this->redirect($res, '/account');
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
            'mfa' => $this->mfaVars($user),
            'no_site' => true,
        ], $status);
    }

    /** MFA section of "My account" (null = not applicable: Windows sign-in, MFA off) */
    private function mfaVars(\Pdocu\Auth\User $user): ?array
    {
        $key = $this->mfa->keyOf($user);
        if ($key === null || !$this->mfa->enabled()) {
            return null;
        }
        $codes = $_SESSION['pdocu_recovery_codes'] ?? null;
        unset($_SESSION['pdocu_recovery_codes']);           // shown once
        return [
            'enrolled' => $this->mfaStore->isEnrolled($key),
            'required' => $this->mfa->requiredFor($user),
            'recovery_left' => $this->mfaStore->recoveryLeft($key),
            'new_codes' => is_array($codes) ? $codes : null,
        ];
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
