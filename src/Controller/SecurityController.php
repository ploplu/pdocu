<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\LdapAuthenticator;
use Pdocu\Auth\LocalUserStore;
use Pdocu\Auth\Mfa;
use Pdocu\Auth\MfaStore;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Settings\SecuritySettings;
use Pdocu\Site\SiteContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Admin → Sign-in & security (superadmins): sign-in methods (local, AD, Windows, guest links),
 * the AD connection, MFA policy, password and lockout rules, session lifetime, content security
 * options and a check list of the protections in place.
 */
final class SecurityController extends BaseController
{
    public function __construct(
        private readonly SiteContext $ctx,
        private readonly View $view,
        private readonly Translator $t,
        private readonly SecuritySettings $store,
        private readonly MfaStore $mfa,
        private readonly array $config,
        private readonly string $root,
    ) {
        parent::__construct($ctx->basePath());
    }

    private function guard(ServerRequestInterface $req): void
    {
        if (!$this->user($req)->isSuperadmin()) {
            $this->deny($req, $this->t->t('err_superadmin_only'));
        }
    }

    public function index(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        return $this->render($req, $res);
    }

    private function render(ServerRequestInterface $req, ResponseInterface $res, array $extra = [], int $status = 200): ResponseInterface
    {
        $v = [];
        foreach (array_keys(SecuritySettings::FIELDS) as $k) {
            $v[$k] = SecuritySettings::current($this->config, $k);
        }
        $v['ad.bind_password'] = null;                 // never sent back to the browser
        $v['oidc.client_secret'] = null;
        $local = new LocalUserStore(rtrim((string)$this->config['data_dir'], '/\\') . '/auth/users.json');
        $enrolled = $this->mfa->all();
        $adminsWithout = [];
        foreach ($local->all() as $u) {
            if ($u->active && $u->role === \Pdocu\Auth\Role::SUPERADMIN && !isset($enrolled[MfaStore::key('local', $u->username)])) {
                $adminsWithout[] = $u->username;
            }
        }
        return $this->view->render($req, $res, 'admin/security.twig', $extra + [
            'v' => $v,
            'health_token_example' => bin2hex(random_bytes(16)),
            'bind_password_set' => (string)($this->config['ldap']['bind_password'] ?? '') !== '',
            'oidc_secret_set' => (string)($this->config['oidc']['client_secret'] ?? '') !== '',
            'saml_available' => class_exists(\OneLogin\Saml2\Auth::class),
            'sso_base' => $this->ssoBase($req),
            'ldap_available' => LdapAuthenticator::available(),
            'mfa_modes' => Mfa::MODES,
            'mfa_accounts' => $enrolled,
            'admins_without_mfa' => $adminsWithout,
            'checks' => $this->checks($req, $adminsWithout),
            'security_file' => \Pdocu\App::securityFile($this->root, $this->config),
            'no_site' => true,
        ], $status);
    }

    public function save(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $in = [];
        foreach (SecuritySettings::FIELDS as $k => $def) {
            $field = str_replace('.', '_', $k);
            $in[$k] = match ($def[1]) {
                'bool', 'hsts' => ($b[$field] ?? '') === '1',
                default => is_string($b[$field] ?? null) ? $b[$field] : '',
            };
        }
        unset($in['session.signed_out_before']);
        // edited in Admin → Features
        foreach (SecuritySettings::FEATURE_KEYS as $k) {
            unset($in[$k]);
        }
        // the form shows minutes
        foreach (['lock.seconds', 'session.idle', 'session.absolute'] as $k) {
            $in[$k] = (int)$in[$k] * 60;
        }
        if ($this->str($b, 'oidc_client_secret_clear') === '1') {
            $this->store->clearSecret('oidc.client_secret');
            unset($in['oidc.client_secret']);
        }
        if ($this->str($b, 'ad_bind_password_clear') === '1') {
            $this->store->clearSecret('ad.bind_password');
            unset($in['ad.bind_password']);
        }

        $error = $this->lockoutCheck($req, $in);
        if ($error !== null) {
            return $this->render($req, $res, ['error' => $error], 422);
        }
        $this->store->save($in);
        $this->audit($req, 'security.save', [
            'local' => $in['login.local'], 'ad' => $in['login.ad'], 'windows' => $in['login.windows'],
            'mfa' => $in['mfa.mode'],
        ]);
        View::flash('success', $this->t->t('saved'));
        return $this->redirect($res, '/admin/security');
    }

    private function ssoBase(ServerRequestInterface $req): string
    {
        $fixed = rtrim(trim((string)($this->config['sso']['base_url'] ?? '')), '/');
        if ($fixed !== '') {
            return $fixed;
        }
        $u = $req->getUri();
        $port = $u->getPort();
        return $u->getScheme() . '://' . $u->getHost() . ($port !== null && !in_array($port, [80, 443], true) ? ':' . $port : '') . $this->ctx->basePath();
    }

