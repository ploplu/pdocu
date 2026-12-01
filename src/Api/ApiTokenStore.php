<?php
declare(strict_types=1);

namespace Pdocu\Api;

use Pdocu\Util\AtomicFile;

/**
 * API tokens of a site (<site>/api-tokens.json). A token is shown once when it is created;
 * only its SHA-256 hash is stored. Format: "pdocu_<id>_<secret>".
 *   scope read  → acts as a reader of the site
 *   scope write → acts as an editor (changes go through review when the site requires it)
 */
final class ApiTokenStore
{
    public const SCOPES = ['read', 'write'];

    public function __construct(private readonly string $file)
    {
    }

    private function load(): array
    {
        $d = json_decode((string)AtomicFile::read($this->file), true);
        return is_array($d) ? $d : [];
    }

    private function store(callable $fn): void
    {
        AtomicFile::ensureDir(dirname($this->file));
        AtomicFile::update($this->file, static function (?string $raw) use ($fn) {
            $d = $raw !== null ? json_decode($raw, true) : null;
            $d = $fn(is_array($d) ? $d : []);
            return (string)json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
    }

    /**
     * @return array{id:string,token:string} the plain token — shown once
     */
    public function create(string $name, string $scope, string $by, int $days = 0): array
    {
        $id = bin2hex(random_bytes(4));
        $secret = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $token = 'pdocu_' . $id . '_' . $secret;
        $entry = [
            'name' => mb_substr(trim($name), 0, 100) ?: 'token',
            'scope' => in_array($scope, self::SCOPES, true) ? $scope : 'read',
            'hash' => hash('sha256', $token),
            'by' => $by,
            'created' => gmdate('Y-m-d\TH:i:s\Z'),
            'expires' => $days > 0 ? gmdate('Y-m-d\TH:i:s\Z', time() + $days * 86400) : '',
            'last_used' => '',
        ];
        $this->store(static function (array $d) use ($id, $entry) {
            $d[$id] = $entry;
            return $d;
        });
        return ['id' => $id, 'token' => $token];
    }

    /** @return array<string,array<string,string>> id → token info (without hash) */
    public function all(): array
    {
        $out = [];
        foreach ($this->load() as $id => $t) {
            unset($t['hash']);
            $t['expired'] = ($t['expires'] ?? '') !== '' && $t['expires'] < gmdate('Y-m-d\TH:i:s\Z');
            $out[(string)$id] = $t;
        }
        return $out;
    }

    public function revoke(string $id): void
    {
        $this->store(static function (array $d) use ($id) {
            unset($d[$id]);
            return $d;
        });
    }

    /** @return array{id:string,name:string,scope:string}|null */
    public function verify(string $token): ?array
    {
        if (!preg_match('/^pdocu_([0-9a-f]{8})_[A-Za-z0-9_-]{20,64}$/', $token, $m)) {
            return null;
        }
        $t = $this->load()[$m[1]] ?? null;
        if (!is_array($t) || !hash_equals((string)($t['hash'] ?? ''), hash('sha256', $token))) {
            return null;
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        if (($t['expires'] ?? '') !== '' && $t['expires'] < $now) {
            return null;
        }
        // remember the last use (at most once a minute)
        if (substr((string)($t['last_used'] ?? ''), 0, 16) !== substr($now, 0, 16)) {
            $this->store(static function (array $d) use ($m, $now) {
                if (isset($d[$m[1]])) {
                    $d[$m[1]]['last_used'] = $now;
                }
                return $d;
            });
        }
        return ['id' => $m[1], 'name' => (string)$t['name'], 'scope' => (string)$t['scope']];
    }
}
