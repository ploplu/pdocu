<?php
declare(strict_types=1);

namespace Pdocu\Auth;

use Pdocu\Util\AtomicFile;

/**
 * Local accounts in data/auth/users.json (outside the web root).
 * Passwords are stored with password_hash() — Argon2id when available, else bcrypt.
 */
final class LocalUserStore
{
    public const NAME_PATTERN = '/^[a-z0-9][a-z0-9._-]{1,63}$/';

    /** @var array<string,LocalUser>|null */
    private ?array $users = null;

    public function __construct(private readonly string $file, private readonly array $policy = [])
    {
    }

    public static function normalizeName(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    public static function validName(string $name): bool
    {
        return (bool)preg_match(self::NAME_PATTERN, $name);
    }

    /** @return array<string,LocalUser> */
    public function all(): array
    {
        if ($this->users === null) {
            $this->users = [];
            $raw = AtomicFile::read($this->file);
            $data = $raw !== null ? json_decode($raw, true) : null;
            foreach ((array)($data['users'] ?? []) as $name => $a) {
                if (is_string($name) && self::validName($name) && is_array($a)) {
                    $this->users[$name] = LocalUser::fromArray($name, $a);
                }
            }
            ksort($this->users);
        }
        return $this->users;
    }

    public function get(string $username): ?LocalUser
    {
        return $this->all()[self::normalizeName($username)] ?? null;
    }

    public function save(LocalUser $u): void
    {
        $this->all();
        $this->users[$u->username] = $u;
        $this->persist();
    }

    public function delete(string $username): void
    {
        $this->all();
        unset($this->users[self::normalizeName($username)]);
        $this->persist();
    }

    private function persist(): void
    {
        ksort($this->users);
        $out = ['users' => []];
        foreach ($this->users as $name => $u) {
            $out['users'][$name] = $u->toArray();
        }
        AtomicFile::write($this->file, (string)json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        @chmod($this->file, 0600);
    }

    public static function hash(string $password): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        return password_hash($password, $algo);
    }

    public function setPassword(LocalUser $u, string $password): void
    {
        $u->passwordHash = self::hash($password);
        $u->passwordChanged = gmdate('Y-m-d\TH:i:s\Z');
    }

    /**
     * Verifies credentials in constant-ish time (a dummy hash is checked for unknown users).
     * Rehashes transparently when the algorithm/cost changed.
     */
    public function verify(string $username, string $password): ?LocalUser
    {
        static $dummy = null;
        $u = $this->get($username);
        // unknown users cost the same time as known ones (no username enumeration)
        $hash = $u?->passwordHash ?: ($dummy ??= self::hash(bin2hex(random_bytes(16))));
        $ok = password_verify($password, $hash);
        if (!$ok || $u === null || !$u->active || $u->passwordHash === '') {
            return null;
        }
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        if (password_needs_rehash($u->passwordHash, $algo)) {
            $u->passwordHash = self::hash($password);
            $this->save($u);
        }
        return $u;
    }

    /**
     * Password rules. Returns translation keys of violated rules ([] = ok).
     * @return list<string>
     */
    public function checkPolicy(string $password, string $username): array
    {
        $errors = [];
        $min = (int)($this->policy['min_password_length'] ?? 10);
        if (mb_strlen($password) < $min) {
            $errors[] = 'pw_too_short';
        }
        if (strlen($password) > 1024) {
            $errors[] = 'pw_too_long';
        }
        if ($username !== '' && str_contains(mb_strtolower($password), mb_strtolower($username))) {
            $errors[] = 'pw_contains_name';
        }
        $classes = 0;
        foreach (['/[a-z]/', '/[A-Z]/', '/[0-9]/', '/[^a-zA-Z0-9]/'] as $re) {
            $classes += preg_match($re, $password) ? 1 : 0;
        }
        if ($classes < (int)($this->policy['min_char_classes'] ?? 3)) {
            $errors[] = 'pw_too_simple';
        }
        if (in_array(mb_strtolower($password), ['password123!', 'passwort123!', 'welcome123!', 'qwertz12345', 'qwerty12345'], true)) {
            $errors[] = 'pw_too_simple';
        }
        return array_values(array_unique($errors));
    }

    /** Random password that satisfies the policy (shown once to the admin). */
    public static function generatePassword(int $length = 16): string
    {
        $sets = ['abcdefghijkmnpqrstuvwxyz', 'ABCDEFGHJKLMNPQRSTUVWXYZ', '23456789', '!#%+-_=?'];
        $chars = [];
        foreach ($sets as $s) {
            $chars[] = $s[random_int(0, strlen($s) - 1)];
        }
        $all = implode('', $sets);
        while (count($chars) < $length) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }
        return implode('', $chars);
    }
}