    /** Refuses settings that would lock the current administrator (or everybody) out. */
    private function lockoutCheck(ServerRequestInterface $req, array $in): ?string
    {
        if (!$in['login.local'] && !$in['login.ad'] && !$in['login.windows'] && !$in['oidc.enabled'] && !$in['saml.enabled']) {
            return $this->t->t('sec_err_no_method');
        }
        $user = $this->user($req);
        $kind = Mfa::kindOf($user);
        $how = $kind ?? (in_array($_SESSION['pdocu_auth'] ?? '', ['windows', 'oidc', 'saml'], true) ? $_SESSION['pdocu_auth'] : null);
        $map = ['local' => 'login.local', 'ad' => 'login.ad', 'windows' => 'login.windows', 'oidc' => 'oidc.enabled', 'saml' => 'saml.enabled'];
        if ($how !== null && !$in[$map[$how]]) {
            return $this->t->t('sec_err_own_method');
        }
        if ($in['login.ad']) {
            if (!LdapAuthenticator::available()) {
                return $this->t->t('sec_err_no_ldap');
            }
            if (!preg_match('#^ldaps?://#i', trim((string)$in['ad.uri']))) {
                return $this->t->t('sec_err_ad_uri');
            }
            if (trim((string)$in['ad.bind_dn']) === '' && trim((string)$in['ad.upn_suffix']) === '') {
                return $this->t->t('sec_err_ad_bind');
            }
        }
        if ($in['oidc.enabled'] && (!preg_match('#^https://#i', trim((string)$in['oidc.issuer'])) || trim((string)$in['oidc.client_id']) === '')) {
            return $this->t->t('sec_err_oidc');
        }
        if ($in['saml.enabled'] && (!preg_match('#^https://#i', trim((string)$in['saml.idp_sso_url']))
            || (\Pdocu\Auth\Saml::cleanCert((string)$in['saml.idp_cert']) === '' && (string)($this->config['saml']['idp_cert'] ?? '') === ''))) {
            return $this->t->t('sec_err_saml');
        }
        // MFA becomes mandatory for me, but I have none yet → I'd be signed out right away
        if ($kind !== null && in_array($in['mfa.mode'], ['admins', 'all'], true)
            && !$this->mfa->isEnrolled(MfaStore::key($kind, $user->name))) {
            return $this->t->t('sec_err_mfa_self');
        }
        return null;
    }

    /** POST /admin/security/ad-test — tests the saved AD connection */
    public function adTest(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $lookup = $this->str($this->body($req), 'lookup');
        $result = (new LdapAuthenticator((array)($this->config['ldap'] ?? [])))->test($lookup);
        $this->audit($req, 'security.ad_test', ['ok' => !in_array(false, array_column($result, 'ok'), true)]);
        return $this->render($req, $res, ['ad_test' => $result, 'ad_lookup' => $lookup]);
    }

    /** GET /admin/features — optional parts of pdocu: guest links, REST API, Git sync, health check */
    public function features(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $v = [];
        foreach (SecuritySettings::FEATURE_KEYS as $k) {
            $v[$k] = SecuritySettings::current($this->config, $k);
        }
        return $this->view->render($req, $res, 'admin/features.twig', [
            'v' => $v,
            'health_token_example' => bin2hex(random_bytes(16)),
            'security_file' => \Pdocu\App::securityFile($this->root, $this->config),
            'no_site' => true,
        ]);
    }

    /** POST /admin/features */
    public function saveFeatures(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $in = [];
        foreach (SecuritySettings::FEATURE_KEYS as $k) {
            $field = str_replace('.', '_', $k);
            $in[$k] = SecuritySettings::FIELDS[$k][1] === 'bool' ? ($b[$field] ?? '') === '1'
                : (is_string($b[$field] ?? null) ? $b[$field] : '');
        }
        $this->store->save($in);
        $this->audit($req, 'features.save', [
            'guest_links' => $in['login.guest_links'], 'api' => $in['feature.api'], 'git' => $in['feature.git'], 'health' => $in['feature.health'],
        ]);
        View::flash('success', $this->t->t('saved'));
        return $this->redirect($res, '/admin/features');
    }

    /** POST /admin/security/sign-out-all — ends every session except the current one */
    public function signOutAll(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $now = time();
        $this->store->set('session.signed_out_before', $now);
        // keep the administrator who clicked signed in
        $_SESSION['pdocu_start'] = $now;
        $this->audit($req, 'security.sign_out_all');
        View::flash('success', $this->t->t('sec_sign_out_all_done'));
        return $this->redirect($res, '/admin/security');
    }

    /** POST /admin/security/mfa-reset — removes someone's second factor (lost phone) */
    public function mfaReset(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $key = $this->str($this->body($req), 'key');
        if ($this->mfa->isEnrolled($key)) {
            $this->mfa->remove($key);
            $this->audit($req, 'mfa.reset', ['account' => $key]);
            View::flash('success', $this->t->t('mfa_reset_done', ['account' => $key]));
        }
        return $this->redirect($res, '/admin/security');
    }

