<?php
declare(strict_types=1);

namespace Pdocu\Auth;

/** A locally defined account (for people without directory / Windows sign-in). */
final class LocalUser
{
    public string $displayName = '';
    public string $email = '';
    public string $role = Role::READER;
    public string $passwordHash = '';
    public bool $active = true;
    /** user must choose a new password at the next sign-in */
    public bool $mustChange = false;
    public string $created = '';
    public string $passwordChanged = '';
    public string $lastLogin = '';

    public function __construct(public readonly string $username)
    {
    }

    /**
     * Changes whenever the password changes or the account is (de)activated;
     * stored in the session so existing sessions end on such changes.
     */
    public function sessionVersion(): string
    {
        return substr(hash('sha256', $this->passwordHash . '|' . ($this->active ? '1' : '0')), 0, 16);
    }

    public function label(): string
    {
        return $this->displayName !== '' ? $this->displayName : $this->username;
    }

    public function toArray(): array
    {
        return [
            'display_name' => $this->displayName,
            'email' => $this->email,
            'role' => $this->role,
            'password' => $this->passwordHash,
            'active' => $this->active,
            'must_change' => $this->mustChange,
            'created' => $this->created,
            'password_changed' => $this->passwordChanged,
            'last_login' => $this->lastLogin,
        ];
    }

    public static function fromArray(string $username, array $a): self
    {
        $u = new self($username);
        $u->displayName = (string)($a['display_name'] ?? '');
        $u->email = (string)($a['email'] ?? '');
        $u->role = Role::isValid($a['role'] ?? null) ? $a['role'] : Role::READER;
        $u->passwordHash = (string)($a['password'] ?? '');
        $u->active = (bool)($a['active'] ?? true);
        $u->mustChange = (bool)($a['must_change'] ?? false);
        $u->created = (string)($a['created'] ?? '');
        $u->passwordChanged = (string)($a['password_changed'] ?? '');
        $u->lastLogin = (string)($a['last_login'] ?? '');
        return $u;
    }
}
