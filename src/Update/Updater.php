<?php
declare(strict_types=1);

namespace Pdocu\Update;

use Pdocu\Util\AtomicFile;

/**
 * Updates the program files of this installation from GitHub.
 *
 *  - zip mode (installation copied/unpacked, no .git folder): downloads the archive of the configured
 *    branch/tag/release through the GitHub API, writes only program files (never data/, vendor/ or the
 *    local configuration), deletes files the new version no longer has, runs "composer install" when
 *    composer.lock changed, clears the caches. Every update makes a backup of the replaced files
 *    (data/update/backups) that "rollback" restores.
 *  - git mode (installation is a git checkout): "git pull --ff-only" instead of the download.
 *
 * State lives in <data>/update: state.json (installed commit + file manifest), check.json (last check).
 */
final class Updater
{
    /** Server configuration that installations often adapt: a locally changed copy is kept, the new one written as *.new */
    public const KEEP_LOCAL = ['public/web.config', 'public/.htaccess', 'config/web.config', 'config/.htaccess',
        'bin/.htaccess', 'data/web.config'];
    /** Never written or deleted (local configuration, data, dependencies, VCS) */
    private const NEVER = ['config/config.local.php', 'config/roles.xml', 'config/roles.dev.xml', 'config/sites.xml',
        'config/settings.json', 'config/pdf-layouts.xml', '.maintenance', 'composer.phar'];
    private const NEVER_PREFIX = ['vendor/', 'data/', '.git/', '.github/', '.idea/'];
    /** A maintenance flag older than this is ignored by public/index.php (crashed update) */
    public const MAINTENANCE_TTL = 900;
    private const BACKUP_META = '.pdocu-backup.json';

    /** @var \Closure(string $cmd, string $cwd): array{0:int,1:string} */
    private \Closure $runner;
    /** @var \Closure(string): void */
    private \Closure $log;

    /**
     * @param array{ref?:string,composer?:?string,git?:string,keep_backups?:int,cache_dirs?:list<string>} $options
     */
    public function __construct(
        private readonly string $root,
        private readonly string $stateDir,
        private readonly GitHub $github,
        private readonly array $options = [],
        ?\Closure $runner = null,
        ?\Closure $log = null,
    ) {
        $this->runner = $runner ?? self::defaultRunner(...);
        $this->log = $log ?? static function (string $m): void {};
    }

    public static function fromConfig(string $root, array $config, ?\Closure $log = null): self
    {
        $u = (array)($config['updater'] ?? []);
        $token = (string)($u['token'] ?? '') ?: (string)(getenv('PDOCU_GITHUB_TOKEN') ?: '');
        $data = rtrim((string)$config['data_dir'], '/\\');
        return new self($root, $data . '/update', new GitHub((string)($u['repo'] ?? ''), $token !== '' ? $token : null), [
            'ref' => (string)($u['ref'] ?? 'main'),
            'composer' => isset($u['composer']) ? (string)$u['composer'] : null,
            'git' => (string)($u['git'] ?? 'git'),
            'keep_backups' => (int)($u['keep_backups'] ?? 5),
            'cache_dirs' => [$data . '/cache/twig', $data . '/cache/dompdf'],
        ], null, $log);
    }

    public function repo(): string
    {
        return $this->github->repo();
    }

    public function ref(): string
    {
        return (string)($this->options['ref'] ?? 'main') ?: 'main';
    }

    public function isGitCheckout(): bool
    {
        return file_exists($this->root . '/.git');
    }

    /** @return array{mode:string,sha:?string,ref:?string,date:?string,message:?string,installed_at:?string} */
    public function installed(): array
    {
        if ($this->isGitCheckout()) {
            [$sha, $branch] = $this->gitHead();
            return ['mode' => 'git', 'sha' => $sha, 'ref' => $branch, 'date' => null, 'message' => null, 'installed_at' => null];
        }
        $s = $this->state();
        return ['mode' => 'zip', 'sha' => $s['sha'] ?? null, 'ref' => $s['ref'] ?? null, 'date' => $s['date'] ?? null,
            'message' => $s['message'] ?? null, 'installed_at' => $s['installed_at'] ?? null];
    }

