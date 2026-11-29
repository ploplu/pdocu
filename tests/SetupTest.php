<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\App;
use Pdocu\Auth\LocalUserStore;
use Pdocu\Auth\Role;
use Pdocu\Content\PageRepository;
use Pdocu\Setup\Setup;
use Pdocu\Site\SiteRegistry;
use PHPUnit\Framework\TestCase;

final class SetupTest extends TestCase
{
    use TempDirTrait;

    private string $root;

    private function wizard(): Setup
    {
        $this->root = $this->makeTmp() . '/app';
        mkdir($this->root . '/config', 0777, true);
        mkdir($this->root . '/src', 0777, true);
        file_put_contents($this->root . '/VERSION', "1.3.1\n");
        file_put_contents($this->root . '/config/roles.example.xml', "<?xml version=\"1.0\"?>\n<roles default=\"reader\" anonymous=\"public\"/>\n");
        return new Setup($this->root, $this->config());
    }

    private function config(): array
    {
        return [
            'data_dir' => $this->root . '/data',
            'roles_file' => $this->root . '/config/roles.xml',
            'sites_file' => $this->root . '/config/sites.xml',
            'languages' => ['en', 'de', 'fr'],
            'default_lang' => 'en',
            'local_users' => ['min_password_length' => 10, 'min_char_classes' => 3],
        ];
    }

    private function input(array $over = []): array
    {
        return $over + ['app_name' => 'Acme Docs', 'site_title' => 'Handbook', 'read' => 'reader', 'lang' => 'de',
            'username' => 'Admin', 'display_name' => 'Pat Admin', 'password' => 'Very-Secret-42', 'password2' => 'Very-Secret-42',
            'token' => '', 'web_updates' => '1'];
    }

    public function testNeededOnlyForFreshInstallations(): void
    {
        $s = $this->wizard();
        self::assertTrue($s->needed());
        file_put_contents($this->root . '/config/roles.xml', '<roles/>');
        self::assertFalse($s->needed(), 'an existing roles.xml = configured installation');
        unlink($this->root . '/config/roles.xml');
        mkdir($this->root . '/data/auth', 0777, true);
        file_put_contents($this->root . '/data/auth/users.json', '{}');
        self::assertFalse($s->needed(), 'local accounts exist');
    }

    public function testCodeIsRequiredAndRegeneratedAfterFailures(): void
    {
        $s = $this->wizard();
        $code = $s->code();
        self::assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $code);
        self::assertSame($code, trim(file_get_contents($s->codeFile())));
        self::assertTrue($s->checkCode(strtolower(str_replace('-', ' ', $code))), 'case and separators do not matter');
        for ($i = 0; $i < 5; $i++) {
            self::assertFalse($s->checkCode('AAAA-AAAA'));
        }
        self::assertNotSame($code, $s->code(), 'five failures → new code');
        self::assertFalse($s->checkCode($code));
    }

    public function testInstallWritesConfigurationAndAdmin(): void
    {
        $s = $this->wizard();
        $s->code();
        $r = $s->install($this->input());
        self::assertSame([], $r['errors']);
        self::assertSame('admin', $r['user']->username);
        self::assertFalse($s->needed(), 'setup is over');
        self::assertFileDoesNotExist($s->codeFile());

        $cfg = require $this->root . '/config/config.local.php';
        self::assertSame('Acme Docs', $cfg['app_name']);
        self::assertSame('de', $cfg['default_lang']);
        self::assertTrue($cfg['updater']['web']);
        self::assertNull($cfg['updater']['token']);
        self::assertFileExists($this->root . '/config/roles.xml');

        $sites = new SiteRegistry($this->root . '/config/sites.xml');
        self::assertSame('Handbook', $sites->get('docs')->title);
        self::assertSame(Role::READER, $sites->get('docs')->readRole);
        self::assertSame('docs', $sites->defaultId());
        self::assertTrue((new PageRepository($this->root . '/data/sites/docs/content'))->pageExists('index'));

        $store = new LocalUserStore($this->root . '/data/auth/users.json');
        $admin = $store->verify('admin', 'Very-Secret-42');
        self::assertNotNull($admin);
        self::assertSame(Role::ADMIN, $admin->role);
        self::assertSame('Pat Admin', $admin->displayName);
    }

    public function testValidation(): void
    {
        $s = $this->wizard();
        $r = $s->install($this->input(['app_name' => ' ', 'username' => 'x', 'password' => 'short', 'token' => 'nope!']));
        self::assertSame(['setup_err_required'], $r['errors']['app_name']);
        self::assertSame(['setup_err_username'], $r['errors']['username']);
        self::assertContains('pw_too_short', $r['errors']['password']);
        self::assertSame(['setup_err_token'], $r['errors']['token']);
        self::assertTrue($s->needed(), 'nothing written');
        self::assertFileDoesNotExist($this->root . '/config/config.local.php');

        $r = $s->install($this->input(['password2' => 'Other-Secret-42']));
        self::assertSame(['setup_err_mismatch'], $r['errors']['password2']);
    }

    public function testPrefillFromInstaller(): void
    {
        $s = $this->wizard();
        mkdir($this->root . '/data', 0777, true);
        file_put_contents($this->root . '/data/setup-prefill.json', json_encode(['token' => 'github_pat_ABCDEFGHIJKLMNOPQRSTU', 'evil' => 1]));
        self::assertSame(['token' => 'github_pat_ABCDEFGHIJKLMNOPQRSTU'], $s->prefill());
        $s->install($this->input(['token' => 'github_pat_ABCDEFGHIJKLMNOPQRSTU']));
        self::assertSame('github_pat_ABCDEFGHIJKLMNOPQRSTU', (require $this->root . '/config/config.local.php')['updater']['token']);
        self::assertFileDoesNotExist($this->root . '/data/setup-prefill.json');
    }

    public function testBasePathInSubFolder(): void
    {
        // document root = public/
        self::assertSame('', App::detectBasePath(['SCRIPT_NAME' => '/index.php', 'REQUEST_URI' => '/p/x']));
        self::assertSame('/docs', App::detectBasePath(['SCRIPT_NAME' => '/docs/index.php', 'REQUEST_URI' => '/docs/p/x']));
        // sub-folder with the root .htaccess routing into public/
        self::assertSame('/docs', App::detectBasePath(['SCRIPT_NAME' => '/docs/public/index.php', 'REQUEST_URI' => '/docs/p/x']));
        self::assertSame('', App::detectBasePath(['SCRIPT_NAME' => '/public/index.php', 'REQUEST_URI' => '/']));
        // public/ addressed directly
        self::assertSame('/docs/public', App::detectBasePath(['SCRIPT_NAME' => '/docs/public/index.php', 'REQUEST_URI' => '/docs/public/p/x']));
    }
}
