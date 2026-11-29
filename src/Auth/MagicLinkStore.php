<?php
declare(strict_types=1);

namespace Pdocu\Auth;

use Pdocu\Util\AtomicFile;

/**
 * Magic links (guest access): a secret URL /access/<token> that gives whoever opens it the role
 * "reader" on one site for the rest of the browser session — for people without an account who are
 * sent from a helpdesk article. Never more than reader; revoking or expiring a link ends access at once.
 *
 * Stored in data/auth/magic-links.json (outside the web root). The token is kept in clear so admins
 * can copy the link again later; it grants nothing beyond what the link itself is meant to grant.
 */
final class MagicLinkStore
{
    public const ROLE = Role::READER;

    public function __construct(private readonly string $file)
    {
    }

    /** @return array<string,array> id → link, newest first; optionally only one site */
    public function all(?string $site = null): array
    {
        $links = $this->load();
        if ($site !== null) {
            $links = array_filter($links, fn(array $l) => ($l['site'] ?? '') === $site);
        }
        uasort($links, fn($a, $b) => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
        return $links;
    }

    public function get(string $id): ?array
    {
        return $this->load()[$id] ?? null;
    }

    public function findByToken(string $token): ?array
    {
        if (!self::validToken($token)) {
            return null;
        }
        foreach ($this->load() as $l) {
            if (hash_equals((string)($l['token'] ?? ''), $token)) {
                return $l;
            }
        }
        return null;
    }

    public static function validToken(string $token): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9_-]{32}$/', $token);
    }

    /** $expires: "YYYY-MM-DD" (valid through that day, UTC) or "" for no expiry. */
    public function create(string $site, string $label, string $expires, string $landing, string $by): array
    {
        $link = [
            'id' => bin2hex(random_bytes(6)),
            'site' => $site,
            'label' => $label,
            'token' => rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '='),
            'landing' => $landing,
            'expires' => $expires !== '' ? $expires . 'T23:59:59Z' : '',
            'created_by' => $by,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'revoked_at' => '',
            'uses' => 0,
            'last_used' => '',
        ];
        $this->change(function (array $links) use ($link): array {
            $links[$link['id']] = $link;
            return $links;
        });
        return $link;
    }

    public function revoke(string $id): void
    {
        $this->change(function (array $links) use ($id): array {
            if (isset($links[$id]) && $links[$id]['revoked_at'] === '') {
                $links[$id]['revoked_at'] = gmdate('Y-m-d\TH:i:s\Z');
            }
            return $links;
        });
    }

    public function delete(string $id): void
    {
        $this->change(function (array $links) use ($id): array {
            unset($links[$id]);
            return $links;
        });
    }

    public function recordUse(string $id): void
    {
        $this->change(function (array $links) use ($id): array {
            if (isset($links[$id])) {
                $links[$id]['uses'] = (int)$links[$id]['uses'] + 1;
                $links[$id]['last_used'] = gmdate('Y-m-d\TH:i:s\Z');
            }
            return $links;
        });
    }

    public static function isActive(array $link, ?int $now = null): bool
    {
        if (($link['revoked_at'] ?? '') !== '') {
            return false;
        }
        $exp = (string)($link['expires'] ?? '');
        return $exp === '' || strtotime($exp) >= ($now ?? time());
    }

    /** "active" | "expired" | "revoked" */
    public static function status(array $link): string
    {
        return ($link['revoked_at'] ?? '') !== '' ? 'revoked' : (self::isActive($link) ? 'active' : 'expired');
    }

    /** @var array<string,array>|null per-request cache */
    private ?array $cache = null;

    private function load(): array
    {
        if ($this->cache === null) {
            $d = json_decode((string)AtomicFile::read($this->file), true);
            $this->cache = is_array($d) ? $d : [];
        }
        return $this->cache;
    }

    private function change(callable $fn): void
    {
        AtomicFile::update($this->file, function (?string $json) use ($fn): string {
            $d = json_decode((string)$json, true);
            $links = $fn(is_array($d) ? $d : []);
            $this->cache = $links;
            return (string)json_encode($links, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        });
    }
}
