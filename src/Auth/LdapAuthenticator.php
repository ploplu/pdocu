<?php
declare(strict_types=1);

namespace Pdocu\Auth;

/**
 * Sign-in with Active Directory username and password (sign-in form, no Windows SSO needed).
 *
 *  - with a service account (ldap.bind_dn): find the user with user_filter, then bind as that DN
 *  - without one: bind directly as "<name>@<upn_suffix>" and read the account name
 *
 * The password is only sent to the directory, never stored. Empty passwords are refused before
 * any bind — LDAP treats them as an anonymous bind, which "succeeds".
 */
final class LdapAuthenticator
{
    /** @param array<string,mixed> $config the "ldap" config section */
    public function __construct(private readonly array $config)
    {
    }

    public static function available(): bool
    {
        return function_exists('ldap_connect');
    }

    /** "CORP\jdoe", "jdoe@corp.lu" → "jdoe"; null for anything that is not an account name */
    public static function accountName(string $input): ?string
    {
        $n = trim($input);
        if (str_contains($n, '\\')) {
            $n = substr($n, strrpos($n, '\\') + 1);
        } elseif (str_contains($n, '@')) {
            $n = substr($n, 0, strpos($n, '@'));
        }
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-$]{0,63}$/', $n) ? mb_strtolower($n) : null;
    }

    /**
     * @return string|null the account name (lowercase sAMAccountName) or null for wrong credentials
     * @throws \RuntimeException directory not reachable / misconfigured
     */
    public function authenticate(string $username, string $password): ?string
    {
        $name = self::accountName($username);
        if ($name === null || $password === '' || strlen($password) > 1024 || preg_match('/[\x00]/', $password)) {
            return null;
        }
        $conn = $this->connect();
        try {
            $base = (string)($this->config['base_dn'] ?? '');
            $filter = sprintf((string)($this->config['user_filter'] ?? '(&(objectClass=user)(sAMAccountName=%s))'),
                ldap_escape($name, '', LDAP_ESCAPE_FILTER));
            $bindDn = (string)($this->config['bind_dn'] ?? '');
            if ($bindDn !== '') {
                if (!@ldap_bind($conn, $bindDn, (string)($this->config['bind_password'] ?? ''))) {
                    throw new \RuntimeException('service account bind failed: ' . ldap_error($conn));
                }
                $entry = $this->find($conn, $base, $filter);
                if ($entry === null) {
                    return null;
                }
                if (!@ldap_bind($conn, $entry['dn'], $password)) {
                    return self::wrongPassword($conn);
                }
                return $entry['name'] ?? $name;
            }
            $suffix = ltrim((string)($this->config['upn_suffix'] ?? ''), '@');
            if ($suffix === '') {
                throw new \RuntimeException('neither a service account (bind_dn) nor a UPN suffix is configured');
            }
            if (!@ldap_bind($conn, $name . '@' . $suffix, $password)) {
                return self::wrongPassword($conn);
            }
            $entry = $base !== '' ? $this->find($conn, $base, $filter) : null;
            return $entry['name'] ?? $name;
        } finally {
            @ldap_unbind($conn);
        }
    }

    /**
     * Connection test for Admin → Sign-in & security.
     * @return list<array{ok:bool,text:string}>
     */
    public function test(string $lookup = ''): array
    {
        $out = [];
        if (!self::available()) {
            return [['ok' => false, 'text' => 'PHP extension ldap is not installed']];
        }
        try {
            $conn = $this->connect();
            $bindDn = (string)($this->config['bind_dn'] ?? '');
            // ldap_connect() does not contact the server; the first bind does
            $bound = $bindDn !== '' ? @ldap_bind($conn, $bindDn, (string)($this->config['bind_password'] ?? '')) : @ldap_bind($conn);
            if (!$bound && ldap_errno($conn) === -1) {
                return [['ok' => false, 'text' => 'server ' . $this->config['uri'] . ' not reachable: ' . ldap_error($conn)]];
            }
            $out[] = ['ok' => true, 'text' => 'server ' . $this->config['uri'] . ' answers'];
            if ($bindDn === '') {
                $out[] = ['ok' => true, 'text' => 'no service account: users bind as name@' . ltrim((string)($this->config['upn_suffix'] ?? '?'), '@')];
                return $out;
            }
            if (!$bound) {
                $out[] = ['ok' => false, 'text' => 'service account bind failed: ' . ldap_error($conn)];
                return $out;
            }
            $out[] = ['ok' => true, 'text' => 'service account signed in'];
            $name = self::accountName($lookup);
            if ($name !== null) {
                $filter = sprintf((string)($this->config['user_filter'] ?? '(&(objectClass=user)(sAMAccountName=%s))'),
                    ldap_escape($name, '', LDAP_ESCAPE_FILTER));
                $e = $this->find($conn, (string)($this->config['base_dn'] ?? ''), $filter);
                $out[] = $e !== null ? ['ok' => true, 'text' => 'found ' . $e['dn']] : ['ok' => false, 'text' => "user $name not found below base DN"];
            }
            @ldap_unbind($conn);
        } catch (\RuntimeException $e) {
            $out[] = ['ok' => false, 'text' => $e->getMessage()];
        }
        return $out;
    }

    /** A failed bind is a wrong password only with "invalid credentials" (49); anything else is a directory problem. */
    private static function wrongPassword(mixed $conn): null
    {
        if (ldap_errno($conn) === 49) {
            return null;
        }
        throw new \RuntimeException('directory error: ' . ldap_error($conn));
    }

    /** @return \LDAP\Connection */
    private function connect(): mixed
    {
        if (!self::available()) {
            throw new \RuntimeException('PHP extension ldap is not installed');
        }
        $uri = (string)($this->config['uri'] ?? '');
        if (!preg_match('#^ldaps?://#i', $uri)) {
            throw new \RuntimeException('no directory server (ldap:// or ldaps://) configured');
        }
        $conn = @ldap_connect($uri);
        if ($conn === false) {
            throw new \RuntimeException('invalid directory address');
        }
        ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($conn, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($conn, LDAP_OPT_NETWORK_TIMEOUT, (int)($this->config['timeout'] ?? 5));
        if (!empty($this->config['start_tls']) && !@ldap_start_tls($conn)) {
            throw new \RuntimeException('StartTLS failed: ' . ldap_error($conn));
        }
        return $conn;
    }

    /** @return array{dn:string,name:?string}|null */
    private function find(mixed $conn, string $base, string $filter): ?array
    {
        $sr = @ldap_search($conn, $base, $filter, ['sAMAccountName'], 0, 2);
        if ($sr === false) {
            throw new \RuntimeException('user search failed: ' . ldap_error($conn));
        }
        $entries = ldap_get_entries($conn, $sr);
        if (($entries['count'] ?? 0) !== 1) {
            return null;            // none, or ambiguous
        }
        $sam = $entries[0]['samaccountname'][0] ?? null;
        return ['dn' => (string)$entries[0]['dn'], 'name' => is_string($sam) ? mb_strtolower($sam) : null];
    }
}
