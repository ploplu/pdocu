<?php
declare(strict_types=1);

namespace Pdocu\Ops;

use Pdocu\History\HistoryStore;
use Pdocu\Util\AtomicFile;

/**
 * Disk usage of a site (Admin → Storage) and its history cleanup rules
 * (<site>/history-rules.json: keep, days, auto, last run).
 */
final class Storage
{
    public const PARTS = ['pages', 'media', 'history', 'versions', 'trash', 'review', 'index', 'git', 'other'];

    public function __construct(private readonly string $siteDir)
    {
    }

    /**
     * @return array<string,array{bytes:int,files:int}> by part (see PARTS) + "total"
     */
    public function usage(): array
    {
        $out = array_fill_keys([...self::PARTS, 'total'], ['bytes' => 0, 'files' => 0]);
        if (!is_dir($this->siteDir)) {
            return $out;
        }
        $add = static function (string $part, int $bytes) use (&$out): void {
            $out[$part]['bytes'] += $bytes;
            $out[$part]['files']++;
            $out['total']['bytes'] += $bytes;
            $out['total']['files']++;
        };
        foreach (scandir($this->siteDir) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $full = $this->siteDir . '/' . $e;
            if (is_file($full)) {
                $add('other', (int)filesize($full));
                continue;
            }
            if ($e === 'content') {
                self::walk($full, static function (string $f, string $rel) use ($add) {
                    $add(preg_match('#(^|/)_media/#', $rel) ? 'media' : 'pages', (int)filesize($f));
                });
                continue;
            }
            $part = match ($e) {
                'history' => 'history',
                'versions' => 'versions',
                'trash' => 'trash',
                'review' => 'review',
                'index', 'stats' => 'index',
                'git' => 'git',
                default => 'other',
            };
            self::walk($full, static fn(string $f) => $add($part, (int)filesize($f)));
        }
        return $out;
    }

    /** Bytes and files below a directory. @return array{bytes:int,files:int} */
    public static function dirSize(string $dir): array
    {
        $r = ['bytes' => 0, 'files' => 0];
        if (is_dir($dir)) {
            self::walk($dir, static function (string $f) use (&$r) {
                $r['bytes'] += (int)filesize($f);
                $r['files']++;
            });
        }
        return $r;
    }

    /** @param callable(string,string):void $fn absolute file, path relative to $dir */
    private static function walk(string $dir, callable $fn, string $rel = '', int $depth = 0): void
    {
        if ($depth > 40) {
            return;
        }
        foreach (scandir($dir) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $f = $dir . '/' . $e;
            if (is_link($f)) {
                continue;
            }
            $r = $rel === '' ? $e : $rel . '/' . $e;
            if (is_dir($f)) {
                self::walk($f, $fn, $r, $depth + 1);
            } elseif (is_file($f)) {
                $fn($f, $r);
            }
        }
    }

    // --- history cleanup rules ---------------------------------------------------------

    private function rulesFile(): string
    {
        return $this->siteDir . '/history-rules.json';
    }

    /** @return array{keep:int,days:int,auto:bool,last:string} keep/days 0 = no limit */
    public function rules(): array
    {
        $j = json_decode((string)AtomicFile::read($this->rulesFile()), true);
        $j = is_array($j) ? $j : [];
        return [
            'keep' => max(0, (int)($j['keep'] ?? 0)),
            'days' => max(0, (int)($j['days'] ?? 0)),
            'auto' => (bool)($j['auto'] ?? false),
            'last' => (string)($j['last'] ?? ''),
        ];
    }

    public function saveRules(int $keep, int $days, bool $auto): void
    {
        $r = $this->rules();
        $r['keep'] = max(0, min(10000, $keep));
        $r['days'] = max(0, min(36500, $days));
        $r['auto'] = $auto && ($r['keep'] > 0 || $r['days'] > 0);
        AtomicFile::write($this->rulesFile(), (string)json_encode($r, JSON_PRETTY_PRINT));
    }

    /** Applies the rules now. @return array{revisions:int,bytes:int,pages:int} */
    public function prune(HistoryStore $history, bool $dryRun = false): array
    {
        $r = $this->rules();
        $result = $history->prune($r['keep'], $r['days'], $dryRun);
        if (!$dryRun) {
            $r['last'] = gmdate('Y-m-d\TH:i:s\Z');
            AtomicFile::write($this->rulesFile(), (string)json_encode($r, JSON_PRETTY_PRINT));
        }
        return $result;
    }

    /** Automatic cleanup is switched on and did not run today. */
    public function isDue(): bool
    {
        $r = $this->rules();
        return $r['auto'] && ($r['keep'] > 0 || $r['days'] > 0) && substr($r['last'], 0, 10) !== gmdate('Y-m-d');
    }
}
