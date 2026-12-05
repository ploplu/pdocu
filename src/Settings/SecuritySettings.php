<?php
declare(strict_types=1);

namespace Pdocu\Settings;

use Pdocu\Util\AtomicFile;
use Pdocu\Util\Secrets;

/**
 * Sign-in methods and security options edited in Admin → Sign-in & security
 * (config/security.json). They are laid over config.php / config.local.php when the
 * configuration is loaded, so every part of pdocu sees one set of values.
 *
 * To undo a lock-out, delete config/security.json (or the "login.*" entries in it).
 */
final class SecuritySettings
{
    /** key => [config path, type, min, max] */
    public const FIELDS = [
        'login.local' => [['local_users', 'enabled'], 'bool'],
        'login.ad' => [['ldap', 'login'], 'bool'],
        'login.windows' => [['auth', 'login_route'], 'bool'],
        'login.guest_links' => [['magic_links', 'enabled'], 'bool'],

        'ad.groups' => [['ldap', 'enabled'], 'bool'],
        'ad.uri' => [['ldap', 'uri'], 'string', 0, 300],
        'ad.start_tls' => [['ldap', 'start_tls'], 'bool'],
        'ad.base_dn' => [['ldap', 'base_dn'], 'string', 0, 500],
        'ad.bind_dn' => [['ldap', 'bind_dn'], 'string', 0, 500],
        'ad.bind_password' => [['ldap', 'bind_password'], 'secret', 0, 500],
        'ad.upn_suffix' => [['ldap', 'upn_suffix'], 'string', 0, 200],
        'ad.user_filter' => [['ldap', 'user_filter'], 'string', 0, 500],
        'ad.nested' => [['ldap', 'nested'], 'bool'],

        'oidc.enabled' => [['oidc', 'enabled'], 'bool'],
        'oidc.label' => [['oidc', 'label'], 'string', 0, 60],
        'oidc.issuer' => [['oidc', 'issuer'], 'string', 0, 300],
        'oidc.client_id' => [['oidc', 'client_id'], 'string', 0, 300],
        'oidc.client_secret' => [['oidc', 'client_secret'], 'secret', 0, 500],
        'oidc.scopes' => [['oidc', 'scopes'], 'string', 0, 300],
        'oidc.username_claim' => [['oidc', 'username_claim'], 'string', 0, 100],
        'oidc.groups_claim' => [['oidc', 'groups_claim'], 'string', 0, 100],
        'oidc.strip_domain' => [['oidc', 'strip_domain'], 'bool'],

        'saml.enabled' => [['saml', 'enabled'], 'bool'],
        'saml.label' => [['saml', 'label'], 'string', 0, 60],
        'saml.idp_entity_id' => [['saml', 'idp_entity_id'], 'string', 0, 300],
        'saml.idp_sso_url' => [['saml', 'idp_sso_url'], 'string', 0, 500],
        'saml.idp_cert' => [['saml', 'idp_cert'], 'cert', 0, 20000],
        'saml.username_attr' => [['saml', 'username_attr'], 'string', 0, 200],
        'saml.groups_attr' => [['saml', 'groups_attr'], 'string', 0, 200],
        'saml.strip_domain' => [['saml', 'strip_domain'], 'bool'],
        'sso.base_url' => [['sso', 'base_url'], 'string', 0, 300],

        'mfa.mode' => [['mfa', 'mode'], 'enum', ['off', 'optional', 'admins', 'all']],

        'pw.min_length' => [['local_users', 'min_password_length'], 'int', 8, 128],
        'pw.min_classes' => [['local_users', 'min_char_classes'], 'int', 1, 4],
        'lock.max_attempts' => [['local_users', 'max_attempts'], 'int', 3, 50],
        'lock.seconds' => [['local_users', 'lockout_seconds'], 'int', 60, 86400],
        'session.idle' => [['session', 'idle_timeout'], 'int', 300, 604800],
        'session.absolute' => [['session', 'absolute_timeout'], 'int', 900, 2592000],
        'session.persistent' => [['session', 'persistent'], 'bool'],
        // set by "Sign out everyone" (not part of the form)
        'session.signed_out_before' => [['session', 'signed_out_before'], 'int', 0, PHP_INT_MAX],

        'sec.external_images' => [['security', 'external_images'], 'bool'],
        'sec.allow_svg' => [['allow_svg'], 'bool'],
        'sec.hsts' => [['security', 'hsts_max_age'], 'hsts'],
        'sec.trusted_hosts' => [['security', 'trusted_hosts'], 'hosts'],

        'feature.api' => [['api', 'enabled'], 'bool'],
        'feature.git' => [['git_sync', 'enabled'], 'bool'],
        'feature.health' => [['health', 'enabled'], 'bool'],
        'health.token' => [['health', 'token'], 'string', 0, 200],
    ];

