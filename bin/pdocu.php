<?php
declare(strict_types=1);

/*
 * pdocu command line tool — manage local accounts (e.g. to create the first admin) and import content.
 *
 *   php bin/pdocu.php user:list
 *   php bin/pdocu.php user:add <username> [--superadmin] [--name="Display Name"] [--generate]
 *   php bin/pdocu.php user:passwd <username> [--generate]
 *   php bin/pdocu.php user:superadmin <username> [--off] | roles:migrate
 *   php bin/pdocu.php user:disable <username> | user:enable <username>
 *   php bin/pdocu.php user:delete <username>
 *   php bin/pdocu.php user:unlock            (clears all sign-in lockouts)
 *   php bin/pdocu.php mfa:list | mfa:reset <account>   (two-step verification; account = local:<name> or ad:<name>)
 *   php bin/pdocu.php import:file <file|folder> | import:confluence <zip|dir> | import:dokuwiki <zip|dir>
 *                     [--site=<id>] [--into=folder] [--overwrite] [--dry-run] [--author=name]
 *   php bin/pdocu.php backup:create [--keep=N] | backup:list | backup:restore <file>
 *   php bin/pdocu.php git:sync [--site=<id>]   (Git mirror of sites, for cron)
 *   php bin/pdocu.php trash:purge [--days=90]  (empties old items from the recycle bins)
 *   php bin/pdocu.php version:create --site=<id> --slug=2.1 [--label=…] | version:list [--site=<id>] | version:delete --site=<id> --slug=…
 *   php bin/pdocu.php history:prune [--site=<id>] [--keep=N] [--days=N] [--dry-run]
 *   php bin/pdocu.php export:static --site=<id> --out=<dir> [--role=public] [--drafts]
 *   php bin/pdocu.php cache:clear            (after an update)
 *   php bin/pdocu.php check                  (PHP, extensions, write access)
 *   php bin/pdocu.php update:check | update [--dry-run] [--ref=…] [--force] [--skip-composer] | update:rollback
 *   php bin/pdocu.php import:typemill <typemill-dir> --site=<id> [--title=…] [--host=…] [--into=folder]
 *                     [--base-url=https://old.example.com] [--overwrite] [--users] [--no-attachments] [--dry-run]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = str_replace('\\', '/', dirname(__DIR__));   // forward slashes on Windows too
require $root . '/vendor/autoload.php';

use Pdocu\Auth\LocalUser;
use Pdocu\Auth\LocalUserStore;
use Pdocu\Auth\Role;

$config = Pdocu\App::loadConfig($root);
$data = rtrim((string)$config['data_dir'], '/\\');
$store = new LocalUserStore($data . '/auth/users.json', (array)($config['local_users'] ?? []));

$args = array_slice($argv, 1);
$cmd = array_shift($args) ?? 'help';
$opts = [];
$pos = [];
foreach ($args as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) {
        $opts[$m[1]] = $m[2] ?? true;
    } else {
        $pos[] = $a;
    }
}

function fail(string $msg): never
{
    fwrite(STDERR, "error: $msg\n");
    exit(1);
}

function askPassword(LocalUserStore $store, string $user): string
{
    for ($try = 0; $try < 3; $try++) {
        fwrite(STDOUT, 'Password: ');
        $hide = DIRECTORY_SEPARATOR === '/' && @shell_exec('stty -echo 2>/dev/null') !== null;
        $pw = rtrim((string)fgets(STDIN), "\r\n");
        if ($hide) {
            @shell_exec('stty echo 2>/dev/null');
            fwrite(STDOUT, "\n");
        }
        fwrite(STDOUT, 'Repeat:   ');
        $hide && @shell_exec('stty -echo 2>/dev/null');
        $pw2 = rtrim((string)fgets(STDIN), "\r\n");
        if ($hide) {
            @shell_exec('stty echo 2>/dev/null');
            fwrite(STDOUT, "\n");
        }
        if ($pw !== $pw2) {
            fwrite(STDERR, "Passwords do not match.\n");
            continue;
        }
        $errors = $store->checkPolicy($pw, $user);
        if ($errors === []) {
            return $pw;
        }
        fwrite(STDERR, 'Password rejected: ' . implode(', ', $errors) . "\n");
    }
    fail('no valid password given');
}

function requireUser(LocalUserStore $store, ?string $name): LocalUser
{
    $u = $name !== null ? $store->get($name) : null;
    if ($u === null) {
        fail('unknown user');
    }
    return $u;
}

switch ($cmd) {
    case 'user:list':
        foreach ($store->all() as $u) {
            printf("%-24s %-8s %-9s %s\n", $u->username, $u->role, $u->active ? 'active' : 'disabled', $u->label());
        }
        break;

    case 'user:add':
        $name = LocalUserStore::normalizeName($pos[0] ?? '');
        if (!LocalUserStore::validName($name)) {
            fail('invalid user name (2-64 chars: a-z 0-9 . _ -)');
        }
        if ($store->get($name) !== null) {
            fail('user exists');
        }
        $u = new LocalUser($name);
        // roles are set per site (Admin → Roles & access); only superadmin is installation-wide
        if (isset($opts['role']) && !in_array($opts['role'], [Role::SUPERADMIN, Role::ADMIN], true)) {
            fail('--role is gone: roles are set per site (Admin → Roles & access). Use --superadmin for a superadmin.');
        }
        $role = !empty($opts['superadmin']) || isset($opts['role']) ? Role::SUPERADMIN : '';
        $u->role = $role;
        $u->displayName = is_string($opts['name'] ?? null) ? $opts['name'] : '';
        $u->created = gmdate('Y-m-d\TH:i:s\Z');
        if (!empty($opts['generate'])) {
            $pw = LocalUserStore::generatePassword();
            $u->mustChange = true;
            echo "Generated password: $pw\n";
        } else {
            $pw = askPassword($store, $name);
        }
        $store->setPassword($u, $pw);
        $store->save($u);
        echo "User '$name' created with role $role.\n";
        break;

    case 'user:passwd':
        $u = requireUser($store, $pos[0] ?? null);
        if (!empty($opts['generate'])) {
            $pw = LocalUserStore::generatePassword();
            $u->mustChange = true;
            echo "Generated password: $pw\n";
        } else {
            $pw = askPassword($store, $u->username);
            $u->mustChange = false;
        }
        $store->setPassword($u, $pw);
        $store->save($u);
        echo "Password changed; existing sessions of '{$u->username}' are signed out.\n";
        break;

    case 'user:disable':
    case 'user:enable':
        $u = requireUser($store, $pos[0] ?? null);
        $u->active = $cmd === 'user:enable';
        $store->save($u);
        echo "User '{$u->username}' " . ($u->active ? 'enabled' : 'disabled') . ".\n";
        break;

    case 'user:delete':
        $u = requireUser($store, $pos[0] ?? null);
        $store->delete($u->username);
        (new Pdocu\Auth\UserPreferences($data . '/auth/preferences.json'))->forgetLocal($u->username);
        echo "User '{$u->username}' deleted.\n";
        break;

    case 'user:unlock':
        @unlink($data . '/auth/throttle.json');
        echo "All sign-in lockouts cleared.\n";
        break;

    case 'mfa:list':
    case 'mfa:reset':
        $mfa = new Pdocu\Auth\MfaStore($data . '/auth/mfa.json', Pdocu\App::secrets($root, $config));
        if ($cmd === 'mfa:list') {
            foreach ($mfa->all() as $k => $e) {
                printf("%-30s since %s, last used %s, %d recovery codes
", $k, $e['created'], $e['last_used'], $e['recovery_left']);
            }
            break;
        }
        $key = (string)($pos[0] ?? '');
        if (!str_contains($key, ':')) {
            $key = 'local:' . strtolower($key);      // plain user name = local account
        }
        if (!$mfa->isEnrolled($key)) {
            fwrite(STDERR, "No two-step verification for '$key' (see mfa:list).\n");
            exit(1);
        }
        $mfa->remove($key);
        echo "Two-step verification of '$key' reset.\n";
        break;

    case 'user:superadmin':
        // locked out of the admin pages? make a local account superadmin again (--off: roles per site)
        $u = requireUser($store, $pos[0] ?? null);
        $u->role = !empty($opts['off']) ? '' : Role::SUPERADMIN;
        $store->save($u);
        echo "User '{$u->username}' is " . ($u->role !== '' ? 'a superadmin' : 'no longer a superadmin (roles per site)') . ".\n";
        break;

    case 'roles:migrate':
        // older installation-wide reader / editor mappings → the role mapping of every site
        $registry = new Pdocu\Site\SiteRegistry((string)($config['sites_file'] ?? $root . '/config/sites.xml'));
        $r = Pdocu\Auth\RoleMigration::moveToSites((string)$config['roles_file'], $registry, $store);
        printf("Moved %d user, %d group and %d local account mapping(s) into %d site(s).\n", $r['users'], $r['groups'], $r['local'], $r['sites']);
        break;

    case 'import:typemill':
        $src = Pdocu\Util\Paths::norm($pos[0] ?? '');
        if ($src === '' || !is_dir($src . '/content')) {
            fail('give the Typemill folder (the one containing content/, media/, settings/)');
        }
        $siteId = strtolower((string)($opts['site'] ?? ''));
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,49}$/', $siteId)) {
            fail('--site=<id> is required (a-z 0-9 _ -)');
        }
        $dry = !empty($opts['dry-run']);
        $tmSettings = Pdocu\Import\TypemillImporter::settings($src);
        $registry = new Pdocu\Site\SiteRegistry((string)($config['sites_file'] ?? $root . '/config/sites.xml'));
        $site = $registry->get($siteId);
        if ($site === null) {
            $site = new Pdocu\Site\Site($siteId);
            $site->title = is_string($opts['title'] ?? null) ? $opts['title'] : (string)($tmSettings['title'] ?? $siteId);
            $lang = substr(strtolower((string)($tmSettings['language'] ?? $tmSettings['langattr'] ?? '')), 0, 2);
            $site->lang = in_array($lang, (array)($config['languages'] ?? []), true) ? $lang : '';
            if (is_string($opts['host'] ?? null) && $opts['host'] !== '') {
                $site->hosts = [strtolower($opts['host'])];
            }
            $registry->put($site);
            $dry || $registry->save();
            echo ($dry ? "[dry run] site '$siteId' would be created" : "Site '$siteId' created") . ($site->hosts ? ' for host ' . $site->hosts[0] : '') . ".\n";
        } else {
            echo "Importing into existing site '$siteId'.\n";
        }

        $services = new Pdocu\Site\SiteServices($data, $config);
        // opening the site's storage creates its folder: a dry run removes it again if it was new
        $siteDir = $site->dataDir($data);
        $siteDirExisted = is_dir($siteDir);
        $repo = $services->repo($site);
        $baseUrls = [];
        if (is_string($opts['base-url'] ?? null)) {
            $baseUrls = array_map('trim', explode(',', $opts['base-url']));
        }
        $importer = new Pdocu\Import\TypemillImporter($src, $repo, [
            'overwrite' => !empty($opts['overwrite']),
            'dry_run' => $dry,
            'base_urls' => $baseUrls,
            'target' => is_string($opts['into'] ?? null) ? $opts['into'] : '',
            'author' => is_string($opts['author'] ?? null) ? $opts['author'] : (string)($tmSettings['author'] ?? 'typemill-import'),
            'allow_svg' => (bool)($config['allow_svg'] ?? false),
            'max_bytes' => (int)($config['upload_max_bytes'] ?? 10 * 1024 * 1024),
            // linked files become page attachments, with the installation's attachment rules
            'attachments' => !empty($config['attachments']['enabled'] ?? true) && empty($opts['no-attachments']),
            'attachment_max_bytes' => (int)($config['attachments']['max_bytes'] ?? 20 * 1024 * 1024),
            'attachment_types' => isset($config['attachments']['types']) ? (array)$config['attachments']['types'] : null,
        ]);
        $r = $importer->run();
        if (!$dry) {
            $services->index($site)->rebuild($repo);
        } elseif (!$siteDirExisted && is_dir($siteDir)) {
            Pdocu\Util\AtomicFile::removeTree($siteDir);
        }
        printf("%s%d pages (%d drafts), %d folders, %d images, %d attachments.\n", $dry ? '[dry run] would import ' : 'Imported ',
            $r->pages, $r->drafts, $r->folders, $r->media, $r->attachments);
        if ($r->skipped) {
            printf("%d existing pages kept (use --overwrite to replace): %s\n", count($r->skipped), implode(', ', array_slice($r->skipped, 0, 20)));
        }
        if ($r->unsupportedFiles) {
            echo "{$r->unsupportedFiles} linked files were not imported (type, content or size not allowed; see warnings). Their links keep pointing at the old site.\n";
        }
        foreach ($r->warnings as $w) {
            echo "  warning: $w\n";
        }
        if (!empty($opts['users'])) {
            $u = Pdocu\Import\TypemillImporter::importUsers($src, $store, $dry);
            // their Typemill roles become the role mapping of this site (roles are set per site)
            foreach ($u['roles'] as $n => $r) {
                $site->roles->users[$n] ??= $r;
            }
            if ($u['roles'] && !$dry) {
                $registry->put($site);
                $registry->save();
            }
            printf("Users: %d imported%s%s\n", count($u['created']), $u['created'] ? ' (' . implode(', ', $u['created']) . ')' : '',
                $u['skipped'] ? '; skipped (exists/invalid): ' . implode(', ', $u['skipped']) : '');
        }
        break;

    case 'backup:create':
    case 'backup:list':
    case 'backup:restore':
        $backup = new Pdocu\Ops\Backup($root, $config);
        if ($cmd === 'backup:list') {
            foreach ($backup->all() as $b) {
                printf("%-50s %10s  %s\n", $b['file'], number_format($b['size'] / 1024 / 1024, 1) . ' MB', date('Y-m-d H:i', $b['at']));
            }
            break;
        }
        if ($cmd === 'backup:restore') {
            $name = basename((string)($pos[0] ?? ''));
            if ($name === '' || $backup->path($name) === null) {
                fail('give the name of a backup in ' . $backup->dir() . ' (see backup:list)');
            }
            $safety = $backup->restore($name);
            echo "Restored $name. The state before was saved as $safety.\n";
            break;
        }
        $b = $backup->create(!empty($opts['auto']) ? 'auto' : 'manual');
        echo 'Backup created: ' . $backup->dir() . '/' . $b['file'] . ' (' . number_format($b['size'] / 1024 / 1024, 1) . " MB)\n";
        if (isset($opts['keep']) && (int)$opts['keep'] > 0) {
            // with --keep the backup counts as automatic and old automatic ones are removed
            rename($backup->dir() . '/' . $b['file'], $backup->dir() . '/' . str_replace('.zip', '-auto.zip', $b['file']));
            $n = $backup->prune((int)$opts['keep']);
            echo $n > 0 ? "$n older backup(s) removed.\n" : '';
        }
        break;

    case 'git:sync':
        $registry = new Pdocu\Site\SiteRegistry((string)($config['sites_file'] ?? $root . '/config/sites.xml'));
        $services = new Pdocu\Site\SiteServices($data, $config, Pdocu\App::secrets($root, $config));
        $only = is_string($opts['site'] ?? null) ? $opts['site'] : null;
        $any = false;
        foreach ($registry->all() as $site) {
            if ($only !== null && $site->id !== $only) {
                continue;
            }
            if (!$services->gitEnabled()) {
                fail('Git sync is switched off for this installation (Admin → Sign-in & security → Features)');
            }
            $git = $services->git($site);
            if (!$git->settings()['enabled']) {
                if ($only !== null) {
                    fail("Git sync is not enabled for site '{$site->id}' (Admin → Git sync)");
                }
                continue;
            }
            $any = true;
            $r = $git->run('cli');
            printf("%-20s %s %s%s\n", $site->id, $r['ok'] ? 'OK  ' : 'FAIL', $r['message'], $r['commit'] !== '' ? ' (' . $r['commit'] . ')' : '');
        }
        if (!$any) {
            echo "No site has Git sync enabled.\n";
        }
        break;

    case 'import:file':
    case 'import:confluence':
    case 'import:dokuwiki':
        $src = Pdocu\Util\Paths::norm($pos[0] ?? '');
        $siteId = strtolower((string)($opts['site'] ?? ''));
        $registry = new Pdocu\Site\SiteRegistry((string)($config['sites_file'] ?? $root . '/config/sites.xml'));
        $site = $siteId !== '' ? $registry->get($siteId) : $registry->default();
        if ($site === null) {
            fail('--site=<id> of an existing site is required');
        }
        if ($src === '' || !file_exists($src)) {
            fail('give the file or folder to import');
        }
        $services = new Pdocu\Site\SiteServices($data, $config, Pdocu\App::secrets($root, $config));
        $repo = $services->repo($site);
        $into = is_string($opts['into'] ?? null) ? Pdocu\Content\PathGuard::normalize($opts['into']) : '';
        $media = new Pdocu\Content\MediaStore($repo, (int)($config['upload_max_bytes'] ?? 10 * 1024 * 1024), (bool)($config['allow_svg'] ?? false),
            (int)($config['attachments']['max_bytes'] ?? 20 * 1024 * 1024), isset($config['attachments']['types']) ? (array)$config['attachments']['types'] : null);
        $target = new Pdocu\Import\ImportTarget($repo, $services->writer($site), $media, $into,
            is_string($opts['author'] ?? null) ? $opts['author'] : 'import', !empty($opts['overwrite']), !empty($opts['dry-run']));
        $dir = $src;
        $cleanup = null;
        if (is_file($src) && strtolower(pathinfo($src, PATHINFO_EXTENSION)) === 'zip' && $cmd !== 'import:file') {
            $zip = new ZipArchive();
            if ($zip->open($src) !== true) {
                fail('not a ZIP file');
            }
            $dir = $cleanup = sys_get_temp_dir() . '/pdocu-import-' . bin2hex(random_bytes(4));
            $zip->extractTo($dir);
            $zip->close();
        }
        try {
            if ($cmd === 'import:confluence') {
                (new Pdocu\Import\ConfluenceImporter($dir, $target))->run();
            } elseif ($cmd === 'import:dokuwiki') {
                (new Pdocu\Import\DokuWikiImporter($dir, $target))->run();
            } else {
                $files = is_dir($src) ? array_merge(...array_map(fn($e) => glob($src . '/*.' . $e) ?: [], ['docx', 'pdf', 'md', 'html', 'htm', 'txt'])) : [$src];
                $taken = [];
                foreach ($files as $f) {
                    $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
                    try {
                        $doc = match ($ext) {
                            'docx' => Pdocu\Import\DocumentConverter::docx($f, fn($n, $d) => $target->image($into, $n, $d)),
                            'pdf' => Pdocu\Import\DocumentConverter::pdf($f),
                            'html', 'htm' => ['title' => '', 'markdown' => Pdocu\Import\DocumentConverter::htmlToMarkdown((string)file_get_contents($f))],
                            default => ['title' => '', 'markdown' => (string)file_get_contents($f)],
                        };
                        $md = $doc['markdown'];
                        $title = $doc['title'] !== '' ? $doc['title'] : (preg_match('/^#\s+(.+)$/m', $md, $m) ? trim($m[1]) : pathinfo($f, PATHINFO_FILENAME));
                        if (!preg_match('/^#\s/', ltrim($md))) {
                            $md = '# ' . $title . "\n\n" . $md;
                        }
                        $target->page($target->freePath($into, $title, $taken), $title, $md);
                    } catch (Throwable $e) {
                        $target->report->warn(basename($f) . ': ' . $e->getMessage());
                    }
                }
            }
        } finally {
            if ($cleanup !== null) {
                Pdocu\Util\AtomicFile::removeTree($cleanup);
            }
        }
        $r = $target->report;
        printf("%s%d pages, %d folders, %d images, %d attachments.\n", !empty($opts['dry-run']) ? '[dry run] would import ' : 'Imported ',
            $r->pages, $r->folders, $r->media, $r->attachments);
        if ($r->skipped) {
            printf("%d existing pages kept (use --overwrite to replace): %s\n", count($r->skipped), implode(', ', array_slice($r->skipped, 0, 20)));
        }
        foreach ($r->warnings as $w) {
            echo "  warning: $w\n";
        }
        break;

    case 'version:create':
    case 'version:list':
    case 'version:delete':
        $registry = new Pdocu\Site\SiteRegistry((string)($config['sites_file'] ?? $root . '/config/sites.xml'));
        $services = new Pdocu\Site\SiteServices($data, $config, Pdocu\App::secrets($root, $config));
        $siteId = strtolower((string)($opts['site'] ?? ''));
        $sites = $siteId !== '' ? array_filter([$registry->get($siteId)]) : ($cmd === 'version:list' ? $registry->all() : array_filter([$registry->default()]));
        if ($sites === []) {
            fail('--site=<id> of an existing site is required');
        }
        $site = reset($sites);
        $slug = strtolower((string)($opts['slug'] ?? ''));
        if ($cmd === 'version:create') {
            try {
                $v = $services->versions($site)->create($slug, (string)($opts['label'] ?? ''), 'cli', $services->repo($site));
            } catch (Pdocu\Content\InvalidPathException $e) {
                fail($e->getMessage() === 'exists' ? "version '$slug' exists already" : '--slug: letters, digits, ".", "-", "_" (e.g. 2.1)');
            }
            echo "{$site->id}: version {$v['slug']} frozen ({$v['pages']} pages) → /v/{$v['slug']}/\n";
        } elseif ($cmd === 'version:delete') {
            if ($services->versions($site)->get($slug) === null) {
                fail("no version '$slug' on site {$site->id}");
            }
            $services->versions($site)->delete($slug);
            echo "{$site->id}: version $slug deleted\n";
        } else {
            foreach ($sites as $s) {
                $store = $services->versions($s);
                printf("%s  (live: %s)\n", $s->id, $store->currentLabel() ?: 'latest');
                foreach ($store->all() as $v) {
                    printf("  %-14s %-24s %5d pages  %s\n", $v['slug'], $v['label'], $v['pages'], substr($v['at'], 0, 10));
                }
            }
        }
        break;

    case 'history:prune':
        $registry = new Pdocu\Site\SiteRegistry((string)($config['sites_file'] ?? $root . '/config/sites.xml'));
        $services = new Pdocu\Site\SiteServices($data, $config);
        $only = strtolower((string)($opts['site'] ?? ''));
        $dry = isset($opts['dry-run']);
        foreach ($registry->all() as $site) {
            if ($only !== '' && $site->id !== $only) {
                continue;
            }
            $storage = $services->storage($site);
            // --keep / --days override the site's rules (Admin → Storage) for this run
            if (isset($opts['keep']) || isset($opts['days'])) {
                $rules = $storage->rules();
                $r = $services->history($site)->prune((int)($opts['keep'] ?? $rules['keep']), (int)($opts['days'] ?? $rules['days']), $dry);
            } else {
                $r = $storage->prune($services->history($site), $dry);
            }
            printf("%-20s %s%d revision(s) of %d page(s), %.1f MB\n", $site->id, $dry ? 'would remove ' : 'removed ', $r['revisions'], $r['pages'], $r['bytes'] / 1048576);
        }
        break;

    case 'export:static':
        $registry = new Pdocu\Site\SiteRegistry((string)($config['sites_file'] ?? $root . '/config/sites.xml'));
        $services = new Pdocu\Site\SiteServices($data, $config);
        $siteId = strtolower((string)($opts['site'] ?? ''));
        $site = $siteId !== '' ? $registry->get($siteId) : $registry->default();
        $out = is_string($opts['out'] ?? null) ? Pdocu\Util\Paths::norm($opts['out']) : '';
        if ($site === null || $out === '') {
            fail('--site=<id> and --out=<directory> are required');
        }
        if (is_dir($out) && (scandir($out) ?: []) !== ['.', '..'] && !isset($opts['force'])) {
            fail("$out is not empty (add --force to write into it anyway)");
        }
        $role = (string)($opts['role'] ?? Role::PUBLIC);
        if (!in_array($role, Role::ALL, true)) {
            fail('--role: ' . implode(', ', Role::ALL));
        }
        $as = Pdocu\Auth\User::anonymous();
        $as->role = $role;
        $t = new Pdocu\I18n\Translator($root . '/lang', $config['languages'] ?? ['en'], $config['default_lang'] ?? 'en');
        $t->setLang($site->lang !== '' ? $site->lang : (string)($config['default_lang'] ?? 'en'));
        $repo = $services->repo($site);
        $acl = $services->acl($site);
        $renderer = new Pdocu\Render\MarkdownRenderer(
            static fn(string $k): string => $t->t($k),
            static fn(string $n): ?string => $services->snippets($site)->get($n),
            static fn(string $p): ?string => $repo->load($p)?->markdown,
            static fn(string $p): bool => $acl->canRead($as, $p));
        $exporter = Pdocu\Controller\SiteToolsController::exporter($services, $site, $renderer, $t, $root . '/public/assets', $as, !isset($opts['drafts']));
        $n = $exporter->toDirectory($out, (string)($opts['url'] ?? ''));
        echo "{$site->id}: $n pages written to $out (readable for: $role)\n";
        break;

    case 'trash:purge':
        $registry = new Pdocu\Site\SiteRegistry((string)($config['sites_file'] ?? $root . '/config/sites.xml'));
        $services = new Pdocu\Site\SiteServices($data, $config);
        $days = max(1, (int)($opts['days'] ?? 90));
        foreach ($registry->all() as $site) {
            $n = $services->trash($site)->purgeOlderThan($days);
            echo $n > 0 ? "{$site->id}: $n item(s) older than $days days removed from the recycle bin.\n" : '';
        }
        break;

    case 'cache:clear':
        // compiled templates and PDF font metrics; both are rebuilt on demand
        foreach (['twig', 'dompdf'] as $c) {
            Pdocu\Util\AtomicFile::removeTree($data . '/cache/' . $c);
        }
        echo "Cache cleared: $data/cache\n";
        break;

    case 'version':
        $sha = Pdocu\Version::commit($data, $root);
        printf("pdocu %s%s\n", Pdocu\Version::number($root), $sha !== null ? ' (' . substr($sha, 0, 7) . ')' : '');
        break;

    case 'check':
        // after installing or updating: PHP, extensions and write access
        printf("pdocu %s\n", Pdocu\Version::number($root));
        $ok = true;
        $line = static function (bool $good, string $what, string $hint = '') use (&$ok): void {
            $ok = $ok && $good;
            printf("  [%s] %s%s\n", $good ? ' ok ' : 'FAIL', $what, !$good && $hint !== '' ? "  → $hint" : '');
        };
        echo "PHP\n";
        $line(PHP_VERSION_ID >= 80200, 'PHP ' . PHP_VERSION, 'PHP 8.2 or newer is required');
        foreach (['dom', 'fileinfo', 'mbstring', 'simplexml', 'zip'] as $ext) {
            $line(extension_loaded($ext), "ext-$ext", 'enable it in php.ini');
        }
        foreach (['ldap' => 'Active Directory groups', 'gd' => 'images in PDF export'] as $ext => $for) {
            printf("  [%s] ext-%s (optional: %s)\n", extension_loaded($ext) ? ' ok ' : ' -- ', $ext, $for);
        }
        echo "Write access (as this user: " . (function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '?') : get_current_user()) . ")\n";
        $writable = [$data, (string)($config['sites_file'] ?? $root . '/config/sites.xml'), (string)$config['roles_file'],
            (string)($config['settings_file'] ?? $root . '/config/settings.json'),
            (string)($config['pdf_layouts_file'] ?? $root . '/config/pdf-layouts.xml')];
        foreach ($writable as $p) {
            $line(is_writable(file_exists($p) ? $p : dirname($p)), $p, 'the web server account needs write access');
        }
        echo "  (the web server may run as another account than this shell: IIS AppPool\\<pool>, www-data …)\n";
        echo $ok ? "All checks passed.\n" : "Some checks failed.\n";
        exit($ok ? 0 : 1);

    case 'release:package':
        // maintainers: build pdocu-<version>.zip (program + vendor/) for a GitHub release
        try {
            $composerCmd = (string)($config['updater']['composer'] ?? '') ?: 'composer';
            $b = new Pdocu\Update\PackageBuilder($root, $composerCmd, (string)($config['updater']['git'] ?? 'git'), null,
                static function (string $m): void { echo $m, "\n"; });
            $out = is_string($opts['out'] ?? null) ? $opts['out'] : $root . '/build';
            $r = $b->build($out, is_string($opts['ref'] ?? null) ? $opts['ref'] : 'HEAD');
            printf("Package: %s\n  version %s · %d files · %s KB\n  sha256 %s\n", $r['file'], $r['version'], $r['files'],
                number_format($r['size'] / 1024), $r['sha256']);
            printf("Attach it to the release:  gh release upload v%s %s\n", $r['version'], $r['file']);
        } catch (RuntimeException $e) {
            fail($e->getMessage());
        }
        break;

    case 'update:check':
    case 'update':
    case 'update:rollback':
        try {
            $updater = Pdocu\Update\Updater::fromConfig($root, $config, static function (string $m): void { echo $m, "\n"; });
            $ref = isset($opts['ref']) && is_string($opts['ref']) ? $opts['ref'] : null;
            $short = static fn(?string $sha): string => $sha !== null ? substr($sha, 0, 7) : 'unknown';
            $list = static function (string $label, array $items, int $max = 15): void {
                if ($items === []) {
                    return;
                }
                printf("  %s (%d):\n", $label, count($items));
                foreach (array_slice($items, 0, $max) as $i) {
                    echo "    $i\n";
                }
                if (count($items) > $max) {
                    printf("    … and %d more\n", count($items) - $max);
                }
            };

            if ($cmd === 'update:check') {
                $r = $updater->check($ref);
                printf("Installed: %-9s %s (%s)\nLatest:    %-9s %s  %s  %s\n",
                    $r['installed']['version'] ?? '?', $short($r['installed']['sha']), $r['installed']['mode'],
                    $r['latest']['version'] ?? '?', $short($r['latest']['sha']), $r['latest']['date'], $r['latest']['message']);
                if (!$r['available']) {
                    echo "Up to date.\n";
                    exit(0);
                }
                echo ($r['ahead'] !== null ? "Update available: {$r['ahead']} new commit(s)" : 'Update available') . "\n";
                $list('Changes', array_map(fn($c) => substr($c['sha'], 0, 7) . '  ' . $c['message'], $r['commits']), 30);
                echo "Install it with: php bin/pdocu.php update\n";
                exit(10);   // scripts: 10 = update available
            }

            if ($cmd === 'update:rollback') {
                $r = $updater->rollback(isset($opts['skip-composer']));
                printf("Restored the version before the last update (%s): %d file(s) restored, %d removed%s.\n",
                    $short($r['sha']), count($r['restored']), count($r['removed']), $r['composer'] ? ', composer install run' : '');
                if ($r['failed'] !== []) {
                    fail('Could not restore: ' . implode(', ', $r['failed']) . " — the files are in {$r['backup']}");
                }
                break;
            }

            $dry = isset($opts['dry-run']);
            $r = $updater->update($dry, isset($opts['force']), isset($opts['skip-composer']), $ref);
            if ($r['up_to_date']) {
                printf("Already up to date (%s).\n", $short($r['from']));
                break;
            }
            if ($r['mode'] === 'git') {
                echo $dry ? "git checkout — would pull:\n" : sprintf("Updated the git checkout %s → %s (version %s):\n",
                    $short($r['from']), $short($r['to']), Pdocu\Version::parse((string)@file_get_contents($root . '/VERSION')) ?? '?');
                $list('Commits', $r['commits'], 30);
            } else {
                printf("%s %s (%s) → %s (%s): %s\n  source: %s\n", $dry ? 'Dry run, nothing changed:' : 'Updated',
                    $r['version_from'] ?? '?', $short($r['from']), $r['latest']['version'] ?? '?', $short($r['to']), $r['latest']['message'],
                    $r['source'] === 'package' ? 'release package ' . $r['latest']['package']['name'] . ' (vendor/ included)' : 'source archive');
                $list('Added', $r['added']);
                $list('Changed', $r['changed']);
                $list('Deleted', $r['deleted']);
                $list('Kept local version (changed here) — compare with the *.new file', $r['kept']);
                if ($r['backup']) {
                    echo "  Backup of the replaced files: {$r['backup']}  (php bin/pdocu.php update:rollback)\n";
                }
            }
            if ($r['composer']) {
                echo $dry ? "  composer install will run (dependencies changed).\n" : "  composer install done.\n";
            } elseif (isset($opts['skip-composer'])) {
                echo "  composer skipped — run \"composer install --no-dev\" if composer.lock changed.\n";
            }
            if (!$dry) {
                echo "Caches cleared. If PHP OPcache has validate_timestamps=0, recycle the app pool / reload PHP-FPM.\n";
            }
        } catch (RuntimeException $e) {          // UpdateException, file system errors
            fail($e->getMessage());
        }
        break;

    default:
        echo <<<TXT
pdocu command line tool

  user:list
  user:add <username> [--superadmin] [--name="Display Name"] [--generate]
  user:passwd <username> [--generate]
  user:enable <username> | user:disable <username>
  user:delete <username>
  user:unlock
  user:superadmin <username> [--off]
                       (make a local account superadmin, e.g. after a lock-out)
  roles:migrate        (move older installation-wide role mappings into every site)
  mfa:list | mfa:reset <account>
  version              (installed version and commit)
  cache:clear          (after an update: compiled templates, PDF font cache)
  check                (PHP version, extensions, write access)
  update:check         (is a newer version on GitHub? exit code 10 = yes)
  update [--dry-run] [--ref=main|v1.2.0|release] [--force] [--skip-composer]
                       (download and install it; backup of the replaced files)
  update:rollback      (restore the version before the last update)
  release:package [--ref=HEAD] [--out=build]
                       (maintainers: pdocu-<version>.zip with vendor/ for a GitHub release)
  import:typemill <typemill-dir> --site=<id> [--title="…"] [--host=docs.example.com] [--into=folder]
                  [--base-url=https://old-site.example.com] [--author=name] [--overwrite] [--users] [--no-attachments] [--dry-run]
  import:file <file|folder> | import:confluence <zip|dir> | import:dokuwiki <zip|dir>
                  [--site=<id>] [--into=folder] [--author=name] [--overwrite] [--dry-run]
                       (Word .docx, PDF, Markdown, HTML; Confluence HTML export; DokuWiki data/)
  backup:create [--keep=N] | backup:list | backup:restore <file>
                       (data and configuration as ZIP in data/backups; --keep for scheduled runs)
  git:sync [--site=<id>]  (push / sync the sites that have Git sync enabled — for cron)
  version:create --site=<id> --slug=2.1 [--label="Version 2.1"] | version:list [--site=<id>] | version:delete --site=<id> --slug=2.1
                       (freeze the current content as a read-only documentation version)
  history:prune [--site=<id>] [--keep=N] [--days=N] [--dry-run]
                       (remove old page revisions by the rules in Admin → Storage, or by --keep / --days)
  export:static --site=<id> --out=<dir> [--role=public] [--drafts] [--force]
                       (the whole site as static HTML: navigation, search, images — for a plain web server)
  trash:purge [--days=90] (remove old items from the recycle bins)

TXT;
}
