<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Auth\LdapAuthenticator;
use Pdocu\Auth\Mfa;
use Pdocu\Auth\MfaStore;
use Pdocu\Auth\Role;
use Pdocu\Auth\RoleConfig;
use Pdocu\Auth\RoleResolver;
use Pdocu\Auth\Totp;
use Pdocu\Auth\User;
use Pdocu\Settings\SecuritySettings;
use Pdocu\Site\Site;
use Pdocu\Site\SiteRegistry;
use Pdocu\Util\Secrets;
use PHPUnit\Framework\TestCase;

final class SecurityFeaturesTest extends TestCase
{
    use TempDirTrait;

    /** RFC 6238 appendix B (SHA1), last 6 digits */
    public function testTotpMatchesRfcVectors(): void
    {
        $secret = Totp::base32Encode('12345678901234567890');
        self::assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);
        self::assertSame('12345678901234567890', Totp::base32Decode($secret));
        self::assertSame('287082', Totp::code($secret, Totp::step(59)));
        self::assertSame('081804', Totp::code($secret, Totp::step(1111111109)));
        self::assertSame('005924', Totp::code($secret, Totp::step(1234567890)));
    }

    public function testTotpWindowAndReplay(): void
    {
        $s = Totp::secret();
        $now = 1_700_000_000;
        $step = Totp::step($now);
        self::assertSame($step, Totp::verify($s, Totp::code($s, $step), 0, 1, $now));
        self::assertSame($step - 1, Totp::verify($s, Totp::code($s, $step - 1), 0, 1, $now), 'one step clock drift');
        self::assertNull(Totp::verify($s, Totp::code($s, $step - 3), 0, 1, $now), 'too old');
        self::assertNull(Totp::verify($s, Totp::code($s, $step), $step, 1, $now), 'already used');
        self::assertNull(Totp::verify($s, '12345', 0, 1, $now));
        self::assertNull(Totp::verify($s, 'abcdef', 0, 1, $now));
        self::assertStringStartsWith('otpauth://totp/Acme%20Docs:jdoe?secret=' . $s, Totp::uri('Acme Docs', 'jdoe', $s));
    }

    public function testSecretsRoundTrip(): void
    {
        $dir = $this->makeTmp();
        $sec = new Secrets([$dir . '/config/secret.key']);
        $enc = $sec->encrypt('p@ss wörd');
        self::assertStringStartsWith('enc:', $enc);
        self::assertStringNotContainsString('p@ss', $enc);
        self::assertSame('p@ss wörd', (new Secrets([$dir . '/config/secret.key']))->decrypt($enc), 'same key file');
        self::assertFileExists($dir . '/config/secret.key');
        self::assertSame('', (new Secrets([$dir . '/other.key']))->decrypt($enc), 'other key → nothing');
        self::assertSame('', $sec->decrypt('enc:s1:broken'));
        self::assertSame('', $sec->encrypt(''));
    }

    public function testMfaStore(): void
    {
        $dir = $this->makeTmp();
        $store = new MfaStore($dir . '/mfa.json', new Secrets([$dir . '/secret.key']));
        $key = MfaStore::key('local', 'Alice');
        self::assertSame('local:alice', $key);
        self::assertFalse($store->isEnrolled($key));

        $secret = Totp::secret();
        $now = 1_700_000_000;
        $codes = $store->enroll($key, $secret, Totp::step($now) - 2);
        self::assertCount(MfaStore::RECOVERY_CODES, $codes);
        self::assertTrue($store->isEnrolled($key));
        $raw = (string)file_get_contents($dir . '/mfa.json');
        self::assertStringNotContainsString($secret, $raw, 'TOTP key encrypted');
        self::assertStringNotContainsString($codes[0], $raw, 'recovery codes hashed');

        $code = Totp::code($secret, Totp::step($now));
        self::assertSame('totp', $store->verify($key, $code, $now));
        self::assertNull($store->verify($key, $code, $now), 'a code works once');
        self::assertNull($store->verify($key, '000000', $now));

        self::assertSame('recovery', $store->verify($key, strtoupper($codes[3]), $now), 'recovery code, any case');
        self::assertNull($store->verify($key, $codes[3], $now), 'recovery codes are single-use');
        self::assertSame(MfaStore::RECOVERY_CODES - 1, $store->recoveryLeft($key));

        $new = $store->regenerateRecovery($key);
        self::assertNull($store->verify($key, $codes[0], $now), 'old codes replaced');
        self::assertSame('recovery', $store->verify($key, $new[0], $now));
        self::assertArrayHasKey($key, $store->all());

        $store->remove($key);
        self::assertFalse($store->isEnrolled($key));
        self::assertNull($store->verify($key, Totp::code($secret, Totp::step($now) + 1), $now));
    }

    public function testMfaPolicy(): void
    {
        $dir = $this->makeTmp();
        file_put_contents($dir . '/sites.xml', '<sites><site id="a"><roles><user name="bob" role="admin"/></roles></site><site id="b"/></sites>');
        $roles = new RoleResolver(new RoleConfig());
        $store = new MfaStore($dir . '/mfa.json', new Secrets([$dir . '/k']));
        $sites = new SiteRegistry($dir . '/sites.xml');
        $mfa = fn(string $mode) => new Mfa($store, $roles, $sites, ['mfa' => ['mode' => $mode]]);

        $admin = new User('root', '', 'root', 'local');
        $admin->localRole = Role::ADMIN;
        $editor = new User('ed', '', 'ed', 'local');
        $editor->localRole = Role::EDITOR;
        $siteAdmin = new User('bob', '', 'bob', 'session');       // admin of site "a" only

        self::assertFalse($mfa('optional')->requiredFor($admin));
        self::assertTrue($mfa('admins')->requiredFor($admin));
        self::assertTrue($mfa('admins')->requiredFor($siteAdmin), 'admin of one site counts');
        self::assertFalse($mfa('admins')->requiredFor($editor));
        self::assertTrue($mfa('all')->requiredFor($editor));
        self::assertFalse($mfa('off')->enabled());
        self::assertSame('optional', $mfa('nonsense')->mode());
        self::assertSame('Acme Docs', $mfa('all')->issuer('Acme: Docs'));
        self::assertStringStartsWith('data:image/svg+xml;base64,', Mfa::qrDataUri('otpauth://totp/x?secret=ABC'));
    }

    public function testSecuritySettingsValidateAndApply(): void
    {
        $dir = $this->makeTmp();
        $secrets = new Secrets([$dir . '/secret.key']);
        $s = new SecuritySettings($dir . '/security.json', $secrets);
        $s->save([
            'login.local' => false, 'login.ad' => true, 'mfa.mode' => 'admins',
            'pw.min_length' => 3, 'lock.max_attempts' => 999, 'session.idle' => 3600,
            'ad.uri' => "ldaps://dc01\x00.corp:636", 'ad.bind_password' => 'Secret-1',
            'sec.trusted_hosts' => "docs.example.com, *.example.com\nbad_host!, \"<x>\", -dash.example",
            'sec.hsts' => false,
        ]);
        $raw = (string)file_get_contents($dir . '/security.json');
        self::assertStringNotContainsString('Secret-1', $raw);

        $base = ['local_users' => ['enabled' => true, 'min_password_length' => 10], 'ldap' => ['bind_password' => ''],
            'security' => ['hsts_max_age' => 31536000]];
        $cfg = SecuritySettings::apply($base, $dir . '/security.json', $secrets);
        self::assertFalse($cfg['local_users']['enabled']);
        self::assertTrue($cfg['ldap']['login']);
        self::assertSame('admins', $cfg['mfa']['mode']);
        self::assertSame(8, $cfg['local_users']['min_password_length'], 'clamped to the minimum');
        self::assertSame(50, $cfg['local_users']['max_attempts'], 'clamped to the maximum');
        self::assertSame(3600, $cfg['session']['idle_timeout']);
        self::assertSame('ldaps://dc01.corp:636', $cfg['ldap']['uri'], 'control characters removed');
        self::assertSame('Secret-1', $cfg['ldap']['bind_password'], 'decrypted when applied');
        self::assertSame(['docs.example.com', '*.example.com'], $cfg['security']['trusted_hosts']);
        self::assertSame(0, $cfg['security']['hsts_max_age']);

        // an empty secret keeps the stored one; unknown modes are ignored
        $s2 = new SecuritySettings($dir . '/security.json', $secrets);
        $s2->save(['ad.bind_password' => '', 'mfa.mode' => 'everyone!']);
        $cfg = SecuritySettings::apply($base, $dir . '/security.json', $secrets);
        self::assertSame('Secret-1', $cfg['ldap']['bind_password']);
        self::assertSame('admins', $cfg['mfa']['mode']);
        $s2->clearSecret('ad.bind_password');
        self::assertSame('', SecuritySettings::apply($base, $dir . '/security.json', $secrets)['ldap']['bind_password']);

        // no file → configuration unchanged
        self::assertSame($base, SecuritySettings::apply($base, $dir . '/missing.json', $secrets));
    }

    public function testSiteSettingsRoundTrip(): void
    {
        $dir = $this->makeTmp();
        $reg = new SiteRegistry($dir . '/sites.xml');
        $site = new Site('docs');
        $site->pdfExport = false;
        $site->historyRole = Role::EDITOR;
        $reg->put($site);
        $reg->save();

        $again = (new SiteRegistry($dir . '/sites.xml'))->get('docs');
        self::assertFalse($again->pdfExport);
        self::assertSame(Role::EDITOR, $again->historyRole);
        self::assertFalse($again->historyVisibleTo(Role::READER));
        self::assertTrue($again->historyVisibleTo(Role::EDITOR));
        self::assertTrue($again->historyVisibleTo(Role::ADMIN));

        $open = new Site('x');
        self::assertTrue($open->pdfExport, 'defaults: PDF on, history for every reader');
        self::assertTrue($open->historyVisibleTo(Role::PUBLIC));
    }

    public function testLdapInputIsCheckedBeforeAnyBind(): void
    {
        self::assertSame('jdoe', LdapAuthenticator::accountName('CORP\\JDoe'));
        self::assertSame('jdoe', LdapAuthenticator::accountName('jdoe@corp.example'));
        self::assertNull(LdapAuthenticator::accountName('*)(uid=*'));
        self::assertNull(LdapAuthenticator::accountName(''));
        // empty password = anonymous bind in LDAP: refused without contacting a server
        $auth = new LdapAuthenticator(['uri' => 'ldap://127.0.0.1:1', 'upn_suffix' => 'corp']);
        self::assertNull($auth->authenticate('jdoe', ''));
        self::assertNull($auth->authenticate('*', 'x'));
    }
}
