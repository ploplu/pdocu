<?php
declare(strict_types=1);

namespace Pdocu\Update;

/**
 * Minimal GitHub REST client for the updater: resolve a branch/tag/release to a commit,
 * find the release package (ZIP with vendor/), list the commits between two versions, download.
 * A token is only needed for private repositories (fine-grained token, "Contents: read").
 */
final class GitHub
{
    /** Release asset that holds the ready-to-run package (program + vendor/) */
    public const PACKAGE_PATTERN = '/^pdocu-[0-9A-Za-z.+-]+\.zip$/';

    /** @var \Closure(string $url, array<string> $headers): array{0:int,1:string} */
    private \Closure $transport;

    public function __construct(
        private readonly string $repo,
        private readonly ?string $token = null,
        ?\Closure $transport = null,
        private readonly string $api = 'https://api.github.com',
    ) {
        if (!preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~', $repo)) {
            throw new UpdateException("Invalid repository \"$repo\" (expected owner/name).");
        }
        $this->transport = $transport ?? self::defaultTransport(...);
    }

    public function repo(): string
    {
        return $this->repo;
    }

    /**
     * Commit a ref points to. $ref: branch, tag, commit SHA or "release" (newest published release).
     * For a release (or a tag with a release) the release package is returned too, if one is attached.
     * @return array{ref:string,sha:string,date:string,message:string,package:?array{id:int,name:string,size:int,digest:?string}}
     */
    public function resolve(string $ref): array
    {
        $release = null;
        if ($ref === 'release') {
            $release = $this->json('/releases/latest');
            $ref = (string)($release['tag_name'] ?? '');
            if ($ref === '') {
                throw new UpdateException('The repository has no published release.');
            }
        } elseif (preg_match('/^v?\d+\.\d+/', $ref)) {
            try {
                $release = $this->json('/releases/tags/' . rawurlencode($ref));
            } catch (UpdateException) {
                $release = null;                    // a plain tag without a release
            }
        }
        $c = $this->json('/commits/' . rawurlencode($ref));
        $sha = (string)($c['sha'] ?? '');
        if (!preg_match('/^[0-9a-f]{40}$/', $sha)) {
            throw new UpdateException("GitHub returned no commit for \"$ref\".");
        }
        return [
            'ref' => $ref,
            'sha' => $sha,
            'date' => (string)($c['commit']['committer']['date'] ?? ''),
            'message' => self::firstLine((string)($c['commit']['message'] ?? '')),
            'package' => $release !== null ? self::package((array)($release['assets'] ?? [])) : null,
        ];
    }

    /** @return ?array{id:int,name:string,size:int,digest:?string} */
    private static function package(array $assets): ?array
    {
        foreach ($assets as $a) {
            $name = (string)($a['name'] ?? '');
            if (preg_match(self::PACKAGE_PATTERN, $name) && ($a['state'] ?? 'uploaded') === 'uploaded') {
                $digest = (string)($a['digest'] ?? '');
                return ['id' => (int)($a['id'] ?? 0), 'name' => $name, 'size' => (int)($a['size'] ?? 0),
                    'digest' => preg_match('/^sha256:([0-9a-f]{64})$/', $digest, $m) ? $m[1] : null];
            }
        }
        return null;
    }

    /**
     * Commits after $base up to $head (newest first, at most 100).
     * @return array{ahead:int,behind:int,commits:list<array{sha:string,date:string,author:string,message:string}>}
     */
    public function compare(string $base, string $head): array
    {
        $r = $this->json('/compare/' . rawurlencode($base) . '...' . rawurlencode($head) . '?per_page=100');
        $commits = [];
        foreach ((array)($r['commits'] ?? []) as $c) {
            $commits[] = [
                'sha' => (string)($c['sha'] ?? ''),
                'date' => (string)($c['commit']['committer']['date'] ?? ''),
                'author' => (string)($c['commit']['author']['name'] ?? ''),
                'message' => self::firstLine((string)($c['commit']['message'] ?? '')),
            ];
        }
        return ['ahead' => (int)($r['ahead_by'] ?? count($commits)), 'behind' => (int)($r['behind_by'] ?? 0),
            'commits' => array_reverse($commits)];
    }

    /** Content of one file at a commit (e.g. VERSION). */
    public function file(string $path, string $sha): string
    {
        [$status, $body] = $this->request('/contents/' . implode('/', array_map('rawurlencode', explode('/', $path)))
            . '?ref=' . rawurlencode($sha), 'application/vnd.github.raw+json');
        if ($status !== 200) {
            throw new UpdateException($this->errorText($status, $body, $path));
        }
        return $body;
    }

