<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Render\Diagrams;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** GET /diagram/<id>.svg — a PlantUML diagram rendered by the configured server (cached). */
final class DiagramController
{
    public function __construct(private readonly Diagrams $diagrams)
    {
    }

    public function svg(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $svg = $this->diagrams->svg((string)($args['id'] ?? ''));
        if ($svg === null) {
            $res->getBody()->write('<svg xmlns="http://www.w3.org/2000/svg" width="320" height="40"><text x="8" y="25" font-family="sans-serif" font-size="13" fill="#b45309">PlantUML diagram not available</text></svg>');
            return $res->withStatus(404)->withHeader('Content-Type', 'image/svg+xml');
        }
        $res->getBody()->write($svg);
        // opened directly, an SVG could run scripts: sandbox it
        return $res->withHeader('Content-Type', 'image/svg+xml')
            ->withHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox")
            ->withHeader('Cache-Control', 'private, max-age=86400');
    }
}
