<?php
declare(strict_types=1);

namespace Pdocu\Ops;

use Pdocu\Util\AtomicFile;
use ZipArchive;

/**
 * Backups of everything an installation needs to be restored: the data folder (all sites:
 * pages, history, review queue, recycle bin, accounts, MFA, audit log …) and the configuration
 * files (sites.xml, roles.xml, settings, sign-in & security, PDF layouts, secret.key,
 * config.local.php). Stored as ZIP files in data/backups/.
 *
 * Created on demand (Admin → Backups, `bin/pdocu.php backup:create`) or on a schedule
 * (daily / weekly, run after a request when due — or by cron / Task Scheduler).
 */
final class Backup
{
    /** data sub folders that are never backed up (re-creatable or the backups themselves) */
    private const SKIP_DATA = ['backups', 'cache', 'update', 'tmp', 'sessions'];
    private const NAME = '/^pdocu-backup-\d{8}-\d{6}(-[a-z-]+)?\.zip$/';

    private readonly string $data;

    public function __construct(private readonly string $root, private readonly array $config)
    {
        $this->data = rtrim(str_replace('\\', '/', (string)$config['data_dir']), '/');
    }

    public function dir(): string
    {
        return $this->data . '/backups';
    }

    /** Configuration files: key → path. */
    public function configFiles(): array
    {
        $c = $this->config;
        $files = [
            'roles' => $c['roles_file'] ?? $this->root . '/config/roles.xml',
            'sites' => $c['sites_file'] ?? $this->root . '/config/sites.xml',
            'settings' => $c['settings_file'] ?? $this->root . '/config/settings.json',
            'security' => $c['security_file'] ?? $this->root . '/config/security.json',
            'pdf_layouts' => $c['pdf_layouts_file'] ?? $this->root . '/config/pdf-layouts.xml',
            'secret_key' => $c['secret_key_file'] ?? $this->root . '/config/secret.key',
            'config_local' => $this->root . '/config/config.local.php',
        ];
        return array_map(static fn($p) => str_replace('\\', '/', (string)$p), $files);
    }

