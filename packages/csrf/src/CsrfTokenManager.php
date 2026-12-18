<?php

declare(strict_types=1);

namespace Renesans\Csrf;

use Psr\Http\Message\ServerRequestInterface;
use Renesans\Session\Session;
use Renesans\Session\SessionMiddleware;

final class CsrfTokenManager
{
    public function token(ServerRequestInterface $request): string
    {
        $session = $request->getAttribute(Session::class);

        if (!$session instanceof Session) {
            throw new MissingSessionException('Session is not available in the request');
        }

        return $session->csrfToken();
    }

    public function verify(ServerRequestInterface $request, ?string $token): bool
    {
        $session = $request->getAttribute(Session::class);

        return $session instanceof Session && $session->validateCsrfToken($token);
    }

    public function regenerate(ServerRequestInterface $request): string
    {
        return $this->session($request)->regenerateCsrfToken();
    }

    public function session(ServerRequestInterface $request): Session
    {
        $session = SessionMiddleware::sessionFromRequest($request);

        if ($session === null) {
            throw new MissingSessionException('Session is not available in the request');
        }

        return $session;
    }
}
