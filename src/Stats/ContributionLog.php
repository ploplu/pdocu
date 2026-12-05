<?php
declare(strict_types=1);

namespace Pdocu\Stats;

use Pdocu\Util\AtomicFile;

/**
 * Who changed what, for the contribution statistics (Admin → Reports → Contributions).
 *   <site>/stats/contrib/YYYY-MM.log   lines: "<date>\t<kind>\t<user>\t<path>"
 * Kinds: create, edit, minor (minor edit), delete, revert (restored an older revision).
 */
final class ContributionLog
{
    public const KINDS = ['create', 'edit', 'minor', 'delete', 'revert'];

    public function __construct(private readonly string $dir)
    {
    }

    public static function kindOf(bool $created, bool $minor): string
    {
        return $created ? 'create' : ($minor ? 'minor' : 'edit');
    }

    public function record(string $kind, string $user, string $path, ?string $day = null): void
    {
        if (!in_array($kind, self::KINDS, true) || $user === '') {
            return;
        }
        $clean = static fn(string $s) => str_replace(["\t", "\n", "\r"], ' ', $s);
        $day ??= date('Y-m-d');
        AtomicFile::ensureDir($this->dir);
        @file_put_contents($this->dir . '/' . substr($day, 0, 7) . '.log',
            $day . "\t" . $kind . "\t" . $clean($user) . "\t" . $clean($path) . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * Counts per user of the last $days days (0 = everything), most contributions first.
     * @return array{users:array<string,array<string,int>>,totals:array<string,int>,pages:array<string,int>}
     *   users: name => [create, edit, minor, delete, revert, total]; pages: path => changes
     */
    public function summary(int $days = 30, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $from = $days > 0 ? date('Y-m-d', strtotime($today . ' -' . ($days - 1) . ' days')) : '';
        $empty = array_fill_keys(self::KINDS, 0) + ['total' => 0];
        $out = ['users' => [], 'totals' => $empty, 'pages' => []];
        foreach (glob($this->dir . '/*.log') ?: [] as $file) {
            $month = basename($file, '.log');
            if ($month > substr($today, 0, 7) || ($from !== '' && $month < substr($from, 0, 7))) {
                continue;
            }
            $fh = @fopen($file, 'rb');
            if ($fh === false) {
                continue;
            }
            while (($line = fgets($fh)) !== false) {
                $p = explode("\t", rtrim($line, "\r\n"));
                if (count($p) < 4 || !isset($empty[$p[1]]) || $p[0] > $today || ($from !== '' && $p[0] < $from)) {
                    continue;
                }
                $u = &$out['users'][$p[2]];
                $u ??= $empty;
                $u[$p[1]]++;
                $u['total']++;
                unset($u);
                $out['totals'][$p[1]]++;
                $out['totals']['total']++;
                $out['pages'][$p[3]] = ($out['pages'][$p[3]] ?? 0) + 1;
            }
            fclose($fh);
        }
        uksort($out['users'], static fn($a, $b) => [$out['users'][$b]['total'], $a] <=> [$out['users'][$a]['total'], $b]);
        arsort($out['pages']);
        return $out;
    }
}
