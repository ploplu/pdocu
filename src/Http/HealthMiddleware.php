<?php
declare(strict_types=1);

namespace Pdocu\Http;

use Pdocu\Ops\HealthCheck;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * GET /health for monitoring — answered before sessions, sign-in and sites, so probes leave
 * no traces. Without the token: {"status":"ok|warn|fail"} (HTTP 503 on fail). With the token
 * (Authorization: Bearer … or ?token=…): every check with its details.
 */
final class HealthMiddleware implements MiddlewareInterface
{
    /** @param \Closure():HealthCheck $check */
    public function __construct(
        private readonly string $basePath,
        private readonly array $config,
        private readonly \Closure $check,
        private readonly ResponseFactoryInterface $responses,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if ($path !== $this->basePath . '/health' || !in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return $handler->handle($request);
        }
        $cfg = (array)($this->config['health'] ?? []);
        if (!($cfg['enabled'] ?? true)) {
            return $handler->handle($request);       // switched off: the normal 404
        }
        $result = ($this->check)()->run();
        $token = (string)($cfg['token'] ?? '');
        $sent = preg_match('/^Bearer\s+(\S+)$/i', $request->getHeaderLine('Authorization'), $m) ? $m[1]
            : (string)($request->getQueryParams()['token'] ?? '');
        $detailed = $token !== '' && $sent !== '' && hash_equals($token, $sent);
        $body = $detailed
            ? $result + ['version' => \Pdocu\Version::number(), 'time' => gmdate('Y-m-d\TH:i:s\Z')]
            : ['status' => $result['status']];
        $r = $this->responses->createResponse($result['status'] === 'fail' ? 503 : 200)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
        $r->getBody()->write((string)json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $r;
    }
}
