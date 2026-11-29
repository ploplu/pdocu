<?php
declare(strict_types=1);

namespace Pdocu\Update;

use Pdocu\Util\AtomicFile;
use Pdocu\Version;

/**
 * Builds the release package pdocu-<version>.zip: the program files of a git ref plus vendor/
 * (composer install --no-dev), in one top-level folder. It is attached to the GitHub release
 * and lets installations without Composer or shell access (shared hosting) install and update.
 */
final class PackageBuilder
{
    /** Left out of the package: development files */
    private const SKIP = ['tests/', 'phpunit.xml', '.github/', 'docs/screenshots/', '.gitattributes', '.gitignore'];

    /** @var \Closure(string $cmd, string $cwd): array{0:int,1:string} */
    private \Closure $runner;
    /** @var \Closure(string): void */
    private \Closure $log;

    public function __construct(
        private readonly string $root,
        private readonly string $composer = 'composer',
        private readonly string $git = 'git',
        ?\Closure $runner = null,
        ?\Closure $log = null,
    ) {
        $this->runner = $runner ?? static function (string $cmd, string $cwd): array {
            $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd);
            if (!is_resource($p)) {
                return [127, "cannot run: $cmd"];
            }
            fclose($pipes[0]);
            $out = (string)stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            return [proc_close($p), $out];
        };
        $this->log = $log ?? static function (string $m): void {};
    }

    /** @return array{file:string,version:string,sha256:string,files:int,size:int} */
    public function build(string $outDir, string $ref = 'HEAD'): array
    {
        if (!file_exists($this->root . '/.git')) {
            throw new UpdateException('release:package needs a git checkout of pdocu.');
        }
        if (!preg_match('#^[\w./^~-]+$#', $ref)) {
            throw new UpdateException("Invalid ref: $ref");
        }
        [, $v] = $this->must($this->git . ' show ' . escapeshellarg($ref . ':VERSION'), 'git show VERSION');
        $version = Version::parse($v) ?? throw new UpdateException("$ref has no valid VERSION file.");
        $name = 'pdocu-' . $version;

        $tmp = str_replace('\\', '/', sys_get_temp_dir()) . '/pdocu-package-' . bin2hex(random_bytes(4));
        $dir = $tmp . '/' . $name;
        AtomicFile::ensureDir($dir);
        try {
            ($this->log)("Exporting $ref …");
            $src = $tmp . '/source.zip';
            $this->must($this->git . ' archive --format=zip -o ' . escapeshellarg($src) . ' ' . escapeshellarg($ref), 'git archive');
            $zip = new \ZipArchive();
            if ($zip->open($src) !== true || !$zip->extractTo($dir)) {
                throw new UpdateException('Cannot unpack the git archive.');
            }
            $zip->close();
            foreach (self::SKIP as $s) {
                $p = $dir . '/' . rtrim($s, '/');
                is_dir($p) ? AtomicFile::removeTree($p) : @unlink($p);
            }

            ($this->log)('composer install --no-dev …');
            $this->must($this->composer . ' install --no-dev --optimize-autoloader --no-interaction --no-progress --no-scripts',
                'composer install', $dir);
            if (!is_file($dir . '/vendor/autoload.php')) {
                throw new UpdateException('composer install produced no vendor/autoload.php');
            }
            // installed inside the web space (shared hosting): libraries are never served directly
            file_put_contents($dir . '/vendor/.htaccess', "# Never served by the web server (pdocu serves only public/).\nRequire all denied\n");
            // the one-file installer is published separately; it has no place in an installation
            @unlink($dir . '/installer/pdocu-install.php');
            @rmdir($dir . '/installer');

            AtomicFile::ensureDir($outDir);
            $file = rtrim(str_replace('\\', '/', $outDir), '/') . '/' . $name . '.zip';
            ($this->log)("Writing $file …");
            $count = $this->zipDir($dir, $name, $file);
            return ['file' => $file, 'version' => $version, 'sha256' => hash_file('sha256', $file),
                'files' => $count, 'size' => (int)filesize($file)];
        } finally {
            AtomicFile::removeTree($tmp);
        }
    }

    private function zipDir(string $dir, string $prefix, string $file): int
    {
        @unlink($file);
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new UpdateException("Cannot create $file");
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        $files = [];
        foreach ($it as $f) {
            if ($f->isFile()) {
                $files[] = str_replace('\\', '/', $f->getPathname());
            }
        }
        sort($files);                                 // stable order → reproducible listing
        $base = strlen(str_replace('\\', '/', $dir)) + 1;
        foreach ($files as $path) {
            $zip->addFile($path, $prefix . '/' . substr($path, $base));
        }
        if (!$zip->close()) {
            throw new UpdateException("Cannot write $file");
        }
        return count($files);
    }

    /** @return array{0:int,1:string} */
    private function must(string $cmd, string $what, ?string $cwd = null): array
    {
        $r = ($this->runner)($cmd, $cwd ?? $this->root);
        if ($r[0] !== 0) {
            throw new UpdateException("$what failed (exit {$r[0]}):\n" . trim($r[1]));
        }
        return $r;
    }
}
