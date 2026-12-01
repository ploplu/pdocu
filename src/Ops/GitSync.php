<?php
declare(strict_types=1);

namespace Pdocu\Ops;

use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\History\HistoryStore;
use Pdocu\Search\SearchIndex;
use Pdocu\Util\AtomicFile;
use Pdocu\Util\Secrets;

/**
 * Mirrors a site's content folder to a Git repository (and optionally takes changes back).
 *
 *   <site>/git/repo.git   Git directory; the work tree is the site's content folder
 *   <site>/git.json       settings: remote, branch, mode (push | sync), auto, token (encrypted), last run
 *
 * push: every change made in pdocu is committed and pushed.
 * sync: additionally fetches the branch and merges it; when both sides changed the same file,
 *       pdocu's version wins (-X ours). Pages changed in Git get a history entry and are re-indexed.
 *
 * Runs after saving (auto = save), by "Sync now", or by `bin/pdocu.php git:sync` (cron).
 */
final class GitSync
{
    public const MODES = ['push', 'sync'];

    /** sites changed during this request (auto sync after the response) */
    private static array $dirty = [];

    private readonly string $gitDir;
    private readonly string $settingsFile;

    public function __construct(
        private readonly string $siteDir,
        private readonly PageRepository $repo,
        private readonly HistoryStore $history,
        private readonly SearchIndex $index,
        private readonly ?Secrets $secrets = null,
        private readonly string $gitBinary = 'git',
    ) {
        $this->gitDir = $siteDir . '/git/repo.git';
        $this->settingsFile = $siteDir . '/git.json';
    }

    public static function markDirty(string $siteId): void
    {
        self::$dirty[$siteId] = true;
    }

    /** @return list<string> */
    public static function dirtySites(): array
    {
        return array_keys(self::$dirty);
    }

    // --- settings ------------------------------------------------------------------------

    /** @return array{enabled:bool,remote:string,branch:string,mode:string,auto:string,author:string,token_set:bool,last:array} */
    public function settings(): array
    {
        $j = json_decode((string)AtomicFile::read($this->settingsFile), true);
        $j = is_array($j) ? $j : [];
        return [
            'enabled' => (bool)($j['enabled'] ?? false),
            'remote' => (string)($j['remote'] ?? ''),
            'branch' => self::validBranch((string)($j['branch'] ?? '')) ? (string)$j['branch'] : 'main',
            'mode' => in_array($j['mode'] ?? '', self::MODES, true) ? (string)$j['mode'] : 'push',
            'auto' => in_array($j['auto'] ?? '', ['off', 'save'], true) ? (string)$j['auto'] : 'save',
            'author' => (string)($j['author'] ?? ''),
            'token_set' => ($j['token'] ?? '') !== '',
            'last' => is_array($j['last'] ?? null) ? $j['last'] : [],
        ];
    }

    private function raw(): array
    {
        $j = json_decode((string)AtomicFile::read($this->settingsFile), true);
        return is_array($j) ? $j : [];
    }

    public static function validRemote(string $url): bool
    {
        if ($url === '' || $url[0] === '-' || preg_match('/[\s\x00-\x1f]/', $url) || str_contains(strtolower($url), 'ext::')) {
            return false;
        }
        return (bool)preg_match('#^(https://[^/]+/.+|ssh://.+|git@[A-Za-z0-9.-]+:.+|file:///.+)$#', $url);
    }

    public static function validBranch(string $b): bool
    {
        return (bool)preg_match('#^[A-Za-z0-9][A-Za-z0-9._/-]{0,99}$#', $b) && !str_contains($b, '..') && !str_ends_with($b, '.lock');
    }

