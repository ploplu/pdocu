<?php
declare(strict_types=1);

namespace Pdocu\Update;

use Pdocu\Util\AtomicFile;
use Pdocu\Version;

/**
 * Updates the program files of this installation from GitHub.
 *
 *  - zip mode (installation copied/unpacked, no .git folder): downloads the configured branch/tag/release
 *    through the GitHub API — the release package pdocu-x.y.z.zip (program + vendor/, made for shared
 *    hosting without Composer or shell) when the release has one, else the source archive. Writes only
 *    program files (never data/ or the local configuration; vendor/ only from a package), deletes files
 *    the new version no longer has, runs "composer install" when a source update changed composer.lock,
 *    clears the caches. Every update makes a backup of the replaced files (data/update/backups) that
 *    "rollback" restores. Runs from the CLI or — if updater.web is on — from Admin → Update.
 *  - git mode (installation is a git checkout): "git pull --ff-only" instead of the download.
 *
 * State lives in <data>/update: state.json (installed commit + file manifest), check.json (last check).
 */
final class Updater
{
    /** Server configuration that installations often adapt: a locally changed copy is kept, the new one written as *.new */
    public const KEEP_LOCAL = ['public/web.config', 'public/.htaccess', 'config/web.config', 'config/.htaccess',
        'bin/.htaccess', 'data/web.config', 'data/.htaccess', '.htaccess'];
    /** Never written or deleted (local configuration, data, dependencies, VCS) */
    private const NEVER = ['config/config.local.php', 'config/roles.xml', 'config/roles.dev.xml', 'config/sites.xml',
        'config/settings.json', 'config/pdf-layouts.xml', '.maintenance', 'composer.phar'];
    private const NEVER_PREFIX = ['vendor/', 'data/', '.git/', '.github/', '.idea/', 'installer/'];
    /** A maintenance flag older than this is ignored by public/index.php (crashed update) */
    public const MAINTENANCE_TTL = 900;
    private const BACKUP_META = '.pdocu-backup.json';

    /** @var \Closure(string $cmd, string $cwd): array{0:int,1:string} */
    private \Closure $runner;
    /** @var \Closure(string): void */
    private \Closure $log;

    /**
     * @param array{ref?:string,source?:string,web?:bool,composer?:?string,git?:string,keep_backups?:int,cache_dirs?:list<string>} $options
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
            'source' => (string)($u['source'] ?? 'auto'),
            'web' => (bool)($u['web'] ?? false),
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

    /** @return array{mode:string,version:?string,sha:?string,ref:?string,date:?string,message:?string,installed_at:?string} */
    public function installed(): array
    {
        $version = Version::parse((string)@file_get_contents($this->root . '/VERSION'));
        if ($this->isGitCheckout()) {
            [$sha, $branch] = $this->gitHead();
            return ['mode' => 'git', 'version' => $version, 'sha' => $sha, 'ref' => $branch, 'date' => null, 'message' => null,
                'installed_at' => null];
        }
        $s = $this->state();
        return ['mode' => 'zip', 'version' => $version, 'sha' => $s['sha'] ?? null, 'ref' => $s['ref'] ?? null,
            'date' => $s['date'] ?? null, 'message' => $s['message'] ?? null, 'installed_at' => $s['installed_at'] ?? null];
    }