    /**
     * The protections in place, as a check list.
     * @return list<array{label:string,state:string,detail:string}> state: ok | warn | info
     */
    private function checks(ServerRequestInterface $req, array $adminsWithoutMfa): array
    {
        $c = [];
        $add = function (string $label, string $state, string $detail = '') use (&$c) {
            $c[] = ['label' => $label, 'state' => $state, 'detail' => $detail];
        };
        $t = $this->t;
        $https = $req->getUri()->getScheme() === 'https';
        $sec = (array)($this->config['security'] ?? []);

        $add($t->t('chk_https'), $https ? 'ok' : 'warn', $https ? '' : $t->t('chk_https_no'));
        $hsts = (int)($sec['hsts_max_age'] ?? 0);
        $add('HSTS', $https && $hsts > 0 ? 'ok' : ($hsts > 0 ? 'info' : 'warn'),
            $hsts > 0 ? ($https ? 'max-age=' . $hsts : $t->t('chk_hsts_https_only')) : $t->t('disabled'));
        $customCsp = (string)($sec['csp'] ?? '') !== '';
        $add($t->t('chk_csp'), $customCsp ? 'info' : 'ok', $customCsp ? $t->t('chk_csp_custom') : $t->t('chk_csp_strict'));
        $add($t->t('chk_sanitizer'), 'ok', $t->t('chk_sanitizer_detail'));
        $add($t->t('chk_csrf'), 'ok', $t->t('chk_csrf_detail'));
        $add($t->t('chk_cookie'), $https ? 'ok' : 'info', 'HttpOnly, SameSite=Lax' . ($https ? ', Secure' : ''));
        $add($t->t('chk_svg'), !empty($this->config['allow_svg']) ? 'info' : 'ok',
            !empty($this->config['allow_svg']) ? $t->t('chk_svg_on') : $t->t('disabled'));
        $hosts = (array)($sec['trusted_hosts'] ?? []);
        $add($t->t('chk_hosts'), $hosts !== [] ? 'ok' : 'warn', $hosts !== [] ? implode(', ', $hosts) : $t->t('chk_hosts_none'));

        $mode = (string)($this->config['mfa']['mode'] ?? 'optional');
        $add($t->t('chk_mfa'), in_array($mode, ['admins', 'all'], true) ? 'ok' : 'warn', $t->t('mfa_mode_' . $mode));
        if ($mode !== 'off' && $adminsWithoutMfa !== []) {
            $add($t->t('chk_admins_mfa'), 'warn', implode(', ', $adminsWithoutMfa));
        }
        $lu = (array)($this->config['local_users'] ?? []);
        $add($t->t('chk_lockout'), 'ok', $t->t('chk_lockout_detail', [
            'n' => (int)($lu['max_attempts'] ?? 5), 'min' => (int)ceil((int)($lu['lockout_seconds'] ?? 900) / 60)]));
        $add($t->t('chk_password'), (int)($lu['min_password_length'] ?? 10) >= 10 ? 'ok' : 'warn',
            $t->t('chk_password_detail', ['min' => (int)($lu['min_password_length'] ?? 10), 'classes' => (int)($lu['min_char_classes'] ?? 3)]));
        if (!empty($this->config['ldap']['login'])) {
            $uri = (string)($this->config['ldap']['uri'] ?? '');
            $tls = str_starts_with(strtolower($uri), 'ldaps://') || !empty($this->config['ldap']['start_tls']);
            $add($t->t('chk_ad_tls'), $tls ? 'ok' : 'warn', $tls ? $uri : $t->t('chk_ad_tls_no'));
        }
        $add($t->t('chk_debug'), empty($this->config['debug']) ? 'ok' : 'warn', empty($this->config['debug']) ? $t->t('disabled') : $t->t('chk_debug_on'));

        // data/ inside the web server's document root (only the root .htaccess / deny files protect it)
        $docRoot = realpath((string)($req->getServerParams()['DOCUMENT_ROOT'] ?? '')) ?: '';
        $data = realpath((string)$this->config['data_dir']) ?: '';
        if ($docRoot !== '' && $data !== '') {
            $inside = str_starts_with(str_replace('\\', '/', strtolower($data)) . '/', str_replace('\\', '/', strtolower($docRoot)) . '/');
            $add($t->t('chk_data_dir'), $inside ? (is_file($data . '/.htaccess') || is_file($data . '/web.config') ? 'info' : 'warn') : 'ok',
                $inside ? $t->t('chk_data_dir_inside') : $t->t('chk_data_dir_outside'));
        }
        $add($t->t('chk_secret_key'), is_file($this->root . '/config/secret.key') || is_file((string)($this->config['secret_key_file'] ?? '')) ? 'ok' : 'info',
            $t->t('chk_secret_key_detail'));
        return $c;
    }
}
