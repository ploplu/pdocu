<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\User;
use Pdocu\Content\InvalidPathException;
use Pdocu\Content\PathGuard;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

abstract class BaseController
{
    public function __construct(protected readonly string $basePath)
    {
    }

    protected function user(ServerRequestInterface $req): User
    {
        return $req->getAttribute('user') ?? User::anonymous();
    }

    /** @param array<string,string> $args */
    protected function path(ServerRequestInterface $req, array $args, string $key = 'path'): string
    {
        try {
            return PathGuard::normalize(rawurldecode((string)($args[$key] ?? '')));
        } catch (InvalidPathException $e) {
            throw new HttpNotFoundException($req, $e->getMessage());
        }
    }

    protected function body(ServerRequestInterface $req): array
    {
        $b = $req->getParsedBody();
        return is_array($b) ? $b : [];
    }

    protected function str(array $data, string $key, string $default = ''): string
    {
        $v = $data[$key] ?? $default;
        return is_scalar($v) ? trim(self::utf8((string)$v)) : $default;
    }

    /** Repairs input that was not sent as UTF-8 (legacy Windows clients). */
    protected static function utf8(string $s): string
    {
        return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }

    protected function redirect(ResponseInterface $res, string $to, int $status = 303): ResponseInterface
    {
        return $res->withHeader('Location', $this->basePath . '/' . ltrim($to, '/'))->withStatus($status);
    }

    protected function redirectToPage(ResponseInterface $res, string $path): ResponseInterface
    {
        return $this->redirect($res, $path === '' ? '/' : '/p/' . $path);
    }

    protected function json(ResponseInterface $res, mixed $data, int $status = 200): ResponseInterface
    {
        $res->getBody()->write((string)json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        return $res->withHeader('Content-Type', 'application/json; charset=utf-8')->withStatus($status);
    }

    protected function deny(ServerRequestInterface $req, string $message = 'Access denied'): never
    {
        throw new HttpForbiddenException($req, $message);
    }

    protected function notFound(ServerRequestInterface $req, string $message = 'Not found'): never
    {
        throw new HttpNotFoundException($req, $message);
    }

    /** Records a security relevant action in the audit log. */
    protected function audit(ServerRequestInterface $req, string $event, array $details = []): void
    {
        $site = $req->getAttribute('site');
        \Pdocu\Util\AuditLog::default()?->write($event, $this->user($req)->name,
            $site instanceof \Pdocu\Site\Site ? $site->id : '', $details);
    }

    protected static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }
}
