<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Theme\ThemeRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;

/** GET /theme/{id}/{file} — serves a theme's stylesheet and assets (read-only, whitelisted). */
final class ThemeController
{
    public function __construct(private readonly ThemeRegistry $themes)
    {
    }

    public function asset(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $path = $this->themes->assetPath((string)($args['id'] ?? ''), (string)($args['file'] ?? ''));
        if ($path === null) {
            throw new HttpNotFoundException($req);
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $etag = '"' . substr(md5($path . filemtime($path) . filesize($path)), 0, 16) . '"';
        $res = $res
            ->withHeader('Content-Type', ThemeRegistry::ASSET_TYPES[$ext])
            ->withHeader('ETag', $etag)
            // versioned URLs (?v=…) can be cached for long
            ->withHeader('Cache-Control', isset($req->getQueryParams()['v']) ? 'public, max-age=31536000, immutable' : 'public, max-age=300');
        if ($ext === 'svg') {
            // SVG opened directly must not run anything
            $res = $res->withHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
        }
        if (trim($req->getHeaderLine('If-None-Match')) === $etag) {
            return $res->withStatus(304);
        }
        $res->getBody()->write((string)file_get_contents($path));
        return $res;
    }
}
