<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Api\ApiTokenStore;
use Pdocu\Auth\Oidc;
use Pdocu\Auth\Saml;
use Pdocu\Content\Descriptor;
use Pdocu\Content\Page;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PageWriter;
use Pdocu\History\HistoryStore;
use Pdocu\Ops\Backup;
use Pdocu\Ops\GitSync;
use Pdocu\Search\SearchIndex;
use Pdocu\Util\Http;
use PHPUnit\Framework\TestCase;

/** Backups, API tokens, OpenID Connect token checks, SAML settings, Git sync. */
final class OperationsTest extends TestCase
{
    use TempDirTrait;

    protected function tearDown(): void
    {
        Http::$transport = null;
        if (isset($this->tmp)) {
            // git marks its objects read-only on Windows
            if (is_dir($this->tmp)) {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $f) {
                    @chmod($f->getPathname(), 0777);
                }
            }
            \Pdocu\Util\AtomicFile::removeTree($this->tmp);
        }
    }

    public function testBackupCreateRestoreAndSchedule(): void
    {
        $dir = $this->makeTmp();
        mkdir($dir . '/data/sites/a/content', 0777, true);
        mkdir($dir . '/data/cache/twig', 0777, true);
        mkdir($dir . '/config');
        file_put_contents($dir . '/data/sites/a/content/page.md', 'v1');
        file_put_contents($dir . '/data/cache/twig/x.php', 'cache');
        file_put_contents($dir . '/config/sites.xml', '<sites/>');
        $cfg = ['data_dir' => $dir . '/data', 'sites_file' => $dir . '/config/sites.xml', 'roles_file' => $dir . '/config/roles.xml'];
        $b = new Backup($dir, $cfg);
        $r = $b->create();
        self::assertMatchesRegularExpression('/^pdocu-backup-\d{8}-\d{6}\.zip$/', $r['file']);
        $zip = new \ZipArchive();
        $zip->open($b->dir() . '/' . $r['file']);
        self::assertNotFalse($zip->locateName('data/sites/a/content/page.md'));
        self::assertNotFalse($zip->locateName('config/sites'));
        self::assertFalse($zip->locateName('data/cache/twig/x.php'), 'caches are left out');
        $zip->close();

        file_put_contents($dir . '/data/sites/a/content/page.md', 'v2');
        file_put_contents($dir . '/data/sites/a/content/new.md', 'new');
        file_put_contents($dir . '/config/sites.xml', '<sites><site id="x"/></sites>');
        $safety = $b->restore($r['file']);
        self::assertSame('v1', file_get_contents($dir . '/data/sites/a/content/page.md'));
        self::assertFileDoesNotExist($dir . '/data/sites/a/content/new.md');
        self::assertSame('<sites/>', file_get_contents($dir . '/config/sites.xml'));
        self::assertNotNull($b->path($safety), 'safety backup kept');
        self::assertNull($b->path('../../etc/passwd'));

        self::assertFalse($b->isDue());
        $b->saveSchedule('daily', 2);
        self::assertTrue($b->isDue());
        $b->runIfDue();
        self::assertFalse($b->isDue());
        self::assertSame('daily', $b->schedule()['interval']);
        self::assertStringEndsWith('-auto.zip', $b->schedule()['last_file']);
        self::assertSame(0, $b->prune(2));
    }

    public function testApiTokens(): void
    {
        $dir = $this->makeTmp();
        $s = new ApiTokenStore($dir . '/api-tokens.json');
        $t = $s->create('CI', 'write', 'boss', 30);
        self::assertMatchesRegularExpression('/^pdocu_[0-9a-f]{8}_[A-Za-z0-9_-]{32}$/', $t['token']);
        self::assertStringNotContainsString($t['token'], (string)file_get_contents($dir . '/api-tokens.json'), 'only the hash is stored');
        self::assertSame(['id' => $t['id'], 'name' => 'CI', 'scope' => 'write'], $s->verify($t['token']));
        self::assertNull($s->verify($t['token'] . 'x'));
        self::assertNull($s->verify('pdocu_' . $t['id'] . '_wrongwrongwrongwrongwrongwrong12'));
        self::assertNotSame('', $s->all()[$t['id']]['last_used']);
        $s->revoke($t['id']);
        self::assertNull($s->verify($t['token']));
    }

    public function testOidcIdTokenValidation(): void
    {
        $dir = $this->makeTmp();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + self::sslConfig());
        $det = openssl_pkey_get_details($key);
        $jwk = ['kty' => 'RSA', 'kid' => 'k1', 'use' => 'sig', 'n' => Oidc::b64url($det['rsa']['n']), 'e' => Oidc::b64url($det['rsa']['e'])];
        // the JWK → PEM conversion gives the same key
        self::assertSame(trim($det['key']), trim(Oidc::rsaPem($jwk['n'], $jwk['e'])));

        Http::$transport = static function (string $m, string $url) use ($jwk) {
            return match (true) {
                str_ends_with($url, '/.well-known/openid-configuration') => ['status' => 200, 'headers' => [], 'body' => json_encode([
                    'issuer' => 'https://idp.example/realms/x', 'authorization_endpoint' => 'https://idp.example/auth',
                    'token_endpoint' => 'https://idp.example/token', 'jwks_uri' => 'https://idp.example/certs'])],
                $url === 'https://idp.example/certs' => ['status' => 200, 'headers' => [], 'body' => json_encode(['keys' => [$jwk]])],
                default => ['status' => 404, 'headers' => [], 'body' => ''],
            };
        };
        $oidc = new Oidc(['enabled' => true, 'issuer' => 'https://idp.example/realms/x', 'client_id' => 'pdocu', 'groups_claim' => 'roles'], $dir);
        $a = $oidc->authorization('https://docs.example/signin/oidc/callback');
        self::assertStringStartsWith('https://idp.example/auth?response_type=code&client_id=pdocu', $a['url']);
        self::assertStringContainsString('code_challenge_method=S256', $a['url']);

        $sign = static function (array $claims) use ($key): string {
            $h = Oidc::b64url(json_encode(['alg' => 'RS256', 'kid' => 'k1', 'typ' => 'JWT']));
            $p = Oidc::b64url(json_encode($claims));
            openssl_sign($h . '.' . $p, $sig, $key, OPENSSL_ALGO_SHA256);
            return $h . '.' . $p . '.' . Oidc::b64url($sig);
        };
        $now = 1_800_000_000;
        $claims = ['iss' => 'https://idp.example/realms/x', 'aud' => 'pdocu', 'exp' => $now + 300, 'iat' => $now, 'nonce' => 'n1',
            'sub' => '42', 'preferred_username' => 'Jane.Doe@corp.example', 'name' => 'Jane Doe', 'roles' => ['Docs-Editors']];
        $ok = $oidc->verifyIdToken($sign($claims), 'n1', $now);
        $id = $oidc->identity($ok);
        self::assertSame('Jane.Doe', $id['name'], 'domain stripped');
        self::assertSame(['Docs-Editors'], $id['groups']);
        self::assertSame('Jane Doe', $id['display']);

        foreach ([
            'nonce' => [['nonce' => 'other'], 'nonce'],
            'audience' => [['aud' => 'someone-else'], 'audience'],
            'issuer' => [['iss' => 'https://evil.example'], 'issuer'],
            'expired' => [['exp' => $now - 1000], 'expired'],
        ] as [$change, $msg]) {
            try {
                $oidc->verifyIdToken($sign($change + $claims), 'n1', $now);
                self::fail("accepted a token with a wrong $msg");
            } catch (\RuntimeException $e) {
                self::assertStringContainsString($msg, $e->getMessage());
            }
        }
        $tampered = explode('.', $sign($claims));
        $tampered[1] = Oidc::b64url(json_encode(['preferred_username' => 'admin'] + $claims));
        $this->expectExceptionMessage('signature');
        $oidc->verifyIdToken(implode('.', $tampered), 'n1', $now);
    }

    public function testSamlSettingsAndMetadata(): void
    {
        $dir = $this->makeTmp();
        $cert = "-----BEGIN CERTIFICATE-----\nMIIC+zCCAeOgAwIBAgIJAL\n abc= \n-----END CERTIFICATE-----";
        self::assertSame('MIIC+zCCAeOgAwIBAgIJALabc=', Saml::cleanCert($cert));
        $s = new Saml(['enabled' => true, 'idp_sso_url' => 'https://adfs.example/adfs/ls/', 'idp_entity_id' => 'http://adfs.example/trust',
            'idp_cert' => Saml::cleanCert(self::selfSignedCert())], $dir . '/saml-requests.json');
        self::assertTrue($s->enabled());
        $meta = $s->metadata('https://docs.example');
        self::assertStringContainsString('entityID="https://docs.example/saml/metadata"', $meta);
        self::assertStringContainsString('Location="https://docs.example/saml/acs"', $meta);
        $url = $s->loginUrl('https://docs.example', '/p/guide');
        self::assertStringStartsWith('https://adfs.example/adfs/ls/?SAMLRequest=', $url);
        self::assertStringContainsString('RelayState=%2Fp%2Fguide', $url);
        self::assertCount(1, json_decode((string)file_get_contents($dir . '/saml-requests.json'), true), 'request id remembered');
        // a response that answers no request of ours is refused before any processing
        $_POST['SAMLResponse'] = base64_encode('<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" ID="_x" InResponseTo="ONELOGIN_unknown_request_1"/>');
        try {
            $s->finish('https://docs.example');
            self::fail('unsolicited response accepted');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Unknown or expired', $e->getMessage());
        } finally {
            unset($_POST['SAMLResponse']);
        }
    }

    /** OpenSSL on Windows (XAMPP) needs its openssl.cnf to create keys. */
    private static function sslConfig(): array
    {
        foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', 'C:/xampp/apache/conf/openssl.cnf'] as $c) {
            if ($c !== '' && is_file($c)) {
                return ['config' => $c];
            }
        }
        return [];
    }

    private static function selfSignedCert(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048] + self::sslConfig());
        $csr = openssl_csr_new(['commonName' => 'idp.example'], $key, self::sslConfig());
        $x = openssl_csr_sign($csr, null, $key, 30, self::sslConfig());
        openssl_x509_export($x, $pem);
        return $pem;
    }

    public function testGitSyncPushAndPull(): void
    {
        if (!GitSync::available()) {
            self::markTestSkipped('git not installed');
        }
        $dir = $this->makeTmp();
        $remote = $dir . '/remote.git';
        exec('git init --bare --quiet ' . escapeshellarg($remote));
        $repo = new PageRepository($dir . '/site/content');
        $history = new HistoryStore($dir . '/site/history');
        $index = new SearchIndex($dir . '/site/index.json');
        $writer = new PageWriter($repo, $history, $index);
        $d = new Descriptor();
        $d->title = 'Guide';
        $writer->commit(new Page('guide', "# Guide\n\nv1\n", $d), 'ann');

        $git = new GitSync($dir . '/site', $repo, $history, $index);
        self::assertFalse(GitSync::validRemote('ext::sh -c touch% /tmp/pwned'));
        self::assertFalse(GitSync::validRemote('-uhttps://x'));
        self::assertTrue(GitSync::validRemote('https://github.com/acme/docs.git'));
        self::assertTrue(GitSync::validRemote('git@gitlab.example.com:docs/erp.git'));
        $url = 'file:///' . ltrim(str_replace('\\', '/', $remote), '/');
        $git->saveSettings(['enabled' => true, 'remote' => $url, 'branch' => 'main', 'mode' => 'sync', 'auto' => 'save']);
        $r = $git->run('test');
        self::assertTrue($r['ok'], $r['message']);
        self::assertTrue($r['pushed']);

        // somebody changes the page in Git
        $clone = $dir . '/clone';
        exec('git clone --quiet -b main ' . escapeshellarg($url) . ' ' . escapeshellarg($clone) . ' 2>&1');
        file_put_contents($clone . '/guide.md', "# Guide\n\nv2 from git\n");
        exec('git -C ' . escapeshellarg($clone) . ' -c user.name=bob -c user.email=b@x commit --quiet -am "edit" && git -C ' . escapeshellarg($clone) . ' push --quiet origin HEAD:main 2>&1');

        $r = $git->run('test');
        self::assertTrue($r['ok'], $r['message']);
        self::assertSame(1, $r['pulled']);
        self::assertStringContainsString('v2 from git', $repo->load('guide')->markdown);
        self::assertCount(2, $history->list('guide'), 'history entry for the change from Git');
        self::assertNotEmpty($git->log());
        self::assertTrue($git->settings()['last']['ok']);
    }
}
