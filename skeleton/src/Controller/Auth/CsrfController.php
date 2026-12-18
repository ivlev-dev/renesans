<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Controller\ApiController;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Session\SessionMiddleware;

final class CsrfController extends ApiController
{
    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        $session = SessionMiddleware::sessionFromRequest($request);

        if ($session === null) {
            return $this->error('session_unavailable', 500, 'Session middleware is not configured.');
        }

        return $this->json(['csrf_token' => $session->csrfToken()]);
    }
}