    /** Asks GitHub for the newest version and remembers the answer (Admin → Update shows it). */
    public function check(?string $ref = null): array
    {
        $inst = $this->installed();
        $latest = $this->github->resolve($ref ?? $this->ref());
        try {
            $latest['version'] = Version::parse($this->github->file('VERSION', $latest['sha']));
        } catch (UpdateException) {
            $latest['version'] = null;               // older versions have no VERSION file
        }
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
     * Source: the release package (program + vendor/, no Composer needed) when the release has one and
     * updater.source allows it, otherwise the source archive of the commit (+ composer install if needed).
     * @return array report: mode, source, from, to, up_to_date, dry_run, added, changed, deleted, kept, composer, backup
     */
    public function update(bool $dryRun = false, bool $force = false, bool $skipComposer = false, ?string $ref = null): array
    {
        if ($this->isGitCheckout()) {
            return $this->gitUpdate($dryRun, $skipComposer);
        }
        $lock = $this->lock();
        $archive = null;
        try {
            $state = $this->state();
            $this->removeAside(array_keys((array)($state['files'] ?? [])));   // left over by the last run
            $latest = $this->github->resolve($ref ?? $this->ref());
            $package = $this->choosePackage($latest);
            $report = ['mode' => 'zip', 'source' => $package !== null ? 'package' : 'archive',
                'from' => $state['sha'] ?? null, 'to' => $latest['sha'], 'latest' => $latest,
                'up_to_date' => false, 'dry_run' => $dryRun, 'added' => [], 'changed' => [], 'deleted' => [], 'kept' => [],
                'composer' => false, 'backup' => null];
            if (!$force && ($state['sha'] ?? null) === $latest['sha']) {
                $report['up_to_date'] = true;
                return $report;
            }

            @set_time_limit(600);                    // shared hosting: a few thousand files to compare
            if ($package !== null) {
                ($this->log)(sprintf('Downloading %s (%s, %d KB) …', $package['name'], $latest['ref'], intdiv($package['size'], 1024)));
                $archive = $this->openArchive($this->github->asset($package), true);
            } else {
                ($this->log)(sprintf('Downloading %s %s (%s) …', $this->repo(), $latest['ref'], substr($latest['sha'], 0, 7)));
                $archive = $this->openArchive($this->github->zipball($latest['sha']), false);
            }
            $vendor = $archive['vendor'];
            $latest['version'] = Version::parse($this->entry($archive, 'VERSION') ?? '');
            $report['latest'] = $latest;
            $report['version_from'] = Version::parse((string)@file_get_contents($this->root . '/VERSION'));
            $plan = $this->plan($archive, $state);
            $report = array_merge($report, ['added' => $plan['add'], 'changed' => $plan['change'],
                'deleted' => $plan['delete'], 'kept' => $plan['keep']]);

            // the package brings vendor/ along; the source archive needs Composer when composer.lock changed
            $composer = !$vendor && !$skipComposer && $this->composerNeeded($this->entry($archive, 'composer.lock'));
            $report['composer'] = $composer;
            if ($composer) {
                $this->assertComposer();             // before anything is changed
            }
            if ($dryRun) {
                return $report;
            }

            $report['backup'] = $this->backup($plan, $state, $vendor);
            $this->maintenance(true);
            try {
                foreach (array_merge($plan['add'], $plan['change']) as $rel) {
                    AtomicFile::write($this->root . '/' . $rel, $this->entry($archive, $rel) ?? '');
                }
                foreach ($plan['keep'] as $rel) {
                    AtomicFile::write($this->root . '/' . $rel . '.new', $this->entry($archive, $rel) ?? '');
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
                'repo' => $this->repo(), 'ref' => $latest['ref'], 'version' => $latest['version'],
                'sha' => $latest['sha'], 'date' => $latest['date'], 'source' => $report['source'],
                'message' => $latest['message'], 'installed_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'files' => $plan['hashes'],
            ]);
            $this->pruneBackups();
            return $report;
        } finally {
            if ($archive !== null) {
                $archive['zip']->close();
                @unlink($archive['tmp']);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Release package to install, or null for the source archive (updater.source: auto | package | archive). */
    private function choosePackage(array $latest): ?array
    {
        $source = (string)($this->options['source'] ?? 'auto');
        $package = $latest['package'] ?? null;
        if ($source === 'archive') {
            return null;
        }
        if ($source === 'package' && $package === null) {
            throw new UpdateException("{$latest['ref']} has no release package (pdocu-x.y.z.zip) attached"
                . ($latest['ref'] === 'main' || !preg_match('/^v?\d/', $latest['ref']) ? " — packages exist for releases only (updater.ref = 'release')" : '')
                . ". Attach the package to the GitHub release, or set updater.source to 'auto' to install the source archive "
                . '(needs Composer when the PHP libraries change).');
        }
        return $package;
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

    /**
     * Whether updates may be started from the browser (Admin → Update) and what stands in the way.
     * @return array{enabled:bool,problems:list<string>}
     */
    public function webStatus(): array
    {
        $problems = [];
        if ($this->isGitCheckout()) {
            $problems[] = 'git checkout — update it with "git pull" or "php bin/pdocu.php update" on the server';
        }
        if (!class_exists(\ZipArchive::class)) {
            $problems[] = 'PHP extension zip is missing';
        }
        foreach (['', 'src', 'templates', 'lang', 'public', 'bin', 'config', 'themes', 'resources', 'vendor'] as $d) {
            $p = rtrim($this->root . '/' . $d, '/');
            if (file_exists($p) && !is_writable($p)) {
                $problems[] = 'not writable for the web server: ' . $p;
            }
        }
        return ['enabled' => (bool)($this->options['web'] ?? false), 'problems' => $problems];
    }

    // ---------------------------------------------------------------- archive & plan

    /**
     * Saves the download and indexes its program files (read entry by entry later — a package with
     * vendor/ holds thousands of files, too much to keep in memory on small hosting plans).
     * @return array{zip:\ZipArchive,tmp:string,index:array<string,int>,vendor:bool}
     */
    private function openArchive(string $bytes, bool $package): array
    {
        $tmp = $this->stateDir . '/download-' . bin2hex(random_bytes(4)) . '.zip';
        AtomicFile::write($tmp, $bytes);
        unset($bytes);
        $zip = new \ZipArchive();
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            throw new UpdateException('The downloaded archive cannot be opened.');
        }
        try {
            $prefix = null;
            $all = [];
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
                $all[$rel] = $i;
            }
            $vendor = $package && isset($all['vendor/autoload.php']);
            $index = array_filter($all, fn($rel) => !self::excluded((string)$rel, $vendor), ARRAY_FILTER_USE_KEY);
            ksort($index);
            $archive = ['zip' => $zip, 'tmp' => $tmp, 'index' => $index, 'vendor' => $vendor];
            $composer = json_decode($this->entry($archive, 'composer.json') ?? '', true);
            if (!isset($index['src/App.php'], $index['public/index.php']) || ($composer['name'] ?? '') !== 'pdocu/pdocu') {
                throw new UpdateException('The archive is not a pdocu version — check updater.repo.');
            }
            if ($package && !$vendor) {
                throw new UpdateException('The release package contains no vendor/ folder.');
            }
            return $archive;
        } catch (\Throwable $e) {
            $zip->close();
            @unlink($tmp);
            throw $e;
        }
    }

    private function entry(array $archive, string $rel): ?string
    {
        if (!isset($archive['index'][$rel])) {
            return null;
        }
        $c = $archive['zip']->getFromIndex($archive['index'][$rel]);
        if ($c === false) {
            throw new UpdateException("Cannot read $rel from the archive.");
        }
        return $c;
    }

    /** @return array{add:list<string>,change:list<string>,delete:list<string>,keep:list<string>,hashes:array<string,string>} */
    private function plan(array $archive, array $state): array
    {
        $manifest = (array)($state['files'] ?? []);
        $p = ['add' => [], 'change' => [], 'delete' => [], 'keep' => [], 'hashes' => []];
        foreach (array_keys($archive['index']) as $rel) {
            $new = sha1((string)$this->entry($archive, $rel));
            $p['hashes'][$rel] = $new;
            $path = $this->root . '/' . $rel;
            if (!is_file($path)) {
                $p['add'][] = $rel;
                continue;
            }
            $current = sha1_file($path);
            if ($current === $new) {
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
            if (isset($archive['index'][$rel]) || !self::safeRel($rel) || self::excluded($rel, $archive['vendor'])
                || !is_file($this->root . '/' . $rel)) {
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

    /** $vendor: vendor/ is managed by the updater (installed from a release package). */
    private static function excluded(string $rel, bool $vendor = false): bool
    {
        if ($rel === 'data/web.config' || $rel === 'data/.htaccess' || ($vendor && str_starts_with($rel, 'vendor/'))) {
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

    private function backup(array $plan, array $state, bool $vendor): string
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
            if (!is_readable($this->root . '/' . $rel)) {
                throw new UpdateException("Cannot read $rel for the backup.");
            }
            $zip->addFile($this->root . '/' . $rel, $rel);   // read when the archive is closed (below)
        }
        $zip->addFromString(self::BACKUP_META, json_encode(['created' => gmdate('Y-m-d\TH:i:s\Z'),
            'added' => $plan['add'], 'vendor' => $vendor, 'state' => $state],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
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
        $vendor = !empty($meta['vendor']);          // vendor/ files are in the backup: no Composer needed
        $lockBefore = is_file($this->root . '/composer.lock') ? sha1_file($this->root . '/composer.lock') : '';
        $restored = [];
        $removed = [];
        $failed = [];
        $ranComposer = false;
        $this->maintenance(true);
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $rel = (string)$zip->getNameIndex($i);
                if ($rel === self::BACKUP_META || str_ends_with($rel, '/')) {
                    continue;
                }
                if (!self::safeRel($rel) || self::excluded($rel, $vendor)) {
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
                if (self::safeRel($rel) && !self::excluded($rel, $vendor) && is_file($this->root . '/' . $rel)) {
                    @unlink($this->root . '/' . $rel);
                    $this->removeEmptyDirs(dirname($this->root . '/' . $rel));
                    $removed[] = $rel;
                }
            }
            $state = (array)($meta['state'] ?? []);
            $state === [] ? @unlink($this->stateDir . '/state.json') : $this->saveState($state);

            $lockAfter = is_file($this->root . '/composer.lock') ? sha1_file($this->root . '/composer.lock') : '';
            if ($composer && !$vendor && $lockAfter !== $lockBefore) {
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

    /** @return array{0:?string,1:?string} */
    private function gitHead(): array
    {
        return \Pdocu\Version::gitHead($this->root);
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
        if (!function_exists('proc_open')) {        // often disabled on shared hosting
            return [127, 'proc_open() is disabled on this server — external programs (Composer, git) cannot run'];
        }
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