    /** Asks GitHub for the newest version and remembers the answer (Admin → Update shows it). */
    public function check(?string $ref = null): array
    {
        $inst = $this->installed();
        $latest = $this->github->resolve($ref ?? $this->ref());
        $r = ['checked_at' => gmdate('Y-m-d\TH:i:s\Z'), 'repo' => $this->repo(), 'installed' => $inst, 'latest' => $latest,
            'available' => $inst['sha'] !== $latest['sha'], 'ahead' => null, 'commits' => []];
        if ($inst['sha'] !== null && $r['available']) {
            try {
                $cmp = $this->github->compare($inst['sha'], $latest['sha']);
                $r['ahead'] = $cmp['ahead'];
                $r['commits'] = $cmp['commits'];
                $r['available'] = $cmp['ahead'] > 0;     // installed copy may be newer (unpushed commits)
            } catch (UpdateException) {
                // installed commit unknown to GitHub (local build) → treat as "update available"
            }
        }
        AtomicFile::ensureDir($this->stateDir);
        AtomicFile::write($this->stateDir . '/check.json', json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        return $r;
    }

    public function lastCheck(): ?array
    {
        $j = AtomicFile::read($this->stateDir . '/check.json');
        $d = $j !== null ? json_decode($j, true) : null;
        return is_array($d) ? $d : null;
    }

    /**
     * Installs the newest version of the configured ref.
     * @return array report: mode, from, to, up_to_date, dry_run, added, changed, deleted, kept, composer, backup, commits
     */
    public function update(bool $dryRun = false, bool $force = false, bool $skipComposer = false, ?string $ref = null): array
    {
        if ($this->isGitCheckout()) {
            return $this->gitUpdate($dryRun, $skipComposer);
        }
        $lock = $this->lock();
        try {
            $state = $this->state();
            $this->removeAside(array_keys((array)($state['files'] ?? [])));   // left over by the last run
            $latest = $this->github->resolve($ref ?? $this->ref());
            $report = ['mode' => 'zip', 'from' => $state['sha'] ?? null, 'to' => $latest['sha'], 'latest' => $latest,
                'up_to_date' => false, 'dry_run' => $dryRun, 'added' => [], 'changed' => [], 'deleted' => [], 'kept' => [],
                'composer' => false, 'backup' => null];
            if (!$force && ($state['sha'] ?? null) === $latest['sha']) {
                $report['up_to_date'] = true;
                return $report;
            }

            ($this->log)(sprintf('Downloading %s %s (%s) …', $this->repo(), $latest['ref'], substr($latest['sha'], 0, 7)));
            $files = $this->readArchive($this->github->zipball($latest['sha']));
            $plan = $this->plan($files, $state);
            $report = array_merge($report, ['added' => $plan['add'], 'changed' => $plan['change'],
                'deleted' => $plan['delete'], 'kept' => $plan['keep']]);

            $composer = !$skipComposer && $this->composerNeeded($files['composer.lock'] ?? null);
            $report['composer'] = $composer;
            if ($composer) {
                $this->assertComposer();             // before anything is changed
            }
            if ($dryRun) {
                return $report;
            }

            $report['backup'] = $this->backup($plan, $state);
            $this->maintenance(true);
            try {
                foreach (array_merge($plan['add'], $plan['change']) as $rel) {
                    AtomicFile::write($this->root . '/' . $rel, $files[$rel]);
                }
                foreach ($plan['keep'] as $rel) {
                    AtomicFile::write($this->root . '/' . $rel . '.new', $files[$rel]);
                }
                foreach ($plan['delete'] as $rel) {
                    @unlink($this->root . '/' . $rel);
                    $this->removeEmptyDirs(dirname($this->root . '/' . $rel));
                }
                if ($composer) {
                    $this->runComposer();
                }
            } catch (\Throwable $e) {
                ($this->log)('Update failed — restoring the previous version …');
                try {
                    $back = $this->restore($report['backup'], $composer);
                    $note = $back['failed'] === [] ? 'The previous version was restored.'
                        : 'Could not restore: ' . implode(', ', $back['failed']) . " — backup: {$report['backup']}";
                } catch (\Throwable $r) {
                    $note = 'Restoring failed too: ' . $r->getMessage() . " — backup: {$report['backup']}";
                }
                throw new UpdateException($e->getMessage() . "\n" . $note, 0, $e);
            } finally {
                $this->maintenance(false);
            }

            $this->removeAside(array_merge($plan['add'], $plan['change'], $plan['keep']));
            $this->clearCaches();
            $this->saveState([
                'repo' => $this->repo(), 'ref' => $latest['ref'], 'sha' => $latest['sha'], 'date' => $latest['date'],
                'message' => $latest['message'], 'installed_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'files' => array_map('sha1', $files),
            ]);
            $this->pruneBackups();
            return $report;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Restores the files replaced by the last update (zip mode). */
    public function rollback(bool $skipComposer = false): array
    {
        if ($this->isGitCheckout()) {
            throw new UpdateException('This installation is a git checkout — go back with "git reset --hard <commit>" (see git log).');
        }
        $lock = $this->lock();
        try {
            $backups = $this->backups();
            if ($backups === []) {
                throw new UpdateException('There is no backup to restore.');
            }
            $file = $backups[0]['file'];
            $r = $this->restore($file, !$skipComposer);
            @unlink($file);
            $this->clearCaches();
            return $r + ['backup' => $file];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return list<array{file:string,name:string,time:int}> newest first */
    public function backups(): array
    {
        $out = [];
        foreach (glob($this->stateDir . '/backups/*.zip') ?: [] as $f) {
            $out[] = ['file' => str_replace('\\', '/', $f), 'name' => basename($f), 'time' => (int)filemtime($f)];
        }
        usort($out, fn($a, $b) => strcmp($b['name'], $a['name']));
        return $out;
    }

    // ---------------------------------------------------------------- archive & plan

    /** @return array<string,string> relative path → content (program files only) */
    private function readArchive(string $bytes): array
    {
        $tmp = $this->stateDir . '/download-' . bin2hex(random_bytes(4)) . '.zip';
        AtomicFile::write($tmp, $bytes);
        $zip = new \ZipArchive();
        try {
            if ($zip->open($tmp) !== true) {
                throw new UpdateException('The downloaded archive cannot be opened.');
            }
            $prefix = null;
            $files = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string)$zip->getNameIndex($i);
                if ($name === '' || str_ends_with($name, '/')) {
                    continue;
                }
                $slash = strpos($name, '/');
                $top = $slash === false ? '' : substr($name, 0, $slash + 1);
                $prefix ??= $top;
                if ($top === '' || $top !== $prefix) {
                    throw new UpdateException('Unexpected archive layout (one top-level folder expected).');
                }
                $rel = substr($name, strlen($prefix));
                if (!self::safeRel($rel)) {
                    throw new UpdateException("Unsafe path in the archive: $rel");
                }
                if (self::excluded($rel)) {
                    continue;
                }
                $content = $zip->getFromIndex($i);
                if ($content === false) {
                    throw new UpdateException("Cannot read $rel from the archive.");
                }
                $files[$rel] = $content;
            }
            $zip->close();
        } finally {
            @unlink($tmp);
        }
        $composer = json_decode($files['composer.json'] ?? '', true);
        if (!isset($files['src/App.php'], $files['public/index.php']) || ($composer['name'] ?? '') !== 'pdocu/pdocu') {
            throw new UpdateException('The archive is not a pdocu version — check updater.repo.');
        }
        ksort($files);
        return $files;
    }

    /** @return array{add:list<string>,change:list<string>,delete:list<string>,keep:list<string>} */
    private function plan(array $files, array $state): array
    {
        $manifest = (array)($state['files'] ?? []);
        $p = ['add' => [], 'change' => [], 'delete' => [], 'keep' => []];
        foreach ($files as $rel => $content) {
            $path = $this->root . '/' . $rel;
            if (!is_file($path)) {
                $p['add'][] = $rel;
                continue;
            }
            $current = sha1_file($path);
            if ($current === sha1($content)) {
                continue;
            }
            // changed locally (or no manifest yet to tell) → keep the local copy, write the new one beside it
            if (in_array($rel, self::KEEP_LOCAL, true) && ($manifest[$rel] ?? null) !== $current) {
                $p['keep'][] = $rel;
                continue;
            }
            $p['change'][] = $rel;
        }
        foreach ($manifest as $rel => $hash) {
            $rel = (string)$rel;
            if (isset($files[$rel]) || !self::safeRel($rel) || self::excluded($rel) || !is_file($this->root . '/' . $rel)) {
                continue;
            }
            if (in_array($rel, self::KEEP_LOCAL, true) && sha1_file($this->root . '/' . $rel) !== $hash) {
                continue;
            }
            $p['delete'][] = $rel;
        }
        return $p;
    }

    private static function safeRel(string $rel): bool
    {
        if ($rel === '' || preg_match('~[\\\\:\x00-\x1f]|^/|//~', $rel)) {
            return false;
        }
        foreach (explode('/', $rel) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                return false;
            }
        }
        return true;
    }

    private static function excluded(string $rel): bool
    {
        if ($rel === 'data/web.config') {
            return false;
        }
        if (in_array($rel, self::NEVER, true)) {
            return true;
        }
        foreach (self::NEVER_PREFIX as $p) {
            if (str_starts_with($rel, $p)) {
                return true;
            }
        }
        return false;
    }

    // ---------------------------------------------------------------- backup & restore

    private function backup(array $plan, array $state): string
    {
        $dir = $this->stateDir . '/backups';
        AtomicFile::ensureDir($dir);
        // name sorts by time (microseconds: two updates within one second stay in order)
        $file = sprintf('%s/%s%06d-%s.zip', $dir, gmdate('Ymd-His'), (int)(fmod(microtime(true), 1) * 1e6),
            substr((string)($state['sha'] ?? 'unknown'), 0, 7));
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new UpdateException("Cannot create the backup $file");
        }
        foreach (array_merge($plan['change'], $plan['delete']) as $rel) {
            $content = file_get_contents($this->root . '/' . $rel);
            if ($content === false) {
                throw new UpdateException("Cannot read $rel for the backup.");
            }
            $zip->addFromString($rel, $content);
        }
        $zip->addFromString(self::BACKUP_META, json_encode(['created' => gmdate('Y-m-d\TH:i:s\Z'),
            'added' => $plan['add'], 'state' => $state], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        if (!$zip->close()) {
            throw new UpdateException("Cannot write the backup $file");
        }
        return str_replace('\\', '/', $file);
    }

    private function restore(string $file, bool $composer): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($file) !== true) {
            throw new UpdateException("Cannot open the backup $file");
        }
        $meta = json_decode((string)$zip->getFromName(self::BACKUP_META), true);
        if (!is_array($meta)) {
            throw new UpdateException("$file is not a pdocu update backup.");
        }
        $lockBefore = is_file($this->root . '/composer.lock') ? sha1_file($this->root . '/composer.lock') : '';
        $restored = [];
        $removed = [];
        $failed = [];
        $this->maintenance(true);
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $rel = (string)$zip->getNameIndex($i);
                if ($rel === self::BACKUP_META || str_ends_with($rel, '/')) {
                    continue;
                }
                if (!self::safeRel($rel) || self::excluded($rel)) {
                    continue;
                }
                try {
                    AtomicFile::write($this->root . '/' . $rel, (string)$zip->getFromIndex($i));
                    $restored[] = $rel;
                } catch (\RuntimeException) {
                    $failed[] = $rel;            // go on: restore as much as possible
                }
            }
            $zip->close();
            foreach ((array)($meta['added'] ?? []) as $rel) {
                $rel = (string)$rel;
                if (self::safeRel($rel) && !self::excluded($rel) && is_file($this->root . '/' . $rel)) {
                    @unlink($this->root . '/' . $rel);
                    $this->removeEmptyDirs(dirname($this->root . '/' . $rel));
                    $removed[] = $rel;
                }
            }
            $state = (array)($meta['state'] ?? []);
            $state === [] ? @unlink($this->stateDir . '/state.json') : $this->saveState($state);

            $lockAfter = is_file($this->root . '/composer.lock') ? sha1_file($this->root . '/composer.lock') : '';
            $ranComposer = false;
            if ($composer && $lockAfter !== $lockBefore) {
                try {
                    $this->runComposer();
                    $ranComposer = true;
                } catch (UpdateException $e) {
                    ($this->log)($e->getMessage());
                }
            }
        } finally {
            $this->maintenance(false);
        }
        $this->removeAside($restored);
        return ['restored' => $restored, 'removed' => $removed, 'failed' => $failed, 'sha' => $state['sha'] ?? null,
            'composer' => $ranComposer];
    }

    private function pruneBackups(): void
    {
        $keep = max(1, (int)($this->options['keep_backups'] ?? 5));
        foreach (array_slice($this->backups(), $keep) as $b) {
            @unlink($b['file']);
        }
    }

    // ---------------------------------------------------------------- git mode

    private function gitUpdate(bool $dryRun, bool $skipComposer): array
    {
        $git = (string)($this->options['git'] ?? 'git') ?: 'git';
        [$before] = $this->gitHead();
        $report = ['mode' => 'git', 'from' => $before, 'to' => $before, 'up_to_date' => false, 'dry_run' => $dryRun,
            'commits' => [], 'composer' => false];
        $this->must("$git fetch --quiet", 'git fetch');
        [, $log] = $this->must("$git log --format=\"%h %s\" HEAD..@{upstream}", 'git log');
        $report['commits'] = array_values(array_filter(array_map('trim', explode("\n", $log))));
        if ($report['commits'] === []) {
            $report['up_to_date'] = true;
            return $report;
        }
        if ($dryRun) {
            return $report;
        }
        $lockBefore = is_file($this->root . '/composer.lock') ? sha1_file($this->root . '/composer.lock') : '';
        $this->must("$git pull --ff-only --quiet", 'git pull');
        [$report['to']] = $this->gitHead();
        $lockAfter = is_file($this->root . '/composer.lock') ? sha1_file($this->root . '/composer.lock') : '';
        if (!$skipComposer && ($lockAfter !== $lockBefore || !is_file($this->root . '/vendor/autoload.php'))) {
            $report['composer'] = true;
            $this->runComposer();
        }
        $this->clearCaches();
        return $report;
    }

    /** @return array{0:?string,1:?string} commit SHA and branch of the checkout, read without running git */
    private function gitHead(): array
    {
        $dir = $this->root . '/.git';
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

    // ---------------------------------------------------------------- composer, caches, helpers

    private function composerNeeded(?string $newLock): bool
    {
        if (!is_file($this->root . '/vendor/autoload.php')) {
            return true;
        }
        $current = is_file($this->root . '/composer.lock') ? sha1_file($this->root . '/composer.lock') : '';
        return $newLock !== null && sha1($newLock) !== $current;
    }

    private function composerCommand(): string
    {
        $c = (string)($this->options['composer'] ?? '');
        if ($c !== '') {
            return $c;
        }
        if (is_file($this->root . '/composer.phar')) {
            return escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->root . '/composer.phar');
        }
        return 'composer';
    }

    private function assertComposer(): void
    {
        $cmd = $this->composerCommand();
        [$code] = ($this->runner)($cmd . ' --version', $this->root);
        if ($code !== 0) {
            throw new UpdateException("The new version needs other PHP libraries (composer.lock changed), but \"$cmd\" does not run.\n"
                . 'Install Composer, put composer.phar into the installation folder or set updater.composer — '
                . 'or update with --skip-composer and run "composer install --no-dev" yourself afterwards.');
        }
    }

    private function runComposer(): void
    {
        ($this->log)('Running composer install …');
        $this->must($this->composerCommand() . ' install --no-dev --no-interaction --no-progress --optimize-autoloader', 'composer install');
    }

    /** @return array{0:int,1:string} */
    private function must(string $cmd, string $what): array
    {
        $r = ($this->runner)($cmd, $this->root);
        if ($r[0] !== 0) {
            throw new UpdateException("$what failed (exit {$r[0]}):\n" . trim($r[1]));
        }
        return $r;
    }

    private function clearCaches(): void
    {
        foreach ((array)($this->options['cache_dirs'] ?? []) as $d) {
            AtomicFile::removeTree((string)$d);
        }
    }

    /** Flag file read by public/index.php: answers 503 "updating" while files are replaced. */
    private function maintenance(bool $on): void
    {
        $f = $this->root . '/.maintenance';
        $on ? @file_put_contents($f, gmdate('c')) : @unlink($f);
    }

    private function state(): array
    {
        $j = AtomicFile::read($this->stateDir . '/state.json');
        $d = $j !== null ? json_decode($j, true) : null;
        return is_array($d) ? $d : [];
    }

    private function saveState(array $state): void
    {
        AtomicFile::write($this->stateDir . '/state.json', json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** @return resource */
    private function lock()
    {
        AtomicFile::ensureDir($this->stateDir);
        $h = fopen($this->stateDir . '/update.lock', 'c');
        if ($h === false || !flock($h, LOCK_EX | LOCK_NB)) {
            throw new UpdateException('Another update is running.');
        }
        return $h;
    }

    /** @param list<string> $rels */
    private function removeAside(array $rels): void
    {
        foreach ($rels as $rel) {
            if (self::safeRel((string)$rel)) {
                AtomicFile::removeAside($this->root . '/' . $rel);
            }
        }
    }

    private function removeEmptyDirs(string $dir): void
    {
        $root = rtrim($this->root, '/');
        while (strlen($dir) > strlen($root) && str_starts_with($dir, $root . '/') && is_dir($dir)
            && count(scandir($dir) ?: []) === 2) {
            @rmdir($dir);
            $dir = dirname($dir);
        }
    }

    /** @return array{0:int,1:string} */
    private static function defaultRunner(string $cmd, string $cwd): array
    {
        $p = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd);
        if (!is_resource($p)) {
            return [127, "cannot run: $cmd"];
        }
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [proc_close($p), $out];
    }
}
