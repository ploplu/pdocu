<?php
declare(strict_types=1);

namespace Pdocu\Update;

/**
 * Minimal GitHub REST client for the updater: resolve a branch/tag/release to a commit,
 * list the commits between two versions and download a source archive.
 * A token is only needed for private repositories (fine-grained token, "Contents: read").
 */
final class GitHub
{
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
     * @return array{ref:string,sha:string,date:string,message:string}
     */
    public function resolve(string $ref): array
    {
        if ($ref === 'release') {
            $rel = $this->json('/releases/latest');
            $ref = (string)($rel['tag_name'] ?? '');
            if ($ref === '') {
                throw new UpdateException('The repository has no published release.');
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
        ];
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
        [$status, $body] = $this->request('/zipball/' . rawurlencode($sha), 'application/vnd.github+json');
        if ($status !== 200 || !str_starts_with($body, "PK")) {
            throw new UpdateException($this->errorText($status, $body, 'download'));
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

    /** @return array{0:int,1:string} status 0 = network error (body = message) */
    private static function defaultTransport(string $url, array $headers): array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,      // zipball → codeload.github.com (signed URL, no token sent there)
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 120,
            ]);
            $body = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            return $body === false ? [0, $err] : [$status, (string)$body];
        }
        $ctx = stream_context_create(['http' => [
            'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'timeout' => 120, 'follow_location' => 1,
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            return [0, error_get_last()['message'] ?? 'request failed (is ext-openssl enabled?)'];
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {    // last status line wins (after redirects)
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) {
                $status = (int)$m[1];
            }
        }
        return [$status, $body];
    }
}
