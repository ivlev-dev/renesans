<?php

declare(strict_types=1);

namespace Renesans\Cookie;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class CookieMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $jar = new CookieJar();
        $response = $handler->handle($request->withAttribute(CookieJar::class, $jar));

        return $jar->applyTo($response);
    }

    public static function jarFromRequest(ServerRequestInterface $request): ?CookieJar
    {
        $jar = $request->getAttribute(CookieJar::class);

        return $jar instanceof CookieJar ? $jar : null;
    }
}
