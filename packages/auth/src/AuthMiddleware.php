<?php

declare(strict_types=1);

namespace Renesans\Auth;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Cookie\CookieJar;
use Renesans\Cookie\CookieMiddleware;

final class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly AuthManager $manager)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $jar = CookieMiddleware::jarFromRequest($request);

        if ($jar === null) {
            $jar = new CookieJar();
            $request = $request->withAttribute(CookieJar::class, $jar);
        }

        $context = $this->manager->authenticate($request);
        $request = $request->withAttribute(AuthContext::class, $context);
        $response = $handler->handle($request);

        return $jar->applyTo($response);
    }

    public static function contextFromRequest(ServerRequestInterface $request): ?AuthContext
    {
        $context = $request->getAttribute(AuthContext::class);

        return $context instanceof AuthContext ? $context : null;
    }
}
