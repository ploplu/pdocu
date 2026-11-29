<?php
declare(strict_types=1);

namespace Pdocu\Setup;

use Pdocu\Auth\LocalUser;
use Pdocu\Auth\LocalUserStore;
use Pdocu\Auth\Role;
use Pdocu\Content\Descriptor;
use Pdocu\Content\FolderMeta;
use Pdocu\Content\Page;
use Pdocu\Content\PageRepository;
use Pdocu\Site\Site;
use Pdocu\Site\SiteRegistry;
use Pdocu\Util\AtomicFile;
use Pdocu\Version;

/**
 * First-run setup (/setup): a fresh installation — no config.local.php, roles.xml, sites.xml or local
 * accounts yet — is configured in the browser. Whoever runs it must prove access to the files by
 * entering the one-time code from data/setup-code.txt, so nobody else can claim a new installation.
 */
final class Setup
{
    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const MAX_ATTEMPTS = 5;

    private string $data;

    public function __construct(private readonly string $root, private readonly array $config)
    {
        $this->data = rtrim((string)$config['data_dir'], '/\\');
    }

    /** True for a fresh installation only — existing installations are never redirected here. */
    public function needed(): bool
    {
        if (is_file($this->data . '/setup.json')) {
            return false;
        }
        return !is_file($this->root . '/config/config.local.php')
            && !is_file((string)($this->config['roles_file'] ?? $this->root . '/config/roles.xml'))
            && !is_file((string)($this->config['sites_file'] ?? $this->root . '/config/sites.xml'))
            && !is_file($this->data . '/auth/users.json');
    }

    public function codeFile(): string
    {
        return $this->data . '/setup-code.txt';
    }

