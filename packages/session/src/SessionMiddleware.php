<?php

declare(strict_types=1);

namespace Renesans\Session;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Cookie\CookieFormatter;
use Renesans\Cookie\CookieMiddleware;

final class SessionMiddleware implements MiddlewareInterface
{
    /**
     * Marker set by the HTTP error boundary when an exception was converted into
     * a response. Sessions are intentionally not persisted on failed requests.
     */
    private const string ERROR_RESPONSE_HEADER = 'X-Renesans-Error-Response';

    private readonly CookieFormatter $formatter;

    public function __construct(private readonly SessionManager $manager)
    {
        $this->formatter = new CookieFormatter();
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $session = $this->manager->start($request);
        $request = $request->withAttribute(Session::class, $session);

        try {
            $response = $handler->handle($request);
        } catch (\Throwable $error) {
            $this->manager->release($session);

            throw $error;
        }

        if ($response->hasHeader(self::ERROR_RESPONSE_HEADER)) {
            $this->manager->release($session);

            return $response->withoutHeader(self::ERROR_RESPONSE_HEADER);
        }

        $cookie = $this->manager->save($session);

        if ($cookie === null) {
            return $response;
        }

        $jar = CookieMiddleware::jarFromRequest($request);

        if ($jar !== null) {
            $jar->set($cookie);
        }

        $header = $this->formatter->build($cookie);

        if (in_array($header, $response->getHeader('Set-Cookie'), true)) {
            return $response;
        }

        return $response->withAddedHeader('Set-Cookie', $header);
    }

    public static function sessionFromRequest(ServerRequestInterface $request): ?Session
    {
        $session = $request->getAttribute(Session::class);

        return $session instanceof Session ? $session : null;
    }
}
