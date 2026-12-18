<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Controller\ApiController;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\EmailVerificationManager;

final class EmailVerificationController extends ApiController
{
    public function __construct(
        private readonly EmailVerificationManager $verifications,
    ) {
    }

    public function verify(ServerRequestInterface $request): ResponseInterface
    {
        $input = $this->parseInput($request);

        if ($input === null) {
            return $this->error('invalid_json', 400, 'Request body must be a valid JSON object.');
        }

        $token = $input['token'] ?? null;

        if (!is_string($token) || trim($token) === '') {
            return $this->error('validation_failed', 422, 'The given data was invalid.', [
                'token' => ['Token is required.'],
            ]);
        }

        $user = $this->verifications->verify(trim($token));

        if ($user === null) {
            return $this->error('invalid_or_expired_token', 400, 'Email verification token is invalid or has expired.');
        }

        return $this->json([
            'status' => 'email_verified',
            'user' => $this->userPayload($user),
        ]);
    }
}