    /** The one-time code; created on first use. */
    public function code(): string
    {
        $c = trim((string)@file_get_contents($this->codeFile()));
        if (!preg_match('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $c)) {
            $c = $this->newCode();
        }
        return $c;
    }

    private function newCode(): string
    {
        $raw = '';
        for ($i = 0; $i < 8; $i++) {
            $raw .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }
        $c = substr($raw, 0, 4) . '-' . substr($raw, 4);
        AtomicFile::write($this->codeFile(), $c . "\n");
        @unlink($this->data . '/setup-attempts');
        return $c;
    }

    /** After a few wrong codes a new one is written, so guessing gets nowhere. */
    public function checkCode(string $input): bool
    {
        $expected = $this->code();
        $given = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $input) ?? '');
        if ($given !== '' && hash_equals(str_replace('-', '', $expected), $given)) {
            @unlink($this->data . '/setup-attempts');
            return true;
        }
        $attempts = (int)@file_get_contents($this->data . '/setup-attempts') + 1;
        if ($attempts >= self::MAX_ATTEMPTS) {
            $this->newCode();
        } else {
            @file_put_contents($this->data . '/setup-attempts', (string)$attempts);
        }
        usleep(random_int(200_000, 500_000));
        return false;
    }

    /** @return list<array{label:string,ok:bool,required:bool,detail:string}> */
    public function requirements(): array
    {
        $r = [];
        $add = function (string $label, bool $ok, bool $required, string $detail = '') use (&$r): void {
            $r[] = ['label' => $label, 'ok' => $ok, 'required' => $required, 'detail' => $detail];
        };
        $add('PHP ' . PHP_VERSION, PHP_VERSION_ID >= 80200, true, 'PHP 8.2 or newer');
        foreach (['dom', 'mbstring', 'simplexml', 'fileinfo', 'zip'] as $ext) {
            $add('ext-' . $ext, extension_loaded($ext), true);
        }
        $add('ext-gd', extension_loaded('gd'), false, 'images in PDF export');
        $add('HTTPS downloads (curl or openssl)', extension_loaded('curl') || extension_loaded('openssl'), false, 'updates from GitHub');
        AtomicFile::ensureDir($this->data);
        $add('data/ writable', is_writable($this->data), true, $this->data);
        $add('config/ writable', is_writable($this->root . '/config'), true, $this->root . '/config');
        $add('program files writable', is_writable($this->root . '/src') && is_writable($this->root), false,
            'needed for updates from the browser');
        return $r;
    }

    public function requirementsMet(): bool
    {
        foreach ($this->requirements() as $c) {
            if ($c['required'] && !$c['ok']) {
                return false;
            }
        }
        return true;
    }

    /** Values handed over by the one-file installer (the GitHub token it used). */
    public function prefill(): array
    {
        $d = json_decode((string)@file_get_contents($this->data . '/setup-prefill.json'), true);
        return is_array($d) ? array_intersect_key($d, ['token' => true]) : [];
    }

    public function programWritable(): bool
    {
        return is_writable($this->root . '/src') && is_writable($this->root);
    }

    /**
     * Validates the form and writes the installation's files.
     * @param array<string,mixed> $in app_name, site_title, read, lang, username, display_name, password, password2, token, web_updates
     * @return array{errors:array<string,list<string>>,user:?LocalUser} errors: field → translation keys
     */
    public function install(array $in): array
    {
        $s = fn(string $k): string => trim((string)($in[$k] ?? ''));
        $errors = [];
        $appName = mb_substr($s('app_name'), 0, 120);
        $siteTitle = mb_substr($s('site_title'), 0, 120);
        $read = $s('read') === Role::READER ? Role::READER : Role::PUBLIC;
        $languages = (array)($this->config['languages'] ?? ['en']);
        $lang = in_array($s('lang'), $languages, true) ? $s('lang') : (string)($this->config['default_lang'] ?? 'en');
        $username = LocalUserStore::normalizeName($s('username'));
        $password = (string)($in['password'] ?? '');
        $token = $s('token');

        if ($appName === '') {
            $errors['app_name'] = ['setup_err_required'];
        }
        if ($siteTitle === '') {
            $errors['site_title'] = ['setup_err_required'];
        }
        if (!LocalUserStore::validName($username)) {
            $errors['username'] = ['setup_err_username'];
        }
        $store = new LocalUserStore($this->data . '/auth/users.json', (array)($this->config['local_users'] ?? []));
        $policy = $store->checkPolicy($password, $username);
        if ($policy !== []) {
            $errors['password'] = $policy;
        } elseif ($password !== (string)($in['password2'] ?? '')) {
            $errors['password2'] = ['setup_err_mismatch'];
        }
        if ($token !== '' && !preg_match('/^[A-Za-z0-9_]{20,255}$/', $token)) {
            $errors['token'] = ['setup_err_token'];
        }
        if ($errors !== []) {
            return ['errors' => $errors, 'user' => null];
        }

        // 1. the first site with a welcome page
        $sitesFile = (string)($this->config['sites_file'] ?? $this->root . '/config/sites.xml');
        $registry = new SiteRegistry($sitesFile);
        $site = new Site('docs');
        $site->title = $siteTitle;
        $site->readRole = $read;
        $site->order = 10;
        $registry->put($site);
        $registry->setDefault('docs');
        $registry->save();
        $repo = new PageRepository($this->data . '/sites/docs/content');
        AtomicFile::ensureDir($repo->root());
        $meta = new FolderMeta();
        $meta->title = $siteTitle;
        $repo->saveFolderMeta('', $meta);
        if (!$repo->pageExists('index')) {
            $d = new Descriptor();
            $d->title = $siteTitle;
            $d->revision = 1;
            $d->createdBy = $d->modifiedBy = $username;
            $d->createdAt = $d->modifiedAt = gmdate('Y-m-d\TH:i:s\Z');
            $repo->save(new Page('index', "Welcome to **$siteTitle**.\n\nThis is the home page of the site. "
                . "Use *Edit* to change it and *New* to add pages and folders.\n", $d));
        }

        // 2. the first admin (a local account; admins of local accounts manage every site)
        $user = new LocalUser($username);
        $user->role = Role::ADMIN;
        $user->displayName = mb_substr($s('display_name'), 0, 100);
        $user->created = gmdate('Y-m-d\TH:i:s\Z');
        $store->setPassword($user, $password);
        $store->save($user);

        // 3. role mapping (empty: the admin above is a local account)
        $rolesFile = (string)($this->config['roles_file'] ?? $this->root . '/config/roles.xml');
        if (!is_file($rolesFile)) {
            $example = $this->root . '/config/roles.example.xml';
            AtomicFile::write($rolesFile, is_file($example) ? (string)file_get_contents($example)
                : "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<roles default=\"reader\" anonymous=\"public\"/>\n");
        }

        // 4. config.local.php — written last: its existence ends the setup mode
        $local = [
            'app_name' => $appName,
            'default_lang' => $lang,
            'updater' => [
                'ref' => 'release',
                'source' => 'auto',
                'web' => !empty($in['web_updates']),
                'token' => $token !== '' ? $token : null,
            ],
        ];
        AtomicFile::write($this->root . '/config/config.local.php', self::phpConfig($local));
        AtomicFile::write($this->data . '/setup.json', (string)json_encode([
            'installed_at' => gmdate('Y-m-d\TH:i:s\Z'), 'version' => Version::number($this->root), 'admin' => $username,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        @unlink($this->codeFile());
        @unlink($this->data . '/setup-attempts');
        @unlink($this->data . '/setup-prefill.json');
        // requests before the site existed used the implicit single site; its empty folders can go
        foreach (['content', 'history', 'index', 'locks'] as $d) {
            @rmdir($this->data . '/' . $d);
        }
        return ['errors' => [], 'user' => $user];
    }

    /** A readable config.local.php */
    public static function phpConfig(array $values): string
    {
        $export = static function (mixed $v, int $depth) use (&$export): string {
            if (!is_array($v)) {
                return var_export($v, true);
            }
            $pad = str_repeat('    ', $depth + 1);
            $lines = [];
            foreach ($v as $k => $item) {
                $lines[] = $pad . var_export($k, true) . ' => ' . $export($item, $depth + 1) . ',';
            }
            return "[\n" . implode("\n", $lines) . "\n" . str_repeat('    ', $depth) . ']';
        };
        return "<?php\n// Settings of this installation, written by the pdocu setup on " . gmdate('Y-m-d') . ".\n"
            . "// config.php holds all options and their defaults; override them here (see docs/INSTALL.md).\n"
            . 'return ' . $export($values, 0) . ";\n";
    }
}
