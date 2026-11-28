<?php
declare(strict_types=1);

namespace Pdocu\Auth;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Detects the username delivered by the web server:
 *  - IIS Windows Authentication: AUTH_USER / LOGON_USER / REMOTE_USER ("CORP\jdoe")
 *  - Apache mod_auth_gssapi / mod_auth_kerb / basic auth: REMOTE_USER ("jdoe@CORP.LU")
 *  - nginx / reverse proxy SSO: trusted header (only from configured proxy IPs)
 *  - session: identity remembered after visiting /login (IIS mixed anonymous + Windows auth)
 */
final class UserResolver
{
    /** @param array<string,mixed> $config the "auth" config section */
    public function __construct(private readonly array $config)
    {
    }

    public function resolve(ServerRequestInterface $request): User
    {
        $server = $request->getServerParams();
        foreach ((array)($this->config['sources'] ?? ['server', 'proxy', 'session']) as $source) {
            // Local account signed in through the sign-in form (validated in AuthMiddleware).
            if ($source === 'session' && is_string($_SESSION['pdocu_local'] ?? null) && $_SESSION['pdocu_local'] !== '') {
                $name = $_SESSION['pdocu_local'];
                return new User($name, '', $name, 'local');
            }
            $raw = match ($source) {
                'server' => $this->fromServer($server),
                'proxy' => $this->fromProxy($request, $server),
                'session' => is_string($_SESSION['pdocu_user'] ?? null) ? $_SESSION['pdocu_user'] : null,
                default => null,
            };
            if ($raw !== null && trim($raw) !== '') {
                return $this->normalize($raw, $source);
            }
        }
        // Simulated user for development — only honoured by PHP's built-in dev server,
        // so a forgotten setting can never open a production installation.
        $dev = $this->config['dev_user'] ?? null;
        if (is_string($dev) && $dev !== '' && PHP_SAPI === 'cli-server') {
            return $this->normalize($dev, 'dev');
        }
        return User::anonymous();
    }

    /** @param array<string,mixed> $server */
    public function fromServer(array $server): ?string
    {
        foreach ((array)($this->config['server_vars'] ?? ['REMOTE_USER', 'AUTH_USER', 'LOGON_USER', 'REDIRECT_REMOTE_USER']) as $var) {
            if (!empty($server[$var]) && is_string($server[$var])) {
                return $server[$var];
            }
        }
        return null;
    }

    /** @param array<string,mixed> $server */
    private function fromProxy(ServerRequestInterface $request, array $server): ?string
    {
        $header = (string)($this->config['proxy_header'] ?? '');
        $trusted = (array)($this->config['trusted_proxies'] ?? []);
        if ($header === '' || $trusted === []) {
            return null;
        }
        $remote = (string)($server['REMOTE_ADDR'] ?? '');
        if (!in_array($remote, $trusted, true)) {
            return null;
        }
        $value = $request->getHeaderLine($header);
        return $value !== '' ? $value : null;
    }

    public function normalize(string $raw, string $source): User
    {
        $raw = trim($raw);
        $domain = '';
        $name = $raw;
        if (str_contains($raw, '\\')) {
            [$domain, $name] = explode('\\', $raw, 2);
        } elseif (str_contains($raw, '@')) {
            [$name, $domain] = explode('@', $raw, 2);
        }
        $stripDomain = (bool)($this->config['strip_domain'] ?? true);
        $id = $stripDomain ? $name : ($domain !== '' ? $domain . '\\' . $name : $name);
        $id = mb_strtolower(trim($id));
        // Keep identifiers safe for file names / XML.
        $id = preg_replace('/[^\p{L}\p{N}._\-\\\\$ ]/u', '', $id) ?? '';
        return new User($id, $domain, $raw, $source);
    }
}
