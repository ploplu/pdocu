<?php
declare(strict_types=1);

namespace Pdocu\Auth;

final class User
{
    public function __construct(
        /** normalized lowercase account name ("jdoe"); "" for anonymous */
        public readonly string $name,
        /** domain / realm part if supplied ("CORP", "CORP.LU") */
        public readonly string $domain = '',
        /** raw value as delivered by the web server ("CORP\jdoe") */
        public readonly string $raw = '',
        /** where the identity came from: server|proxy|session|local|dev|none */
        public readonly string $source = 'none',
        /** role on the active site */
        public string $role = Role::PUBLIC,
        /** role outside of any site: "superadmin" for those who manage the whole installation */
        public string $globalRole = Role::PUBLIC,
        /** local accounts: role assigned in the account itself */
        public ?string $localRole = null,
        public string $displayName = '',
    ) {
    }

    /** Guest access through magic links in this session: site id → link label (gives at most "reader" there) */
    public array $grants = [];

    public function isLocal(): bool
    {
        return $this->source === 'local';
    }

    /** Signed in through the application (not the web server) → can sign out. */
    public function canSignOut(): bool
    {
        return $this->source === 'local' || $this->source === 'session';
    }

    public function label(): string
    {
        return $this->displayName !== '' ? $this->displayName : $this->name;
    }

    /** Manages the whole installation (sites, accounts, sign-in, updates) and is admin on every site. */
    public function isSuperadmin(): bool
    {
        return $this->globalRole === Role::SUPERADMIN;
    }

    public static function anonymous(): self
    {
        return new self('');
    }

    public function isAuthenticated(): bool
    {
        return $this->name !== '';
    }

    public function display(): string
    {
        return $this->isAuthenticated() ? ($this->raw !== '' ? $this->raw : $this->name) : 'anonymous';
    }

    public function hasRole(string $required): bool
    {
        return Role::atLeast($this->role, $required);
    }
}