    /** edited in Admin → Features instead of Sign-in & security */
    public const FEATURE_KEYS = ['login.guest_links', 'feature.api', 'feature.git', 'feature.health', 'health.token'];

    private array $values = [];

    public function __construct(private readonly string $file, private readonly ?Secrets $secrets = null)
    {
        $d = json_decode((string)AtomicFile::read($file), true);
        $this->values = is_array($d) ? array_intersect_key($d, self::FIELDS) : [];
    }

    /** Lays the saved values over a loaded configuration. */
    public static function apply(array $config, string $file, ?Secrets $secrets): array
    {
        return (new self($file, $secrets))->applyTo($config);
    }

    public function applyTo(array $config): array
    {
        foreach ($this->values as $key => $v) {
            [$path, $type] = self::FIELDS[$key];
            if ($type === 'secret') {
                $v = $this->secrets?->decrypt((string)$v) ?? '';
            }
            $ref = &$config;
            foreach ($path as $p) {
                if (!isset($ref[$p]) || !is_array($ref[$p])) {
                    $ref[$p] = $ref[$p] ?? [];
                }
                $ref = &$ref[$p];
            }
            $ref = $v;
            unset($ref);
        }
        return $config;
    }

    /** Current effective value (config with these settings applied) for the form. */
    public static function current(array $config, string $key): mixed
    {
        $v = $config;
        foreach (self::FIELDS[$key][0] as $p) {
            $v = is_array($v) ? ($v[$p] ?? null) : null;
        }
        return $v;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    /**
     * Validates and stores the values. A secret left empty keeps the stored one.
     * @param array<string,mixed> $in key => raw form value
     */
    public function save(array $in): void
    {
        foreach (self::FIELDS as $key => $def) {
            if (!array_key_exists($key, $in)) {
                continue;
            }
            $raw = $in[$key];
            $type = $def[1];
            switch ($type) {
                case 'bool':
                    $this->values[$key] = (bool)$raw;
                    break;
                case 'int':
                    $this->values[$key] = max($def[2], min($def[3], (int)$raw));
                    break;
                case 'enum':
                    if (in_array($raw, $def[2], true)) {
                        $this->values[$key] = $raw;
                    }
                    break;
                case 'string':
                    $this->values[$key] = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string)$raw) ?? ''), 0, $def[3]);
                    break;
                case 'secret':
                    $s = (string)$raw;
                    if ($s !== '' && strlen($s) <= $def[3]) {
                        $this->values[$key] = $this->secrets !== null ? $this->secrets->encrypt($s) : $s;
                    }
                    break;
                case 'cert':
                    $this->values[$key] = mb_substr(\Pdocu\Auth\Saml::cleanCert((string)$raw), 0, $def[3]);
                    break;
                case 'hsts':
                    $this->values[$key] = $raw ? 31536000 : 0;
                    break;
                case 'hosts':
                    $hosts = [];
                    foreach (preg_split('/[\s,;]+/', strtolower((string)$raw)) ?: [] as $h) {
                        if ($h !== '' && preg_match('/^(\*\.)?[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $h)) {
                            $hosts[] = $h;
                        }
                    }
                    $this->values[$key] = array_values(array_unique($hosts));
                    break;
            }
        }
        AtomicFile::write($this->file, (string)json_encode($this->values, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** Stores one value as is (no form validation). */
    public function set(string $key, mixed $value): void
    {
        if (isset(self::FIELDS[$key])) {
            $this->values[$key] = $value;
            AtomicFile::write($this->file, (string)json_encode($this->values, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    }

    public function clearSecret(string $key): void
    {
        unset($this->values[$key]);
        AtomicFile::write($this->file, (string)json_encode($this->values, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
