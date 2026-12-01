<?php
declare(strict_types=1);

namespace Pdocu\Stats;

use Pdocu\Util\AtomicFile;

/**
 * Anonymous usage statistics of a site (site setting "stats"): page views per day and search
 * terms with their number of results. No user names, IP addresses or cookies are stored.
 *   <site>/stats/YYYY-MM.log   lines: "<date>\tv\t<path>"  or  "<date>\ts\t<results>\t<query>"
 */
final class StatsLog
{
    private const BOTS = '/bot|crawl|spider|slurp|curl|wget|python|httpclient|monitor|preview|headless/i';

    public function __construct(private readonly string $dir)
    {
    }

    public static function isBot(string $userAgent): bool
    {
        return $userAgent === '' || (bool)preg_match(self::BOTS, $userAgent);
    }

    public function view(string $path, ?string $day = null): void
    {
        $this->append(($day ?? date('Y-m-d')) . "\tv\t" . str_replace(["\t", "\n", "\r"], '', $path));
    }

    public function search(string $query, int $results, ?string $day = null): void
    {
        $q = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $query) ?? ''));
        if ($q === '' || mb_strlen($q) > 100) {
            return;
        }
        $this->append(($day ?? date('Y-m-d')) . "\ts\t" . $results . "\t" . str_replace(["\t", "\n", "\r"], ' ', $q));
    }

    private function append(string $line): void
    {
        AtomicFile::ensureDir($this->dir);
        @file_put_contents($this->dir . '/' . substr($line, 0, 7) . '.log', $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * Totals of the last $days days.
     * @return array{views:array<string,int>,daily:array<string,int>,searches:array<string,int>,empty:array<string,int>,total:int}
     */
    public function summary(int $days = 30, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $from = date('Y-m-d', strtotime($today . ' -' . max(0, $days - 1) . ' days'));
        $out = ['views' => [], 'daily' => [], 'searches' => [], 'empty' => [], 'total' => 0];
        for ($d = $from; $d <= $today; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $out['daily'][$d] = 0;
        }
        $months = [];
        for ($m = substr($from, 0, 7); $m <= substr($today, 0, 7); $m = date('Y-m', strtotime($m . '-01 +1 month'))) {
            $months[] = $m;
        }
        foreach ($months as $m) {
            $fh = @fopen($this->dir . '/' . $m . '.log', 'rb');
            if ($fh === false) {
                continue;
            }
            while (($line = fgets($fh)) !== false) {
                $p = explode("\t", rtrim($line, "\n"));
                if (count($p) < 3 || $p[0] < $from || $p[0] > $today) {
                    continue;
                }
                if ($p[1] === 'v') {
                    $out['views'][$p[2]] = ($out['views'][$p[2]] ?? 0) + 1;
                    $out['daily'][$p[0]] = ($out['daily'][$p[0]] ?? 0) + 1;
                    $out['total']++;
                } elseif ($p[1] === 's' && count($p) >= 4) {
                    $out['searches'][$p[3]] = ($out['searches'][$p[3]] ?? 0) + 1;
                    if ((int)$p[2] === 0) {
                        $out['empty'][$p[3]] = ($out['empty'][$p[3]] ?? 0) + 1;
                    }
                }
            }
            fclose($fh);
        }
        arsort($out['views']);
        arsort($out['searches']);
        arsort($out['empty']);
        return $out;
    }

    /** Removes log files older than $months months. */
    public function prune(int $months = 24): void
    {
        $limit = date('Y-m', strtotime('-' . $months . ' months'));
        foreach (glob($this->dir . '/*.log') ?: [] as $f) {
            if (basename($f, '.log') < $limit) {
                @unlink($f);
            }
        }
    }
}
