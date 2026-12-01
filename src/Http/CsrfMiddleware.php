<?php
declare(strict_types=1);

namespace Pdocu\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpForbiddenException;

/** Synchronizer-token CSRF protection for every state-changing request. */
final class CsrfMiddleware implements MiddlewareInterface
{
    public static function token(): string
    {
        if (empty($_SESSION['pdocu_csrf']) || !is_string($_SESSION['pdocu_csrf'])) {
            $_SESSION['pdocu_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['pdocu_csrf'];
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // API calls with a bearer token (no cookies → nothing to forge) and the SAML response,
        // which the identity provider posts from its own site
        $exempt = $request->getAttribute('api_token') !== null || str_ends_with($request->getUri()->getPath(), '/saml/acs');
        if (!$exempt && !in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $body = $request->getParsedBody();
            $sent = $request->getHeaderLine('X-CSRF-Token');
            if ($sent === '' && is_array($body)) {
                $sent = (string)($body['_csrf'] ?? '');
            }
            if ($sent === '' || !hash_equals(self::token(), $sent)) {
                throw new HttpForbiddenException($request, 'Invalid or missing CSRF token. Reload the page and try again.');
            }
        }
        return $handler->handle($request);
    }
}
