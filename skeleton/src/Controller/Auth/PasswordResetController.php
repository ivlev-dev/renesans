<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Controller\ApiController;
use App\Provider\OrmUserProvider;
use App\Service\AccountMailer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\PasswordResetManager;
use Renesans\Password\PasswordPolicy;
use Renesans\Password\PasswordPolicyException;

final class PasswordResetController extends ApiController
{
    public function __construct(
        private readonly OrmUserProvider $users,
        private readonly PasswordResetManager $resets,
        private readonly AccountMailer $mailer,
        private readonly PasswordPolicy $policy,
    ) {
    }

    public function forgot(ServerRequestInterface $request): ResponseInterface
    {
        $input = $this->parseInput($request);

        if ($input === null) {
            return $this->error('invalid_json', 400, 'Request body must be a valid JSON object.');
        }

        $email = $input['email'] ?? null;

        if (!is_string($email) || trim($email) === '') {
            return $this->error('validation_failed', 422, 'The given data was invalid.', [
                'email' => ['Email is required.'],
            ]);
        }

        $email = strtolower(trim($email));

        if (strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->error('validation_failed', 422, 'The given data was invalid.', [
                'email' => ['Email must be a valid email address.'],
            ]);
        }

        $user = $this->users->findByEmail($email);

        if ($user !== null) {
            $result = $this->resets->request($user->getAuthIdentifier());
            $this->mailer->sendPasswordReset($user, $result->plainToken);
        }

        return $this->json(['status' => 'reset_link_sent'], 202);
    }

    public function reset(ServerRequestInterface $request): ResponseInterface
    {
        $input = $this->parseInput($request);

        if ($input === null) {
            return $this->error('invalid_json', 400, 'Request body must be a valid JSON object.');
        }

        $errors = [];
        $token = $input['token'] ?? null;

        if (!is_string($token) || trim($token) === '') {
            $errors['token'] = ['Token is required.'];
            $token = '';
        } else {
            $token = trim($token);
        }

        $password = $input['password'] ?? null;
        $validPassword = false;

        if (!is_string($password) || $password === '') {
            $errors['password'] = ['Password is required.'];
        } else {
            $policyErrors = $this->policy->validate($password)->getErrors();

            if ($policyErrors !== []) {
                $errors['password'] = $policyErrors;
            } else {
                $validPassword = true;
            }
        }

        $confirmation = $input['password_confirmation'] ?? null;

        if ($confirmation !== null && (!is_string($confirmation) || $confirmation !== $password)) {
            $errors['password_confirmation'] = ['Password confirmation does not match.'];
        }

        if ($errors !== []) {
            return $this->error('validation_failed', 422, 'The given data was invalid.', $errors);
        }

        if (!$validPassword) {
            return $this->error('validation_failed', 422, 'The given data was invalid.');
        }

        try {
            $user = $this->resets->resetPassword($token, $password);
        } catch (PasswordPolicyException $exception) {
            return $this->error('validation_failed', 422, 'The given data was invalid.', [
                'password' => $exception->getErrors(),
            ]);
        }

        if ($user === null) {
            return $this->error('invalid_or_expired_token', 400, 'Password reset token is invalid or has expired.');
        }

        return $this->json(['status' => 'password_reset']);
    }
}
