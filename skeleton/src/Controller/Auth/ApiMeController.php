<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Controller\ApiController;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\ApiTokenManager;

final class ApiMeController extends ApiController
{
    public function __construct(
        private readonly ApiTokenManager $tokens,
    ) {
    }

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->authenticated($request);

        if ($context === null) {
            return $this->error('unauthenticated', 401, 'Invalid or missing API token.');
        }

        if (!$context->isApiToken() || $context->guard() !== 'api') {
            return $this->error('api_token_required', 401, 'API token is required.');
        }

        if (!$context->can('profile.view')) {
            return $this->error('forbidden', 403, 'This action is unauthorized.');
        }

        $token = $this->currentApiToken($request, $this->tokens);

        if ($token === null) {
            return $this->error('unauthenticated', 401, 'Invalid or missing API token.');
        }

        $user = $context->user();

        if ($user === null) {
            return $this->error('unauthenticated', 401, 'Invalid or missing API token.');
        }

        return $this->json([
            'user' => $this->userPayload($user),
            'token' => $this->tokenPayload($token),
        ]);
    }
}
