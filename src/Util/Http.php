<?php
declare(strict_types=1);

namespace Pdocu\Util;

/**
 * Minimal HTTP client (cURL when available, else PHP streams) for server-to-server calls:
 * OpenID Connect discovery / token requests, the PlantUML server.
 */
final class Http
{
    /** @var (callable(string,string,array,?string,int):array)|null replaced in tests */
    public static $transport = null;

    /**
     * @param array<string,string> $headers
     * @return array{status:int,body:string,headers:array<string,string>}
     */
    public static function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 10): array
    {
        if (self::$transport !== null) {
            return (self::$transport)($method, $url, $headers, $body, $timeout);
        }
        if (!preg_match('#^https?://#i', $url)) {
            return ['status' => 0, 'body' => '', 'headers' => []];
        }
        $headers += ['User-Agent' => 'pdocu', 'Accept' => '*/*'];
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $respHeaders = [];
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
                CURLOPT_HTTPHEADER => $lines,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $h) use (&$respHeaders) {
                    if (str_contains($h, ':')) {
                        [$k, $v] = explode(':', $h, 2);
                        $respHeaders[strtolower(trim($k))] = trim($v);
                    }
                    return strlen($h);
                },
            ]);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
            $out = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            return ['status' => $out === false ? 0 : $status, 'body' => is_string($out) ? $out : '', 'headers' => $respHeaders];
        }
        $ctx = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $lines),
            'content' => $body ?? '',
            'timeout' => $timeout,
            'ignore_errors' => true,
            'follow_location' => 1,
            'max_redirects' => 3,
        ]]);
        $out = @file_get_contents($url, false, $ctx);
        $status = 0;
        $respHeaders = [];
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int)$m[1];
            } elseif (str_contains($h, ':')) {
                [$k, $v] = explode(':', $h, 2);
                $respHeaders[strtolower(trim($k))] = trim($v);
            }
        }
        return ['status' => $status, 'body' => is_string($out) ? $out : '', 'headers' => $respHeaders];
    }

    /** @return array<mixed>|null decoded JSON of a successful response */
    public static function json(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 10): ?array
    {
        $r = self::request($method, $url, $headers + ['Accept' => 'application/json'], $body, $timeout);
        if ($r['status'] < 200 || $r['status'] >= 300) {
            return null;
        }
        $j = json_decode($r['body'], true);
        return is_array($j) ? $j : null;
    }
}
