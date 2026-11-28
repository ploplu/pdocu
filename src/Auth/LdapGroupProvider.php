<?php
declare(strict_types=1);

namespace Pdocu\Auth;

use Psr\Log\LoggerInterface;

/**
 * Reads Active Directory group memberships (incl. nested groups) via LDAP.
 * Results are cached in the PHP session to avoid a directory query per request.
 */
final class LdapGroupProvider implements GroupProvider
{
    private const IN_CHAIN = '1.2.840.113556.1.4.1941';

    /** @param array<string,mixed> $config the "ldap" config section */
    public function __construct(private readonly array $config, private readonly ?LoggerInterface $log = null)
    {
    }

    public function groupsFor(User $user): array
    {
        if (!$user->isAuthenticated() || !function_exists('ldap_connect')) {
            return [];
        }
        $ttl = (int)($this->config['cache_ttl'] ?? 600);
        $key = 'pdocu_groups_' . md5($user->name);
        $cached = $_SESSION[$key] ?? null;
        if (is_array($cached) && ($cached['t'] ?? 0) > time() - $ttl) {
            return $cached['g'];
        }
        try {
            $groups = $this->query($user);
        } catch (\Throwable $e) {
            $this->log?->warning('LDAP lookup failed: ' . $e->getMessage());
            $groups = [];
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION[$key] = ['t' => time(), 'g' => $groups];
        }
        return $groups;
    }

    /** @return list<string> */
    private function query(User $user): array
    {
        $conn = @ldap_connect((string)$this->config['uri']);
        if ($conn === false) {
            throw new \RuntimeException('ldap_connect failed');
        }
        ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($conn, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($conn, LDAP_OPT_NETWORK_TIMEOUT, (int)($this->config['timeout'] ?? 5));
        if (!empty($this->config['start_tls'])) {
            @ldap_start_tls($conn);
        }
        $bindDn = $this->config['bind_dn'] ?? null;
        $bindPw = $this->config['bind_password'] ?? null;
        if (!@ldap_bind($conn, $bindDn ?: null, $bindPw ?: null)) {
            throw new \RuntimeException('ldap_bind failed: ' . ldap_error($conn));
        }

        $base = (string)$this->config['base_dn'];
        $filter = sprintf((string)($this->config['user_filter'] ?? '(&(objectClass=user)(sAMAccountName=%s))'),
            ldap_escape($user->name, '', LDAP_ESCAPE_FILTER));
        $sr = @ldap_search($conn, $base, $filter, ['distinguishedName', 'memberOf'], 0, 1);
        if ($sr === false) {
            throw new \RuntimeException('user search failed: ' . ldap_error($conn));
        }
        $entries = ldap_get_entries($conn, $sr);
        if (($entries['count'] ?? 0) < 1) {
            return [];
        }
        $entry = $entries[0];
        $userDn = $entry['dn'];

        $groups = [];
        if (!empty($this->config['nested'])) {
            $gf = '(&(objectClass=group)(member:' . self::IN_CHAIN . ':=' . ldap_escape($userDn, '', LDAP_ESCAPE_FILTER) . '))';
            $gsr = @ldap_search($conn, (string)($this->config['group_base_dn'] ?? $base), $gf, ['dn']);
            if ($gsr !== false) {
                $ge = ldap_get_entries($conn, $gsr);
                for ($i = 0; $i < ($ge['count'] ?? 0); $i++) {
                    $groups[] = $ge[$i]['dn'];
                }
            }
        } else {
            for ($i = 0; $i < ($entry['memberof']['count'] ?? 0); $i++) {
                $groups[] = $entry['memberof'][$i];
            }
        }
        @ldap_unbind($conn);
        return array_values(array_unique($groups));
    }
}
