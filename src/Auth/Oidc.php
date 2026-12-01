<?php
declare(strict_types=1);

namespace Pdocu\Auth;

use Pdocu\Util\AtomicFile;
use Pdocu\Util\Http;

/**
 * OpenID Connect sign-in (authorization code flow with PKCE) — Microsoft Entra ID, Keycloak,
 * Google, Okta, Authentik … The ID token's signature (RS256/384/512 from the provider's JWKS),
 * issuer, audience, expiry and nonce are checked. Groups from a claim map to site roles like
 * directory groups do.
 *
 * Config "oidc": enabled, label, issuer, client_id, client_secret, scopes, username_claim,
 * groups_claim, strip_domain.
 */
final class Oidc
{
    private const ALGS = ['RS256' => OPENSSL_ALGO_SHA256, 'RS384' => OPENSSL_ALGO_SHA384, 'RS512' => OPENSSL_ALGO_SHA512];

    public function __construct(private readonly array $config, private readonly string $cacheDir)
    {
    }

    public function enabled(): bool
    {
        return !empty($this->config['enabled']) && $this->issuer() !== '' && (string)($this->config['client_id'] ?? '') !== '';
    }

    public function label(): string
    {
        $l = trim((string)($this->config['label'] ?? ''));
        return $l !== '' ? $l : 'Single sign-on';
    }

    private function issuer(): string
    {
        return rtrim(trim((string)($this->config['issuer'] ?? '')), '/');
    }

    /** Provider metadata (.well-known/openid-configuration), cached for an hour. */
    public function discovery(bool $fresh = false): array
    {
        $file = $this->cacheDir . '/oidc-' . md5($this->issuer()) . '.json';
        if (!$fresh && is_file($file) && filemtime($file) > time() - 3600) {
            $d = json_decode((string)AtomicFile::read($file), true);
            if (is_array($d)) {
                return $d;
            }
        }
        $d = Http::json('GET', $this->issuer() . '/.well-known/openid-configuration');
        if (!is_array($d) || !isset($d['authorization_endpoint'], $d['token_endpoint'], $d['jwks_uri'])) {
            throw new \RuntimeException('OpenID provider metadata could not be read from ' . $this->issuer());
        }
        AtomicFile::ensureDir($this->cacheDir);
        AtomicFile::write($file, (string)json_encode($d));
        return $d;
    }