    public function saveSettings(array $in): void
    {
        $j = $this->raw();
        $j['enabled'] = (bool)($in['enabled'] ?? false);
        $j['remote'] = (string)($in['remote'] ?? '');
        $j['branch'] = self::validBranch((string)($in['branch'] ?? '')) ? (string)$in['branch'] : 'main';
        $j['mode'] = in_array($in['mode'] ?? '', self::MODES, true) ? $in['mode'] : 'push';
        $j['auto'] = in_array($in['auto'] ?? '', ['off', 'save'], true) ? $in['auto'] : 'save';
        $j['author'] = mb_substr(trim((string)($in['author'] ?? '')), 0, 100);
        if (($in['token_clear'] ?? false) === true) {
            $j['token'] = '';
        } elseif (is_string($in['token'] ?? null) && $in['token'] !== '') {
            $j['token'] = $this->secrets?->encrypt($in['token']) ?? $in['token'];
        }
        AtomicFile::ensureDir(dirname($this->settingsFile));
        AtomicFile::write($this->settingsFile, (string)json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function token(): string
    {
        $t = (string)($this->raw()['token'] ?? '');
        return $t === '' ? '' : ($this->secrets?->decrypt($t) ?? $t);
    }

    public static function available(string $binary = 'git'): bool
    {
        if (!function_exists('proc_open')) {
            return false;
        }
        $r = self::exec([$binary, '--version'], null, []);
        return $r['code'] === 0 && str_starts_with($r['out'], 'git version');
    }

    // --- running git -----------------------------------------------------------------------

    /** @return array{code:int,out:string,err:string} */
    private static function exec(array $cmd, ?string $cwd, array $env): array
    {
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $base = [];
        foreach (['PATH', 'SystemRoot', 'TEMP', 'TMP', 'HOME', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'PROGRAMDATA'] as $k) {
            $v = getenv($k);
            if ($v !== false) {
                $base[$k] = $v;
            }
        }
        $proc = @proc_open($cmd, $spec, $pipes, $cwd, $env + $base + ['GIT_TERMINAL_PROMPT' => '0', 'LC_ALL' => 'C']);
        if (!is_resource($proc)) {
            return ['code' => -1, 'out' => '', 'err' => 'git could not be started'];
        }
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($proc), 'out' => trim((string)$out), 'err' => trim((string)$err)];
    }

    /** @return array{code:int,out:string,err:string} */
    private function git(string ...$args): array
    {
        $s = $this->settings();
        $cmd = [$this->gitBinary, '--git-dir=' . $this->gitDir, '--work-tree=' . $this->repo->root(),
            '-c', 'protocol.ext.allow=never', '-c', 'core.autocrlf=false', '-c', 'core.quotepath=off',
            '-c', 'credential.helper=', '-c', 'user.name=' . ($s['author'] !== '' ? $s['author'] : 'pdocu'),
            '-c', 'user.email=pdocu@localhost'];
        $token = $this->token();
        if ($token !== '' && str_starts_with($s['remote'], 'https://')) {
            $cmd[] = '-c';
            $cmd[] = 'http.extraHeader=Authorization: Basic ' . base64_encode('x-access-token:' . $token);
        }
        return self::exec([...$cmd, ...$args], $this->repo->root(), []);
    }

    private function must(array $r, string $what): void
    {
        if ($r['code'] !== 0) {
            throw new \RuntimeException($what . ': ' . self::redact($r['err'] !== '' ? $r['err'] : $r['out']));
        }
    }

    private static function redact(string $s): string
    {
        return mb_substr(preg_replace('#(https?://)[^/@\s]+@#', '$1***@', $s) ?? $s, 0, 800);
    }

    private function init(): void
    {
        $s = $this->settings();
        if (!is_dir($this->gitDir)) {
            AtomicFile::ensureDir(dirname($this->gitDir));
            $this->must(self::exec([$this->gitBinary, 'init', '--bare', '--quiet', $this->gitDir], null, []), 'git init');
            $this->must($this->git('config', 'core.bare', 'false'), 'git config');
            $this->must($this->git('symbolic-ref', 'HEAD', 'refs/heads/' . $s['branch']), 'git symbolic-ref');
        }
        $remote = $this->git('remote', 'get-url', 'origin');
        if ($remote['code'] !== 0) {
            $this->must($this->git('remote', 'add', 'origin', $s['remote']), 'git remote add');
        } elseif ($remote['out'] !== $s['remote']) {
            $this->must($this->git('remote', 'set-url', 'origin', $s['remote']), 'git remote set-url');
        }
    }

    /**
     * Commits pdocu's changes, merges the remote branch (mode sync) and pushes.
     * @return array{ok:bool,message:string,commit:string,pulled:int,pushed:bool}
     */
    public function run(string $reason = 'manual'): array
    {
        $s = $this->settings();
        if ($reason === 'save' && (!$s['enabled'] || $s['auto'] !== 'save')) {
            return ['ok' => true, 'message' => 'off', 'commit' => '', 'pulled' => 0, 'pushed' => false];
        }
        if ($s['remote'] === '' || !self::validRemote($s['remote'])) {
            return $this->remember(['ok' => false, 'message' => 'No valid remote repository configured', 'commit' => '', 'pulled' => 0, 'pushed' => false], $reason);
        }
        AtomicFile::ensureDir($this->siteDir . '/git');
        $lock = @fopen($this->siteDir . '/git/.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return ['ok' => false, 'message' => 'Another sync is running', 'commit' => '', 'pulled' => 0, 'pushed' => false];
        }
        @set_time_limit(300);
        try {
            $this->init();
            $branch = $s['branch'];
            $this->commitLocal('pdocu: changes (' . $reason . ')');
            $pulled = 0;
            $hasHead = $this->git('rev-parse', '--verify', '--quiet', 'HEAD')['code'] === 0;
            if ($s['mode'] === 'sync') {
                $f = $this->git('fetch', '--quiet', 'origin', $branch);
                $remoteExists = $f['code'] === 0 && $this->git('rev-parse', '--verify', '--quiet', 'origin/' . $branch)['code'] === 0;
                if ($f['code'] !== 0 && !str_contains($f['err'], "couldn't find remote ref")) {
                    $this->must($f, 'git fetch');
                }
                if ($remoteExists) {
                    $before = $hasHead ? $this->git('rev-parse', 'HEAD')['out'] : '';
                    if ($hasHead) {
                        $m = $this->git('merge', '--no-edit', '--allow-unrelated-histories', '-X', 'ours', '-m', 'pdocu: merge ' . $branch, 'origin/' . $branch);
                        if ($m['code'] !== 0) {
                            $this->git('merge', '--abort');
                            $this->must($m, 'git merge');
                        }
                    } else {
                        $this->must($this->git('reset', '--hard', '--quiet', 'origin/' . $branch), 'git reset');
                    }
                    $after = $this->git('rev-parse', 'HEAD')['out'];
                    if ($after !== $before) {
                        $pulled = $this->applyRemoteChanges($before, $after);
                    }
                    $hasHead = true;
                }
            }
            $pushed = false;
            if ($hasHead) {
                $p = $this->git('push', '--quiet', 'origin', 'HEAD:refs/heads/' . $branch);
                $this->must($p, 'git push');
                $pushed = true;
            }
            $commit = $hasHead ? substr($this->git('rev-parse', 'HEAD')['out'], 0, 12) : '';
            $msg = $pulled > 0 ? $pulled . ' page(s) updated from Git' : 'OK';
            return $this->remember(['ok' => true, 'message' => $msg, 'commit' => $commit, 'pulled' => $pulled, 'pushed' => $pushed], $reason);
        } catch (\Throwable $e) {
            return $this->remember(['ok' => false, 'message' => $e->getMessage(), 'commit' => '', 'pulled' => 0, 'pushed' => false], $reason);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function commitLocal(string $message): bool
    {
        $this->must($this->git('add', '--all', '.'), 'git add');
        if ($this->git('diff', '--cached', '--quiet')['code'] === 0) {
            return false;
        }
        $names = $this->git('diff', '--cached', '--name-only');
        $pages = array_filter(explode("\n", $names['out']), static fn($l) => str_ends_with($l, '.md'));
        $title = count($pages) === 1 ? 'pdocu: ' . substr((string)reset($pages), 0, -3) : 'pdocu: ' . count($pages) . ' page(s)';
        $this->must($this->git('commit', '--quiet', '-m', $title, '-m', $message), 'git commit');
        return true;
    }

    /** History entries and search index for pages that came from Git. */
    private function applyRemoteChanges(string $before, string $after): int
    {
        $r = $before === '' ? $this->git('ls-tree', '-r', '--name-only', $after) : $this->git('diff', '--name-status', $before, $after);
        $n = 0;
        foreach (explode("\n", $r['out']) as $line) {
            if ($line === '') {
                continue;
            }
            if ($before === '') {
                $status = 'A';
                $file = $line;
            } else {
                $parts = explode("\t", $line);
                $status = $parts[0][0] ?? 'M';
                $file = end($parts);
            }
            if (!str_ends_with($file, '.md') && !str_ends_with($file, '.xml')) {
                continue;
            }
            $path = substr($file, 0, strrpos($file, '.'));
            if (!PathGuard::isValid($path) || str_ends_with($file, '_folder.xml')) {
                continue;
            }
            if ($status === 'D') {
                if (!$this->repo->pageExists($path)) {
                    $this->index->remove($path);
                }
                continue;
            }
            $page = $this->repo->load($path);
            if ($page === null) {
                continue;
            }
            $d = $page->descriptor;
            if ($d->comment === '') {
                $d->comment = 'Git';
            }
            $this->history->record($path, $page->markdown, $d);
            $this->index->update($path, $page->title(), $d->tags, $page->markdown . "\n" . $d->attachmentText(), $d->status, \Pdocu\Search\SearchIndex::extra($d));
            $n++;
        }
        return $n;
    }

    private function remember(array $result, string $reason): array
    {
        $j = $this->raw();
        $j['last'] = $result + ['at' => gmdate('Y-m-d\TH:i:s\Z'), 'reason' => $reason];
        AtomicFile::ensureDir(dirname($this->settingsFile));
        AtomicFile::write($this->settingsFile, (string)json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return $result;
    }

    /** Recent commits for the admin page. @return list<array{hash:string,date:string,author:string,subject:string}> */
    public function log(int $n = 15): array
    {
        if (!is_dir($this->gitDir)) {
            return [];
        }
        $r = $this->git('log', '-n', (string)$n, '--date=iso-strict', '--pretty=format:%h%x09%ad%x09%an%x09%s');
        $out = [];
        foreach (explode("\n", $r['code'] === 0 ? $r['out'] : '') as $l) {
            $p = explode("\t", $l, 4);
            if (count($p) === 4) {
                $out[] = ['hash' => $p[0], 'date' => $p[1], 'author' => $p[2], 'subject' => $p[3]];
            }
        }
        return $out;
    }
}
