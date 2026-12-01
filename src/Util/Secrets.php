<?php
declare(strict_types=1);

namespace Pdocu\Util;

/**
 * Encrypts small secrets at rest (MFA keys, the AD service account password), so a copy of
 * data/ or a leaked settings file alone does not reveal them. The key lives in its own file
 * (config/secret.key, created on first use) — keep it out of backups that leave the server.
 *
 * Format: "enc:s1:<base64>" (libsodium secretbox) or "enc:o1:<base64>" (OpenSSL AES-256-GCM).
 */
final class Secrets
{
    private ?string $key = null;

    /** @param list<string> $keyFiles first existing one is used; new keys go to the first writable location */
    public function __construct(private readonly array $keyFiles)
    {
    }

    public function encrypt(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        $key = $this->key();
        if (function_exists('sodium_crypto_secretbox')) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            return 'enc:s1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
        }
        if (function_exists('openssl_encrypt')) {
            $iv = random_bytes(12);
            $tag = '';
            $c = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            if ($c !== false) {
                return 'enc:o1:' . base64_encode($iv . $tag . $c);
            }
        }
        return 'plain:' . $plain;    // neither sodium nor openssl: still works, unprotected
    }

    /** @return string '' when the value cannot be decrypted (other key, damaged) */
    public function decrypt(string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (str_starts_with($value, 'plain:')) {
            return substr($value, 6);
        }
        if (!preg_match('/^enc:(s1|o1):([A-Za-z0-9+\/=]+)$/', $value, $m)) {
            return '';
        }
        $raw = base64_decode($m[2], true);
        if ($raw === false) {
            return '';
        }
        $key = $this->key();
        if ($m[1] === 's1' && function_exists('sodium_crypto_secretbox_open')) {
            $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
            if (strlen($raw) <= $n) {
                return '';
            }
            $p = sodium_crypto_secretbox_open(substr($raw, $n), substr($raw, 0, $n), $key);
            return $p === false ? '' : $p;
        }
        if ($m[1] === 'o1' && function_exists('openssl_decrypt') && strlen($raw) > 28) {
            $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
            return $p === false ? '' : $p;
        }
        return '';
    }

    public static function isEncrypted(string $value): bool
    {
        return str_starts_with($value, 'enc:') || str_starts_with($value, 'plain:');
    }

    private function key(): string
    {
        if ($this->key !== null) {
            return $this->key;
        }
        foreach ($this->keyFiles as $f) {
            $hex = trim((string)@file_get_contents($f));
            if (preg_match('/^[0-9a-f]{64}$/', $hex)) {
                return $this->key = (string)hex2bin($hex);
            }
        }
        $key = random_bytes(32);
        foreach ($this->keyFiles as $f) {
            try {
                AtomicFile::write($f, bin2hex($key) . "\n");
                @chmod($f, 0600);
                return $this->key = $key;
            } catch (\Throwable) {
                // not writable: try the next location
            }
        }
        throw new \RuntimeException('Cannot store the encryption key (config/secret.key): folder not writable');
    }
}
