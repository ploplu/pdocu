<?php
declare(strict_types=1);

namespace Pdocu\Util;

/**
 * Append-only audit trail (JSON lines) of security relevant actions:
 * saves, deletes, restores, uploads, role / site / settings changes.
 */
final class AuditLog
{
    private static ?self $default = null;

    public function __construct(private readonly string $file)
    {
    }

    public static function setDefault(self $log): void
    {
        self::$default = $log;
    }

    public static function default(): ?self
    {
        return self::$default;
    }

    /** @param array<string,scalar|null> $details */
    public function write(string $event, string $user, string $site, array $details = []): void
    {
        AtomicFile::ensureDir(dirname($this->file));
        $line = json_encode([
            't' => gmdate('Y-m-d\TH:i:s\Z'),
            'event' => $event,
            'user' => $user !== '' ? $user : 'anonymous',
            'site' => $site,
            'ip' => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        ] + $details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        @file_put_contents($this->file, $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * Entries matching the filter, newest first.
     * @param array{site?:?string,user?:string,event?:string,from?:string,to?:string,text?:string} $f
     * @return list<array<string,mixed>>
     */
    public function query(array $f, int $limit = 500): array
    {
        $fh = is_file($this->file) ? @fopen($this->file, 'rb') : false;
        if ($fh === false) {
            return [];
        }
        $site = $f['site'] ?? null;
        $user = mb_strtolower(trim((string)($f['user'] ?? '')));
        $event = trim((string)($f['event'] ?? ''));
        $from = (string)($f['from'] ?? '');
        $to = (string)($f['to'] ?? '');
        $text = mb_strtolower(trim((string)($f['text'] ?? '')));
        $ring = [];
        while (($line = fgets($fh)) !== false) {
            if ($text !== '' && !str_contains(mb_strtolower($line), $text)) {
                continue;
            }
            $e = json_decode($line, true);
            if (!is_array($e)) {
                continue;
            }
            $day = substr((string)($e['t'] ?? ''), 0, 10);
            if (($site !== null && ($e['site'] ?? '') !== $site)
                || ($user !== '' && !str_contains(mb_strtolower((string)($e['user'] ?? '')), $user))
                || ($event !== '' && !str_starts_with((string)($e['event'] ?? ''), $event))
                || ($from !== '' && $day < $from) || ($to !== '' && $day > $to)) {
                continue;
            }
            $ring[] = $e;
            if (count($ring) > $limit * 2) {
                $ring = array_slice($ring, -$limit);
            }
        }
        fclose($fh);
        return array_reverse(array_slice($ring, -$limit));
    }

    /** Event names that occur in the log (for the filter). @return list<string> */
    public function eventNames(): array
    {
        $names = [];
        foreach ($this->tail(2000) as $e) {
            $names[(string)($e['event'] ?? '')] = true;
        }
        $names = array_keys(array_filter($names, static fn($k) => $k !== '', ARRAY_FILTER_USE_KEY));
        sort($names);
        return $names;
    }

    /** @return list<array<string,mixed>> newest first */
    public function tail(int $limit = 100, ?string $site = null): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $size = filesize($this->file) ?: 0;
        $fh = fopen($this->file, 'rb');
        if ($fh === false) {
            return [];
        }
        // read at most the last 512 KB
        fseek($fh, max(0, $size - 524288));
        $data = stream_get_contents($fh) ?: '';
        fclose($fh);
        $out = [];
        foreach (array_reverse(explode("\n", trim($data))) as $line) {
            $e = json_decode($line, true);
            if (is_array($e) && ($site === null || ($e['site'] ?? '') === $site)) {
                $out[] = $e;
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }
}
