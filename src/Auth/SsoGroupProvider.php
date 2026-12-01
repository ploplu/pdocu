<?php
declare(strict_types=1);

namespace Pdocu\Auth;

/**
 * Groups of the signed-in user from single sign-on (OIDC groups claim / SAML groups attribute),
 * kept in the session; falls back to the directory (LDAP) for everybody else.
 */
final class SsoGroupProvider implements GroupProvider
{
    public function __construct(private readonly ?GroupProvider $directory = null)
    {
    }

    public function groupsFor(User $user): array
    {
        $sso = $_SESSION['pdocu_sso'] ?? null;
        if (is_array($sso) && ($sso['name'] ?? null) === $user->name && $user->source === 'session'
            && in_array($_SESSION['pdocu_auth'] ?? '', ['oidc', 'saml'], true)) {
            return array_values(array_filter((array)($sso['groups'] ?? []), 'is_string'));
        }
        return $this->directory?->groupsFor($user) ?? [];
    }
}
