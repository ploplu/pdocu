<?php
declare(strict_types=1);

namespace Pdocu\Auth;

use Pdocu\Util\AtomicFile;

/**
 * Personal settings of signed-in users (data/auth/preferences.json), for local accounts
 * as well as Windows / directory users who have no local account.
 *
 * Keys are per identity: "local:jdoe" and "dir:corp\jdoe" are different people.
 */
final class UserPreferences
{
    /** known preferences */
    private const KEYS = ['theme', 'scheme', 'lang'];

    /** light/dark choice; '' = never chosen (the browser cookie decides) */
    public const SCHEMES = ['auto', 'light', 'dark'];

    /** @var array<string,array<string,string>>|null */
    private ?array $data = null;

    public function __construct(private readonly string $file)
    {
    }

    public static function key(User $user): ?string
    {
        if (!$user->isAuthenticated()) {
            return null;
        }
        if ($user->isLocal()) {
            return 'local:' . $user->name;
        }
        return 'dir:' . ($user->domain !== '' ? mb_strtolower($user->domain) . '\\' : '') . $user->name;
    }

    /** @return array<string,string> */
    public function for(User $user): array
    {
        $key = self::key($user);
        return $key === null ? [] : ($this->load()[$key] ?? []);
    }

    public function get(User $user, string $pref): string
    {
        return $this->for($user)[$pref] ?? '';
    }

    /** @param array<string,string> $values '' removes a preference */
    public function set(User $user, array $values): void
    {
        $key = self::key($user);
        if ($key === null) {
            return;
        }
        AtomicFile::update($this->file, function (?string $raw) use ($key, $values) {
            $all = $raw ? json_decode($raw, true) : [];
            $all = is_array($all) ? $all : [];
            $mine = is_array($all[$key] ?? null) ? $all[$key] : [];
            foreach (self::KEYS as $k) {
                if (!array_key_exists($k, $values)) {
                    continue;
                }
                $v = mb_substr(trim((string)$values[$k]), 0, 100);
                if ($v === '') {
                    unset($mine[$k]);
                } else {
                    $mine[$k] = $v;
                }
            }
            if ($mine === []) {
                unset($all[$key]);
            } else {
                $all[$key] = $mine;
            }
            $this->data = $all;
            return (string)json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
    }

    /** Removes everything stored for a local account (when it is deleted). */
    public function forgetLocal(string $username): void
    {
        AtomicFile::update($this->file, function (?string $raw) use ($username) {
            $all = $raw ? json_decode($raw, true) : [];
            $all = is_array($all) ? $all : [];
            unset($all['local:' . $username]);
            $this->data = $all;
            return (string)json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
    }

    /** @return array<string,array<string,string>> */
    private function load(): array
    {
        if ($this->data === null) {
            $raw = AtomicFile::read($this->file);
            $d = $raw !== null ? json_decode($raw, true) : null;
            $this->data = is_array($d) ? $d : [];
        }
        return $this->data;
    }
}