    /** ZIP archive of the repository at a commit (one top-level folder "owner-repo-sha/"). */
    public function zipball(string $sha): string
    {
        return $this->zip($this->request('/zipball/' . rawurlencode($sha), 'application/vnd.github+json'), 'download');
    }

    /** A release asset (the package). The SHA-256 digest is checked when GitHub provides one. */
    public function asset(array $package): string
    {
        $body = $this->zip($this->request('/releases/assets/' . (int)$package['id'], 'application/octet-stream'), $package['name']);
        if (!empty($package['digest']) && !hash_equals((string)$package['digest'], hash('sha256', $body))) {
            throw new UpdateException("The downloaded {$package['name']} does not match its SHA-256 digest.");
        }
        return $body;
    }

    /** @param array{0:int,1:string} $r */
    private function zip(array $r, string $what): string
    {
        [$status, $body] = $r;
        if ($status !== 200 || !str_starts_with($body, "PK")) {
            throw new UpdateException($this->errorText($status, $body, $what));
        }
        return $body;
    }

    private function json(string $path): array
    {
        [$status, $body] = $this->request($path, 'application/vnd.github+json');
        $data = json_decode($body, true);
        if ($status !== 200 || !is_array($data)) {
            throw new UpdateException($this->errorText($status, $body, $path));
        }
        return $data;
    }

    /** @return array{0:int,1:string} */
    private function request(string $path, string $accept): array
    {
        $headers = ['Accept: ' . $accept, 'User-Agent: pdocu-updater', 'X-GitHub-Api-Version: 2022-11-28'];
        if ($this->token !== null && $this->token !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }
        return ($this->transport)($this->api . '/repos/' . $this->repo . $path, $headers);
    }

    private function errorText(int $status, string $body, string $what): string
    {
        $msg = (string)(json_decode($body, true)['message'] ?? '');
        return match (true) {
            $status === 0 => "Cannot reach GitHub: $body",
            $status === 401 => 'GitHub rejected the token (401) — check updater.token / PDOCU_GITHUB_TOKEN.',
            $status === 404 && ($this->token ?? '') === '' =>
                "Repository {$this->repo} not found (404). For a private repository set updater.token or PDOCU_GITHUB_TOKEN.",
            $status === 404 => "Not found on GitHub (404): {$this->repo} $what — does the token have access to the repository?",
            $status === 403 || $status === 429 => "GitHub refused the request ($status): $msg",
            default => "GitHub error $status" . ($msg !== '' ? ": $msg" : ''),
        };
    }

    private static function firstLine(string $s): string
    {
        return trim(strtok($s, "\n") ?: '');
    }

    /**
     * HTTPS GET that follows redirects itself: downloads are redirected to other hosts
     * (codeload / objects.githubusercontent.com) with signed URLs — the token must not go there.
     * @return array{0:int,1:string} status 0 = network error (body = message)
     */
    private static function defaultTransport(string $url, array $headers): array
    {
        $host = parse_url($url, PHP_URL_HOST);
        for ($hop = 0; $hop < 6; $hop++) {
            if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
                return [0, "refusing a non-HTTPS URL: $url"];
            }
            if (parse_url($url, PHP_URL_HOST) !== $host) {
                $headers = array_values(array_filter($headers, fn($h) => stripos($h, 'Authorization:') !== 0));
            }
            [$status, $body, $location] = self::fetch($url, $headers);
            if ($status >= 300 && $status < 400 && $location !== '') {
                $url = str_starts_with($location, '/')
                    ? parse_url($url, PHP_URL_SCHEME) . '://' . parse_url($url, PHP_URL_HOST) . $location
                    : $location;
                continue;
            }
            return [$status, $body];
        }
        return [0, 'too many redirects'];
    }

    /** @return array{0:int,1:string,2:string} status, body, Location header */
    private static function fetch(string $url, array $headers): array
    {
        if (function_exists('curl_init')) {
            $location = '';
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 300,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$location): int {
                    if (stripos($line, 'Location:') === 0) {
                        $location = trim(substr($line, 9));
                    }
                    return strlen($line);
                },
            ]);
            $body = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            return $body === false ? [0, $err, ''] : [$status, (string)$body, $location];
        }
        $ctx = stream_context_create(['http' => [
            'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'timeout' => 300, 'follow_location' => 0,
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            return [0, error_get_last()['message'] ?? 'request failed (is ext-openssl enabled?)', ''];
        }
        $status = 0;
        $location = '';
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) {
                $status = (int)$m[1];
            } elseif (stripos($h, 'Location:') === 0) {
                $location = trim(substr($h, 9));
            }
        }
        return [$status, $body, $location];
    }
}
