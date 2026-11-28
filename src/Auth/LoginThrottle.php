<?php
declare(strict_types=1);

namespace Pdocu\Auth;

use Pdocu\Util\AtomicFile;

/**
 * Brute-force protection for the local sign-in.
 * Failures are counted per account+IP and per IP; after too many failures further
 * attempts are refused for a lockout period (which grows with repeated lockouts).
 */
final class LoginThrottle
{
    /** @var callable():int */
    private $clock;

    public function __construct(
        private readonly string $file,
        private readonly int $maxAttempts = 5,
        private readonly int $lockoutSeconds = 900,
        private readonly int $maxPerIp = 30,
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn(): int => time();
    }

    /** @return list<string> */
    private static function keys(string $username, string $ip): array
    {
        return ['u:' . hash('sha256', mb_strtolower($username) . '|' . $ip), 'ip:' . hash('sha256', $ip)];
    }

    /** Seconds until the next attempt is allowed (0 = allowed). */
    public function blockedFor(string $username, string $ip): int
    {
        $data = $this->load();
        $now = ($this->clock)();
        $wait = 0;
        foreach (self::keys($username, $ip) as $k) {
            $until = (int)($data[$k]['until'] ?? 0);
            if ($until > $now) {
                $wait = max($wait, $until - $now);
            }
        }
        return $wait;
    }

    public function failure(string $username, string $ip): void
    {
        $now = ($this->clock)();
        $this->update(function (array $data) use ($username, $ip, $now) {
            [$uk, $ik] = self::keys($username, $ip);
            foreach ([$uk => $this->maxAttempts, $ik => $this->maxPerIp] as $k => $limit) {
                $e = $data[$k] ?? ['count' => 0, 'until' => 0, 'locks' => 0, 't' => $now];
                // failures older than one hour are forgotten
                if ($now - (int)$e['t'] > 3600 && (int)$e['until'] < $now) {
                    $e = ['count' => 0, 'until' => 0, 'locks' => (int)$e['locks'], 't' => $now];
                }
                $e['count']++;
                $e['t'] = $now;
                if ($e['count'] >= $limit) {
                    $e['locks']++;
                    $e['until'] = $now + $this->lockoutSeconds * min(8, 2 ** ($e['locks'] - 1));
                    $e['count'] = 0;
                }
                $data[$k] = $e;
            }
            return $data;
        });
    }

    public function success(string $username, string $ip): void
    {
        $this->update(function (array $data) use ($username, $ip) {
            unset($data[self::keys($username, $ip)[0]]);
            return $data;
        });
    }

    private function load(): array
    {
        $raw = AtomicFile::read($this->file);
        $d = $raw ? json_decode($raw, true) : null;
        return is_array($d) ? $d : [];
    }

    /** @param callable(array):array $fn */
    private function update(callable $fn): void
    {
        $now = ($this->clock)();
        AtomicFile::update($this->file, function (?string $raw) use ($fn, $now) {
            $d = $raw ? json_decode($raw, true) : null;
            $d = $fn(is_array($d) ? $d : []);
            // garbage-collect stale entries
            foreach ($d as $k => $e) {
                if ((int)($e['until'] ?? 0) < $now && $now - (int)($e['t'] ?? 0) > 86400) {
                    unset($d[$k]);
                }
            }
            return (string)json_encode($d);
        });
    }
}
