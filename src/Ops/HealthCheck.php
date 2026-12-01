<?php
declare(strict_types=1);

namespace Pdocu\Ops;

/**
 * Checks for monitoring (GET /health): data folder writable, free disk space, PHP extensions,
 * configuration readable, scheduled backups running. Status: ok | warn | fail.
 */
final class HealthCheck
{
    public function __construct(
        private readonly string $root,
        private readonly array $config,
        private readonly ?Backup $backup = null,
    ) {
    }

    /** @return array{status:string,checks:list<array{name:string,status:string,detail:string}>} */
    public function run(): array
    {
        $checks = [];
        $data = rtrim(str_replace('\\', '/', (string)($this->config['data_dir'] ?? '')), '/');

        // data folder writable
        $probe = $data . '/.health-' . bin2hex(random_bytes(4));
        $ok = $data !== '' && is_dir($data) && @file_put_contents($probe, 'ok') === 2;
        @unlink($probe);
        $checks[] = ['name' => 'data_dir', 'status' => $ok ? 'ok' : 'fail', 'detail' => $ok ? 'writable' : 'not writable: ' . $data];

        // free disk space
        $free = $data !== '' && is_dir($data) ? @disk_free_space($data) : false;
        $total = $data !== '' && is_dir($data) ? @disk_total_space($data) : false;
        if ($free === false) {
            $checks[] = ['name' => 'disk', 'status' => 'warn', 'detail' => 'free space unknown'];
        } else {
            $pct = $total ? $free / $total * 100 : 100;
            $status = $free < 100 * 1024 * 1024 ? 'fail' : ($free < 1024 * 1024 * 1024 || $pct < 5 ? 'warn' : 'ok');
            $checks[] = ['name' => 'disk', 'status' => $status, 'detail' => sprintf('%.1f GB free (%.0f%%)', $free / 1024 ** 3, $pct)];
        }

        // PHP
        $missing = array_values(array_filter(['mbstring', 'dom', 'simplexml', 'fileinfo', 'json'], static fn($e) => !extension_loaded($e)));
        $optional = array_values(array_filter(['zip', 'gd', 'openssl'], static fn($e) => !extension_loaded($e)));
        $checks[] = ['name' => 'php', 'status' => $missing !== [] ? 'fail' : ($optional !== [] ? 'warn' : 'ok'),
            'detail' => 'PHP ' . PHP_VERSION . ($missing !== [] ? '; missing: ' . implode(', ', $missing) : '')
                . ($optional !== [] ? '; optional missing: ' . implode(', ', $optional) : '')];

        // configuration
        $sitesFile = (string)($this->config['sites_file'] ?? $this->root . '/config/sites.xml');
        $rolesFile = (string)($this->config['roles_file'] ?? $this->root . '/config/roles.xml');
        $conf = (!is_file($sitesFile) || is_readable($sitesFile)) && (!is_file($rolesFile) || is_readable($rolesFile));
        $checks[] = ['name' => 'config', 'status' => $conf ? 'ok' : 'fail', 'detail' => $conf ? 'readable' : 'sites.xml / roles.xml not readable'];

        // scheduled backups
        if ($this->backup !== null) {
            $s = $this->backup->schedule();
            if (($s['interval'] ?? 'off') === 'off') {
                $checks[] = ['name' => 'backup', 'status' => 'ok', 'detail' => 'no schedule'];
            } else {
                $days = $s['interval'] === 'weekly' ? 7 : 1;
                $last = (int)($s['last'] ?? 0);
                $late = $last > 0 && time() - $last > 2 * $days * 86400 + 3600;
                $error = (string)($s['last_error'] ?? '');
                $checks[] = ['name' => 'backup', 'status' => $error !== '' || $late ? 'warn' : 'ok',
                    'detail' => ($last > 0 ? 'last ' . gmdate('Y-m-d H:i', $last) . ' UTC' : 'not run yet') . ($error !== '' ? '; error: ' . $error : '')
                        . ($late ? '; overdue (cron?)' : '')];
            }
        }

        $status = 'ok';
        foreach ($checks as $c) {
            if ($c['status'] === 'fail') {
                $status = 'fail';
                break;
            }
            if ($c['status'] === 'warn') {
                $status = 'warn';
            }
        }
        return ['status' => $status, 'checks' => $checks];
    }
}
