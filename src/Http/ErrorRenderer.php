<?php
declare(strict_types=1);

namespace Pdocu\Http;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Exception\HttpException;
use Throwable;

/** Renders HTTP errors with the site layout (falls back to plain text). */
final class ErrorRenderer
{
    public function __construct(
        private readonly App $app,
        private readonly ContainerInterface $container,
        private readonly bool $debug,
    ) {
    }

    public function __invoke(ServerRequestInterface $request, Throwable $e, bool $displayDetails, bool $logErrors, bool $logDetails): ResponseInterface
    {
        $status = 500;
        $message = 'Internal error';
        if ($e instanceof HttpException) {
            $status = $e->getCode();
            $message = $e->getMessage();
            $request = $e->getRequest();
        } else {
            error_log('[pdocu] ' . $e::class . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        }
        $response = $this->app->getResponseFactory()->createResponse($status);
        $wantsJson = str_contains($request->getHeaderLine('Accept'), 'application/json')
            || str_starts_with($request->getUri()->getPath(), $this->app->getBasePath() . '/api/');
        if ($wantsJson) {
            $response->getBody()->write((string)json_encode(['error' => $message]));
            return $response->withHeader('Content-Type', 'application/json');
        }
        try {
            /** @var View $view */
            $view = $this->container->get(View::class);
            return $view->render($request, $response, 'error.twig', [
                'status' => $status,
                'message' => $message,
                'details' => $this->debug && !$e instanceof HttpException ? (string)$e : null,
            ], $status);
        } catch (Throwable $inner) {
            $response->getBody()->write("Error $status: " . htmlspecialchars($message)
                . ($this->debug ? '<pre>' . htmlspecialchars((string)$e . "\n\n" . $inner) . '</pre>' : ''));
            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        }
    }
}
