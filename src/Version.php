<?php
declare(strict_types=1);

namespace Pdocu;

/**
 * Program version: the number from the VERSION file (raised for every release) and the exact commit,
 * read from the git checkout or from the updater's state (data/update/state.json).
 */
final class Version
{
    /** @var array<string,string> */
    private static array $numbers = [];
    /** @var array<string,?string> */
    private static array $commits = [];

    public static function root(): string
    {
        return str_replace('\\', '/', dirname(__DIR__));
    }

    /** "1.2.0", or "dev" when the VERSION file is missing. */
    public static function number(?string $root = null): string
    {
        $root ??= self::root();
        return self::$numbers[$root] ??= self::parse((string)@file_get_contents($root . '/VERSION')) ?? 'dev';
    }

    /** Accepts "1.2.0", "v1.2.0", "1.2.0-beta.1" (first line of a VERSION file). */
    public static function parse(string $s): ?string
    {
        $s = trim((string)strtok(ltrim($s, "\xEF\xBB\xBF"), "\n"));
        return preg_match('/^v?(\d+\.\d+(?:\.\d+)?(?:[-+][0-9A-Za-z.-]+)?)$/', $s, $m) ? $m[1] : null;
    }

    /** Full commit SHA of the installed program, null if unknown. */
    public static function commit(string $dataDir, ?string $root = null): ?string
    {
        $root ??= self::root();
        $key = $root . '|' . $dataDir;
        if (!array_key_exists($key, self::$commits)) {
            if (file_exists($root . '/.git')) {
                $sha = self::gitHead($root)[0];
            } else {
                $state = json_decode((string)@file_get_contents(rtrim($dataDir, '/\\') . '/update/state.json'), true);
                $sha = is_array($state) && is_string($state['sha'] ?? null) ? $state['sha'] : null;
            }
            self::$commits[$key] = $sha;
        }
        return self::$commits[$key];
    }

    /** @return array{0:?string,1:?string} commit SHA and branch of a git checkout, read without running git */
    public static function gitHead(string $root): array
    {
        $dir = $root . '/.git';
        if (is_file($dir) && preg_match('/^gitdir:\s*(.+)$/m', (string)file_get_contents($dir), $m)) {
            $dir = trim($m[1]);                       // worktree / submodule
        }
        $head = trim((string)@file_get_contents($dir . '/HEAD'));
        if (preg_match('/^[0-9a-f]{40}$/', $head)) {
            return [$head, null];
        }
        if (!preg_match('~^ref:\s*(refs/\S+)$~', $head, $m)) {
            return [null, null];
        }
        $branch = preg_replace('~^refs/heads/~', '', $m[1]);
        $sha = trim((string)@file_get_contents($dir . '/' . $m[1]));
        if (!preg_match('/^[0-9a-f]{40}$/', $sha)) {
            $sha = null;
            foreach (@file($dir . '/packed-refs') ?: [] as $line) {
                if (preg_match('~^([0-9a-f]{40}) (\S+)$~', trim($line), $p) && $p[2] === $m[1]) {
                    $sha = $p[1];
                }
            }
        }
        return [$sha, $branch];
    }

    /** Tests: forget cached values. */
    public static function reset(): void
    {
        self::$numbers = [];
        self::$commits = [];
    }
}
