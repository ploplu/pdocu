<?php
declare(strict_types=1);

namespace Pdocu\Setup;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** A fresh installation answers every request with the setup wizard. */
final class SetupMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly Setup $setup,
        private readonly string $basePath,
        private readonly ResponseFactoryInterface $responses,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->setup->needed()) {
            return $handler->handle($request);
        }
        $path = $request->getUri()->getPath();
        $rel = $this->basePath !== '' && str_starts_with($path, $this->basePath) ? substr($path, strlen($this->basePath)) : $path;
        if ($rel === '/setup' || str_starts_with($rel, '/setup/') || str_starts_with($rel, '/theme/')) {
            return $handler->handle($request);
        }
        return $this->responses->createResponse(302)->withHeader('Location', $this->basePath . '/setup');
    }
}
