<?php
declare(strict_types=1);

namespace Pdocu\Auth;

use Pdocu\Util\AtomicFile;
use Pdocu\Util\Secrets;

/**
 * Second factors of form sign-ins (data/auth/mfa.json), keyed by "local:<name>" or "ad:<name>".
 * The TOTP key is stored encrypted (see Secrets); recovery codes only as SHA-256 hashes.
 */
final class MfaStore
{
    public const RECOVERY_CODES = 10;

    public function __construct(private readonly string $file, private readonly Secrets $secrets)
    {
    }

    public static function key(string $kind, string $name): string
    {
        return ($kind === 'ad' ? 'ad' : 'local') . ':' . mb_strtolower($name);
    }

    /** @return array<string,array{created:string,last_used:string,recovery_left:int}> */
    public function all(): array
    {
        $out = [];
        foreach ($this->load() as $k => $e) {
            $out[$k] = ['created' => (string)($e['created'] ?? ''), 'last_used' => (string)($e['last_used'] ?? ''),
                'recovery_left' => count((array)($e['recovery'] ?? []))];
        }
        ksort($out);
        return $out;
    }

    public function isEnrolled(string $key): bool
    {
        return isset($this->load()[$key]);
    }

    public function recoveryLeft(string $key): int
    {
        return count((array)($this->load()[$key]['recovery'] ?? []));
    }

    /**
     * Activates MFA with a confirmed secret.
     * @return list<string> the recovery codes (shown once)
     */
    public function enroll(string $key, string $secret, int $confirmedStep): array
    {
        $codes = self::newRecoveryCodes();
        $this->update(function (array $d) use ($key, $secret, $confirmedStep, $codes) {
            $d[$key] = [
                'secret' => $this->secrets->encrypt($secret),
                'last_step' => $confirmedStep,
                'recovery' => array_map(self::hashCode(...), $codes),
                'created' => gmdate('Y-m-d\TH:i:s\Z'),
                'last_used' => gmdate('Y-m-d\TH:i:s\Z'),
            ];
            return $d;
        });
        return $codes;
    }

    /** @return list<string> */
    public function regenerateRecovery(string $key): array
    {
        $codes = self::newRecoveryCodes();
        $this->update(function (array $d) use ($key, $codes) {
            if (isset($d[$key])) {
                $d[$key]['recovery'] = array_map(self::hashCode(...), $codes);
            }
            return $d;
        });
        return $codes;
    }

    public function remove(string $key): void
    {
        $this->update(function (array $d) use ($key) {
            unset($d[$key]);
            return $d;
        });
    }

    /**
     * Accepts a current authenticator code (each only once) or an unused recovery code.
     * @return 'totp'|'recovery'|null
     */
    public function verify(string $key, string $code, ?int $now = null): ?string
    {
        $result = null;
        $this->update(function (array $d) use ($key, $code, $now, &$result) {
            $e = $d[$key] ?? null;
            if (!is_array($e)) {
                return $d;
            }
            $secret = $this->secrets->decrypt((string)($e['secret'] ?? ''));
            $step = $secret !== '' ? Totp::verify($secret, $code, (int)($e['last_step'] ?? 0), 1, $now) : null;
            if ($step !== null) {
                $d[$key]['last_step'] = $step;
                $result = 'totp';
            } else {
                $h = self::hashCode($code);
                $left = (array)($e['recovery'] ?? []);
                $i = array_search($h, $left, true);
                if ($i !== false && preg_match('/^[a-z0-9]{5}-?[a-z0-9]{5}$/i', trim($code))) {
                    unset($left[$i]);
                    $d[$key]['recovery'] = array_values($left);
                    $result = 'recovery';
                }
            }
            if ($result !== null) {
                $d[$key]['last_used'] = gmdate('Y-m-d\TH:i:s\Z');
            }
            return $d;
        });
        return $result;
    }

    /** @return list<string> "abcde-fghij" */
    private static function newRecoveryCodes(): array
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $c = '';
            for ($j = 0; $j < 10; $j++) {
                $c .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $codes[] = substr($c, 0, 5) . '-' . substr($c, 5);
        }
        return $codes;
    }

    private static function hashCode(string $code): string
    {
        return hash('sha256', strtolower(preg_replace('/[^a-z0-9]/i', '', $code) ?? ''));
    }

    private function load(): array
    {
        $d = json_decode((string)AtomicFile::read($this->file), true);
        return is_array($d) ? $d : [];
    }

    private function update(callable $fn): void
    {
        AtomicFile::update($this->file, function (?string $raw) use ($fn) {
            $d = $raw !== null ? json_decode($raw, true) : null;
            return (string)json_encode($fn(is_array($d) ? $d : []), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        });
    }
}
