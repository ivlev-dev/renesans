<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Controller\ApiController;
use App\Entity\User;
use App\Provider\OrmUserProvider;
use App\Service\AccountMailer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\ApiTokenManager;
use Renesans\Auth\AuthManager;
use Renesans\Http\Message\Response as HttpResponse;
use Renesans\Auth\EmailVerificationManager;
use Renesans\Orm\EntityManager;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordPolicy;
use Renesans\Session\SessionMiddleware;
use Renesans\TwoFactor\TwoFactorLoginService;

final class AuthController extends ApiController
{
    public function __construct(
        private readonly OrmUserProvider $users,
        private readonly EntityManager $entityManager,
        private readonly PasswordHasher $hasher,
        private readonly PasswordPolicy $policy,
        private readonly EmailVerificationManager $verification,
        private readonly AccountMailer $mailer,
        private readonly TwoFactorLoginService $twoFactorLogin,
        private readonly AuthManager $auth,
        private readonly ApiTokenManager $apiTokens,
    ) {
    }

    public function register(ServerRequestInterface $request): ResponseInterface
    {
        $input = $this->parseInput($request);

        if ($input === null) {
            return $this->error('invalid_json', 400, 'Request body must be a valid JSON object.');
        }

        $errors = [];
        $email = $input['email'] ?? null;

        if (!is_string($email) || trim($email) === '') {
            $errors['email'] = ['Email is required.'];
            $email = '';
        } else {
            $email = strtolower(trim($email));

            if (strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $errors['email'] = ['Email must be a valid email address.'];
            }
        }

        $name = $input['name'] ?? null;

        if ($name === null) {
            $localPart = strstr($email, '@', true);
            $name = is_string($localPart) && $localPart !== '' ? $localPart : 'User';
        } elseif (!is_string($name) || trim($name) === '') {
            $errors['name'] = ['Name must be a non-empty string.'];
            $name = '';
        } else {
            $name = trim($name);

            if (strlen($name) > 100) {
                $errors['name'] = ['Name must be at most 100 characters long.'];
            }
        }

        $password = $input['password'] ?? null;

        if (!is_string($password) || $password === '') {
            $errors['password'] = ['Password is required.'];
        } else {
            $policyErrors = $this->policy->validate($password)->getErrors();

            if ($policyErrors !== []) {
                $errors['password'] = $policyErrors;
            }
        }

        if ($errors !== []) {
            return $this->error('validation_failed', 422, 'The given data was invalid.', $errors);
        }

        if ($this->users->findByEmail($email) !== null) {
            // Perform a comparable password hash operation and return the same
            // response as for a new account so the endpoint does not reveal
            // whether the email address is already registered.
            $this->hasher->hash($password);

            return $this->json(['verification_sent' => true], 201);
        }

        $user = new User($name, $email);
        $user->setPasswordHash($this->hasher->hash($password));
        $user->setRoles(User::DEFAULT_ROLES);
        $user->setPermissions(User::DEFAULT_PERMISSIONS);
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $verification = $this->verification->request($user->getAuthIdentifier());
        $this->mailer->sendEmailVerification($user, $verification->plainToken);

        return $this->json(['verification_sent' => true], 201);
    }

    public function login(ServerRequestInterface $request): ResponseInterface
    {
        $input = $this->parseInput($request);

        if ($input === null) {
            return $this->error('invalid_json', 400, 'Request body must be a valid JSON object.');
        }

        $errors = [];
        $identifier = $input['email'] ?? $input['username'] ?? null;

        if (!is_string($identifier) || trim($identifier) === '') {
            $errors['email'] = ['Email is required.'];
            $identifier = '';
        } else {
            $identifier = strtolower(trim($identifier));
        }

        $password = $input['password'] ?? null;

        if (!is_string($password) || $password === '') {
            $errors['password'] = ['Password is required.'];
            $password = '';
        }

        $remember = $input['remember'] ?? false;

        if (!is_bool($remember)) {
            $errors['remember'] = ['Remember must be a boolean.'];
            $remember = false;
        }

        if ($errors !== []) {
            return $this->error('validation_failed', 422, 'The given data was invalid.', $errors);
        }

        $result = $this->twoFactorLogin->attempt(
            $request,
            ['email' => $identifier, 'password' => $password],
            $remember,
        );

        if ($result->isFailed()) {
            return $this->error('invalid_credentials', 401, 'Invalid credentials.');
        }

        if ($result->isAuthenticated()) {
            $user = $result->user;

            if ($user === null) {
                return $this->error('invalid_credentials', 401, 'Invalid credentials.');
            }

            return $this->json(['user' => $this->userPayload($user)]);
        }

        return $this->json(['status' => '2fa_required'], 202);
    }

    public function logout(ServerRequestInterface $request): ResponseInterface
    {
        $this->auth->logout($request);
        $session = SessionMiddleware::sessionFromRequest($request);

        if ($session !== null) {
            $session->remove('auth.two_factor_challenge');
            $session->remove('auth.2fa_pending_recovery_codes');
        }

        return new HttpResponse(204);
    }

    public function me(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->authenticated($request);

        if ($context === null) {
            return $this->error('unauthenticated', 401, 'Authentication is required.');
        }

        $user = $context->user();

        if ($user === null) {
            return $this->error('unauthenticated', 401, 'Authentication is required.');
        }

        $auth = [
            'guard' => $context->guard(),
            'via_remember' => $context->viaRemember(),
        ];

        if ($context->isApiToken()) {
            $token = $this->currentApiToken($request, $this->apiTokens);
            $auth['api_token'] = $token !== null ? $this->tokenPayload($token) : null;
            $auth['api_token_permissions'] = $context->apiTokenPermissions() ?? [];
        }

        return $this->json([
            'user' => $this->userPayload($user),
            'auth' => $auth,
        ]);
    }
}