    /** @return array{file:string,size:int} */
    public function create(string $kind = 'manual'): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new \RuntimeException('The PHP zip extension is missing.');
        }
        @set_time_limit(0);
        AtomicFile::ensureDir($this->dir());
        AtomicFile::write($this->dir() . '/.htaccess', "Require all denied\n");
        $name = 'pdocu-backup-' . date('Ymd-His') . ($kind !== 'manual' ? '-' . $kind : '') . '.zip';
        $tmp = $this->dir() . '/.' . $name . '.part';
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot create ' . $tmp);
        }
        $manifest = ['version' => \Pdocu\Version::number(), 'created' => gmdate('c'), 'config' => []];
        foreach ($this->configFiles() as $key => $path) {
            if (is_file($path)) {
                $zip->addFile($path, 'config/' . $key);
                $manifest['config'][$key] = basename($path);
            }
        }
        $this->addTree($zip, $this->data, 'data', 0);
        $zip->addFromString('manifest.json', (string)json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        if (!$zip->close()) {
            @unlink($tmp);
            throw new \RuntimeException('Writing the backup failed');
        }
        $final = $this->dir() . '/' . $name;
        rename($tmp, $final);
        return ['file' => $name, 'size' => (int)filesize($final)];
    }

    private function addTree(ZipArchive $zip, string $dir, string $prefix, int $depth): void
    {
        foreach (scandir($dir) ?: [] as $e) {
            if ($e === '.' || $e === '..' || ($depth === 0 && in_array($e, self::SKIP_DATA, true))) {
                continue;
            }
            $full = $dir . '/' . $e;
            if (is_link($full)) {
                continue;
            }
            if (is_dir($full)) {
                // locks and the cache of each site are not worth keeping
                if ($e === 'locks' || $e === 'cache') {
                    continue;
                }
                $zip->addEmptyDir($prefix . '/' . $e);
                $this->addTree($zip, $full, $prefix . '/' . $e, $depth + 1);
            } elseif (is_file($full) && !str_ends_with($e, '.part')) {
                $zip->addFile($full, $prefix . '/' . $e);
            }
        }
    }

    /** @return list<array{file:string,size:int,at:int}> newest first */
    public function all(): array
    {
        $out = [];
        foreach (glob($this->dir() . '/pdocu-backup-*.zip') ?: [] as $f) {
            if (preg_match(self::NAME, basename($f))) {
                $out[] = ['file' => basename($f), 'size' => (int)filesize($f), 'at' => (int)filemtime($f)];
            }
        }
        usort($out, static fn($a, $b) => strcmp($b['file'], $a['file']));
        return $out;
    }

    public function path(string $name): ?string
    {
        return preg_match(self::NAME, $name) && is_file($this->dir() . '/' . $name) ? $this->dir() . '/' . $name : null;
    }

    public function delete(string $name): void
    {
        if (($p = $this->path($name)) !== null) {
            @unlink($p);
        }
    }

    /** Keeps the newest $keep automatic backups (manual ones are never removed automatically). */
    public function prune(int $keep): int
    {
        $n = 0;
        $auto = array_values(array_filter($this->all(), static fn($b) => str_ends_with($b['file'], '-auto.zip')));
        foreach (array_slice($auto, max(1, $keep)) as $b) {
            $this->delete($b['file']);
            $n++;
        }
        return $n;
    }

    /** Takes over an uploaded ZIP as a backup file (after checking it is one). */
    public function import(string $tmpFile): string
    {
        $zip = new ZipArchive();
        if ($zip->open($tmpFile) !== true || $zip->locateName('manifest.json') === false) {
            throw new \RuntimeException('not_a_backup');
        }
        $zip->close();
        AtomicFile::ensureDir($this->dir());
        $name = 'pdocu-backup-' . date('Ymd-His') . '-uploaded.zip';
        if (!@rename($tmpFile, $this->dir() . '/' . $name) && !@copy($tmpFile, $this->dir() . '/' . $name)) {
            throw new \RuntimeException('Cannot store the upload');
        }
        return $name;
    }

    /**
     * Restores a backup: a safety backup of the current state is made first, then the data
     * folder (except backups/ and update/) and the configuration files are replaced.
     * @return string name of the safety backup
     */
    public function restore(string $name): string
    {
        $path = $this->path($name);
        if ($path === null) {
            throw new \RuntimeException('not_found');
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true || $zip->locateName('manifest.json') === false) {
            throw new \RuntimeException('not_a_backup');
        }
        // every entry must stay inside data/ or be a known config file
        $known = $this->configFiles();
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $n = (string)$zip->getNameIndex($i);
            if ($n === 'manifest.json' || (str_starts_with($n, 'config/') && isset($known[substr($n, 7)]))) {
                continue;
            }
            if (!str_starts_with($n, 'data/') || str_contains($n, '..') || str_contains($n, '\\') || str_contains($n, ':')) {
                $zip->close();
                throw new \RuntimeException('unsafe_entry: ' . $n);
            }
        }
        @set_time_limit(0);
        $safety = $this->create('before-restore');

        // clear the current data (keep backups / update / cache)
        foreach (scandir($this->data) ?: [] as $e) {
            if ($e === '.' || $e === '..' || in_array($e, self::SKIP_DATA, true)) {
                continue;
            }
            $full = $this->data . '/' . $e;
            is_dir($full) ? AtomicFile::removeTree($full) : @unlink($full);
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $n = (string)$zip->getNameIndex($i);
            if (str_starts_with($n, 'data/')) {
                $rel = substr($n, 5);
                if ($rel === '' || str_ends_with($n, '/')) {
                    AtomicFile::ensureDir($this->data . '/' . rtrim($rel, '/'));
                    continue;
                }
                $target = $this->data . '/' . $rel;
                AtomicFile::ensureDir(dirname($target));
                file_put_contents($target, (string)$zip->getFromIndex($i));
            } elseif (str_starts_with($n, 'config/') && isset($known[substr($n, 7)])) {
                AtomicFile::ensureDir(dirname($known[substr($n, 7)]));
                file_put_contents($known[substr($n, 7)], (string)$zip->getFromIndex($i));
            }
        }
        $zip->close();
        // compiled templates and caches belong to the old state
        AtomicFile::removeTree($this->data . '/cache');
        return $safety['file'];
    }

    // --- schedule -------------------------------------------------------------------

    /** @return array{interval:string,keep:int,last:int,last_file:string,last_error:string} */
    public function schedule(): array
    {
        $j = json_decode((string)AtomicFile::read($this->dir() . '/schedule.json'), true);
        $j = is_array($j) ? $j : [];
        return [
            'interval' => in_array($j['interval'] ?? '', ['daily', 'weekly'], true) ? $j['interval'] : 'off',
            'keep' => max(1, min(100, (int)($j['keep'] ?? 7))),
            'last' => (int)($j['last'] ?? 0),
            'last_file' => (string)($j['last_file'] ?? ''),
            'last_error' => (string)($j['last_error'] ?? ''),
        ];
    }

    public function saveSchedule(string $interval, int $keep): void
    {
        $s = $this->schedule();
        $s['interval'] = in_array($interval, ['daily', 'weekly'], true) ? $interval : 'off';
        $s['keep'] = max(1, min(100, $keep));
        AtomicFile::ensureDir($this->dir());
        AtomicFile::write($this->dir() . '/schedule.json', (string)json_encode($s, JSON_PRETTY_PRINT));
    }

    public function isDue(?int $now = null): bool
    {
        $s = $this->schedule();
        if ($s['interval'] === 'off') {
            return false;
        }
        $every = $s['interval'] === 'weekly' ? 7 * 86400 : 86400;
        return ($now ?? time()) - $s['last'] >= $every - 600;
    }

    /** Runs the scheduled backup when due (only one process at a time). */
    public function runIfDue(): ?string
    {
        if (!$this->isDue()) {
            return null;
        }
        AtomicFile::ensureDir($this->dir());
        $lock = @fopen($this->dir() . '/.schedule.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return null;
        }
        try {
            if (!$this->isDue()) {
                return null;
            }
            $s = $this->schedule();
            try {
                $b = $this->create('auto');
                $s['last_file'] = $b['file'];
                $s['last_error'] = '';
                $this->prune($s['keep']);
            } catch (\Throwable $e) {
                $s['last_error'] = $e->getMessage();
            }
            $s['last'] = time();
            AtomicFile::write($this->dir() . '/schedule.json', (string)json_encode($s, JSON_PRETTY_PRINT));
            return $s['last_file'];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
