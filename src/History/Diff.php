<?php
declare(strict_types=1);

namespace Pdocu\History;

/**
 * Minimal line-based LCS diff.
 */
final class Diff
{
    /**
     * @return list<array{op:string,line:string,a:?int,b:?int}> op: "=" | "-" | "+"
     */
    public static function lines(string $old, string $new): array
    {
        $a = $old === '' ? [] : explode("\n", str_replace("\r\n", "\n", $old));
        $b = $new === '' ? [] : explode("\n", str_replace("\r\n", "\n", $new));

        // Trim common prefix/suffix to keep the LCS table small.
        $pre = 0;
        $na = count($a);
        $nb = count($b);
        while ($pre < $na && $pre < $nb && $a[$pre] === $b[$pre]) {
            $pre++;
        }
        $suf = 0;
        while ($suf < $na - $pre && $suf < $nb - $pre && $a[$na - 1 - $suf] === $b[$nb - 1 - $suf]) {
            $suf++;
        }
        $ma = array_slice($a, $pre, $na - $pre - $suf);
        $mb = array_slice($b, $pre, $nb - $pre - $suf);

        $out = [];
        for ($i = 0; $i < $pre; $i++) {
            $out[] = ['op' => '=', 'line' => $a[$i], 'a' => $i + 1, 'b' => $i + 1];
        }

        $n = count($ma);
        $m = count($mb);
        if ($n * $m > 600_000) {
            // Too large for LCS: show as full replacement.
            foreach ($ma as $k => $l) {
                $out[] = ['op' => '-', 'line' => $l, 'a' => $pre + $k + 1, 'b' => null];
            }
            foreach ($mb as $k => $l) {
                $out[] = ['op' => '+', 'line' => $l, 'a' => null, 'b' => $pre + $k + 1];
            }
        } else {
            $L = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
            for ($i = $n - 1; $i >= 0; $i--) {
                for ($j = $m - 1; $j >= 0; $j--) {
                    $L[$i][$j] = $ma[$i] === $mb[$j] ? $L[$i + 1][$j + 1] + 1 : max($L[$i + 1][$j], $L[$i][$j + 1]);
                }
            }
            $i = $j = 0;
            while ($i < $n || $j < $m) {
                if ($i < $n && $j < $m && $ma[$i] === $mb[$j]) {
                    $out[] = ['op' => '=', 'line' => $ma[$i], 'a' => $pre + $i + 1, 'b' => $pre + $j + 1];
                    $i++;
                    $j++;
                } elseif ($j < $m && ($i >= $n || $L[$i][$j + 1] >= $L[$i + 1][$j])) {
                    $out[] = ['op' => '+', 'line' => $mb[$j], 'a' => null, 'b' => $pre + $j + 1];
                    $j++;
                } else {
                    $out[] = ['op' => '-', 'line' => $ma[$i], 'a' => $pre + $i + 1, 'b' => null];
                    $i++;
                }
            }
        }

        for ($k = 0; $k < $suf; $k++) {
            $ia = $na - $suf + $k;
            $ib = $nb - $suf + $k;
            $out[] = ['op' => '=', 'line' => $a[$ia], 'a' => $ia + 1, 'b' => $ib + 1];
        }
        return $out;
    }

    /** @return array{added:int,removed:int} */
    public static function stats(array $ops): array
    {
        $s = ['added' => 0, 'removed' => 0];
        foreach ($ops as $o) {
            if ($o['op'] === '+') {
                $s['added']++;
            } elseif ($o['op'] === '-') {
                $s['removed']++;
            }
        }
        return $s;
    }

    /**
     * Collapses long unchanged runs, keeping $context lines around changes.
     * Returns ops with additional {op:"…", count:n} markers.
     */
    public static function withContext(array $ops, int $context = 3): array
    {
        $n = count($ops);
        $keep = array_fill(0, $n, false);
        foreach ($ops as $i => $o) {
            if ($o['op'] !== '=') {
                for ($k = max(0, $i - $context); $k <= min($n - 1, $i + $context); $k++) {
                    $keep[$k] = true;
                }
            }
        }
        $out = [];
        $skipped = 0;
        foreach ($ops as $i => $o) {
            if ($keep[$i]) {
                if ($skipped > 0) {
                    $out[] = ['op' => '…', 'line' => '', 'a' => null, 'b' => null, 'count' => $skipped];
                    $skipped = 0;
                }
                $out[] = $o;
            } else {
                $skipped++;
            }
        }
        if ($skipped > 0) {
            $out[] = ['op' => '…', 'line' => '', 'a' => null, 'b' => null, 'count' => $skipped];
        }
        return $out;
    }
}