    /**
     * @return array{url:string,state:string,nonce:string,verifier:string}
     */
    public function authorization(string $redirectUri): array
    {
        $d = $this->discovery();
        $state = self::random();
        $nonce = self::random();
        $verifier = self::random(48);
        $scopes = trim((string)($this->config['scopes'] ?? '')) ?: 'openid profile email';
        if (!preg_match('/\bopenid\b/', $scopes)) {
            $scopes = 'openid ' . $scopes;
        }
        $q = http_build_query([
            'response_type' => 'code',
            'client_id' => (string)$this->config['client_id'],
            'redirect_uri' => $redirectUri,
            'scope' => $scopes,
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::b64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
        $sep = str_contains((string)$d['authorization_endpoint'], '?') ? '&' : '?';
        return ['url' => $d['authorization_endpoint'] . $sep . $q, 'state' => $state, 'nonce' => $nonce, 'verifier' => $verifier];
    }

    /**
     * Exchanges the code and validates the ID token.
     * @return array{name:string,display:string,email:string,groups:list<string>,claims:array}
     */
    public function finish(string $code, string $redirectUri, string $verifier, string $nonce): array
    {
        $d = $this->discovery();
        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => (string)$this->config['client_id'],
            'code_verifier' => $verifier,
        ];
        $secret = (string)($this->config['client_secret'] ?? '');
        $headers = ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'];
        if ($secret !== '') {
            $form['client_secret'] = $secret;
        }
        $r = Http::request('POST', (string)$d['token_endpoint'], $headers, http_build_query($form, '', '&'), 15);
        $tok = json_decode($r['body'], true);
        if ($r['status'] !== 200 || !is_array($tok) || !is_string($tok['id_token'] ?? null)) {
            $err = is_array($tok) ? (string)($tok['error_description'] ?? $tok['error'] ?? '') : '';
            throw new \RuntimeException('Token request failed (HTTP ' . $r['status'] . ($err !== '' ? ': ' . $err : '') . ')');
        }
        $claims = $this->verifyIdToken($tok['id_token'], $nonce);
        // some providers send groups / names only from the userinfo endpoint
        $groupsClaim = trim((string)($this->config['groups_claim'] ?? '')) ?: 'groups';
        if (!isset($claims[$groupsClaim]) && isset($d['userinfo_endpoint'], $tok['access_token'])) {
            $info = Http::json('GET', (string)$d['userinfo_endpoint'], ['Authorization' => 'Bearer ' . $tok['access_token']]);
            if (is_array($info) && ($info['sub'] ?? null) === ($claims['sub'] ?? null)) {
                $claims += $info;
            }
        }
        return $this->identity($claims);
    }

    /** @return array{name:string,display:string,email:string,groups:list<string>,claims:array} */
    public function identity(array $claims): array
    {
        $claimName = trim((string)($this->config['username_claim'] ?? '')) ?: 'preferred_username';
        $name = (string)($claims[$claimName] ?? $claims['preferred_username'] ?? $claims['email'] ?? $claims['sub'] ?? '');
        if (($this->config['strip_domain'] ?? true) && str_contains($name, '@')) {
            $name = strstr($name, '@', true);
        }
        if (str_contains($name, '\\')) {
            $name = substr($name, strrpos($name, '\\') + 1);
        }
        $groupsClaim = trim((string)($this->config['groups_claim'] ?? '')) ?: 'groups';
        $groups = $claims[$groupsClaim] ?? [];
        $groups = is_array($groups) ? array_values(array_filter(array_map('strval', $groups), 'strlen')) : (is_string($groups) ? [$groups] : []);
        return [
            'name' => $name,
            'display' => (string)($claims['name'] ?? ''),
            'email' => (string)($claims['email'] ?? ''),
            'groups' => array_slice($groups, 0, 500),
            'claims' => $claims,
        ];
    }

    /** @return array<string,mixed> the verified claims */
    public function verifyIdToken(string $jwt, string $nonce, ?int $now = null): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new \RuntimeException('Malformed ID token');
        }
        $header = json_decode(self::b64urlDecode($parts[0]), true);
        $claims = json_decode(self::b64urlDecode($parts[1]), true);
        if (!is_array($header) || !is_array($claims)) {
            throw new \RuntimeException('Malformed ID token');
        }
        $alg = (string)($header['alg'] ?? '');
        if (!isset(self::ALGS[$alg])) {
            throw new \RuntimeException('Unsupported ID token algorithm: ' . $alg);
        }
        $key = $this->key((string)($header['kid'] ?? ''));
        $ok = openssl_verify($parts[0] . '.' . $parts[1], self::b64urlDecode($parts[2]), $key, self::ALGS[$alg]);
        if ($ok !== 1) {
            throw new \RuntimeException('ID token signature invalid');
        }
        $now ??= time();
        $leeway = 120;
        $iss = $this->discovery()['issuer'] ?? $this->issuer();
        if (rtrim((string)($claims['iss'] ?? ''), '/') !== rtrim((string)$iss, '/')) {
            throw new \RuntimeException('ID token issuer mismatch');
        }
        $aud = (array)($claims['aud'] ?? []);
        if (!in_array((string)$this->config['client_id'], $aud, true)) {
            throw new \RuntimeException('ID token audience mismatch');
        }
        if ((int)($claims['exp'] ?? 0) < $now - $leeway || (isset($claims['nbf']) && (int)$claims['nbf'] > $now + $leeway)) {
            throw new \RuntimeException('ID token expired');
        }
        if (!hash_equals($nonce, (string)($claims['nonce'] ?? ''))) {
            throw new \RuntimeException('ID token nonce mismatch');
        }
        return $claims;
    }

    /** Public key (PEM) of the provider for a key id; the key set is re-read once for unknown ids. */
    private function key(string $kid): \OpenSSLAsymmetricKey
    {
        $uri = (string)$this->discovery()['jwks_uri'];
        $file = $this->cacheDir . '/jwks-' . md5($uri) . '.json';
        foreach ([false, true] as $fresh) {
            $jwks = (!$fresh && is_file($file) && filemtime($file) > time() - 86400) ? json_decode((string)AtomicFile::read($file), true) : null;
            if (!is_array($jwks)) {
                $jwks = Http::json('GET', $uri);
                if (!is_array($jwks)) {
                    throw new \RuntimeException('Signing keys could not be read from ' . $uri);
                }
                AtomicFile::ensureDir($this->cacheDir);
                AtomicFile::write($file, (string)json_encode($jwks));
            }
            foreach ((array)($jwks['keys'] ?? []) as $k) {
                if (($k['kty'] ?? '') === 'RSA' && ($kid === '' || ($k['kid'] ?? '') === $kid) && ($k['use'] ?? 'sig') === 'sig') {
                    $pem = self::rsaPem((string)$k['n'], (string)$k['e']);
                    $key = openssl_pkey_get_public($pem);
                    if ($key !== false) {
                        return $key;
                    }
                }
            }
            if ($fresh) {
                break;
            }
            @unlink($file);
        }
        throw new \RuntimeException('No signing key for the ID token (kid ' . $kid . ')');
    }

    /** RSA public key (modulus, exponent from a JWK) as PEM. */
    public static function rsaPem(string $n, string $e): string
    {
        $mod = self::b64urlDecode($n);
        $exp = self::b64urlDecode($e);
        if (ord($mod[0]) > 0x7f) {
            $mod = "\x00" . $mod;
        }
        if (ord($exp[0]) > 0x7f) {
            $exp = "\x00" . $exp;
        }
        $seq = self::der(0x02, $mod) . self::der(0x02, $exp);
        $rsa = self::der(0x30, $seq);
        $algo = self::der(0x30, self::der(0x06, "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01") . "\x05\x00");
        $spki = self::der(0x30, $algo . self::der(0x03, "\x00" . $rsa));
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function der(int $tag, string $data): string
    {
        $len = strlen($data);
        if ($len < 0x80) {
            return chr($tag) . chr($len) . $data;
        }
        $l = ltrim(pack('N', $len), "\x00");
        return chr($tag) . chr(0x80 | strlen($l)) . $l . $data;
    }

    public static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function b64urlDecode(string $s): string
    {
        return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
    }

    private static function random(int $bytes = 24): string
    {
        return self::b64url(random_bytes($bytes));
    }
}
