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
