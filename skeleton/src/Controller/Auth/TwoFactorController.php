<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Controller\ApiController;
use App\Provider\OrmUserProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\AuthManager;
use Renesans\Session\SessionMiddleware;
use Renesans\TwoFactor\ChallengeExpiredException;
use Renesans\TwoFactor\TooManyAttemptsException;
use Renesans\TwoFactor\TwoFactorChallenge;
use Renesans\TwoFactor\TwoFactorChallengeManager;
use Renesans\TwoFactor\TwoFactorLoginService;
use Renesans\TwoFactor\TwoFactorManager;

final class TwoFactorController extends ApiController
{
    private const string PENDING_RECOVERY_CODES_KEY = 'auth.2fa_pending_recovery_codes';

    public function __construct(
        private readonly TwoFactorManager $twoFactor,
        private readonly TwoFactorLoginService $loginService,
        private readonly TwoFactorChallengeManager $challenges,
        private readonly AuthManager $authManager,
        private readonly OrmUserProvider $provider,
    ) {
    }

    public function verify(ServerRequestInterface $request): ResponseInterface
    {
        $input = $this->parseInput($request);

        if ($input === null) {
            return $this->error('invalid_json', 400, 'Request body must be a valid JSON object.');
        }

        $errors = [];
        $code = $input['code'] ?? null;

        if (!is_string($code) || trim($code) === '') {
            $errors['code'] = ['Code is required.'];
            $code = '';
        } else {
            $code = trim($code);
        }

        $remember = $input['remember'] ?? null;

        if ($remember !== null && !is_bool($remember)) {
            $errors['remember'] = ['Remember must be a boolean.'];
        }

        if ($errors !== []) {
            return $this->error('validation_failed', 422, 'The given data was invalid.', $errors);
        }

        $challenge = $this->challenges->current($request);

        if ($challenge === null) {
            return $this->error('no_pending_challenge', 400, 'There is no pending two-factor authentication challenge.');
        }

        if ($remember !== null && $remember !== $challenge->remember) {
            $this->challenges->store()->put(
                $request,
                new TwoFactorChallenge($challenge->userId, $remember, $challenge->expiresAt, $challenge->attempts),
            );
        }

        try {
            $user = $this->loginService->verifyCode($request, $code, $this->authManager, $this->provider);
        } catch (ChallengeExpiredException) {
            return $this->error('challenge_expired', 401, 'Two-factor authentication challenge has expired.');
        } catch (TooManyAttemptsException) {
            return $this->error('too_many_attempts', 429, 'Too many two-factor authentication attempts.');
        }

        if ($user === null) {
            return $this->error('invalid_code', 401, 'Invalid authentication code.');
        }

        return $this->json(['user' => $this->userPayload($user)]);
    }

    public function enroll(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->requireUser($request);

        if ($user instanceof ResponseInterface) {
            return $user;
        }

        $userId = $user->getAuthIdentifier();

        if ($this->twoFactor->status($userId)) {
            return $this->error('already_enabled', 409, 'Two-factor authentication is already enabled.');
        }

        $accountName = $userId;

        if ($user instanceof \App\Entity\User) {
            $accountName = $user->getEmail() ?? $user->getName();
        }

        $enrollment = $this->twoFactor->beginEnrollment($userId, $accountName);
        $session = SessionMiddleware::sessionFromRequest($request);

        if ($session !== null) {
            $session->set(self::PENDING_RECOVERY_CODES_KEY, $enrollment->recoveryCodes);
        }

        return $this->json([
            'secret' => $enrollment->secretBase32(),
            'provisioning_uri' => $enrollment->uri,
            'otpauth_uri' => $enrollment->uri,
        ]);
    }

    public function confirm(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->requireUser($request);

        if ($user instanceof ResponseInterface) {
            return $user;
        }

        $input = $this->parseInput($request);

        if ($input === null) {
            return $this->error('invalid_json', 400, 'Request body must be a valid JSON object.');
        }

        $code = $input['code'] ?? null;

        if (!is_string($code) || trim($code) === '') {
            return $this->error('validation_failed', 422, 'The given data was invalid.', [
                'code' => ['Code is required.'],
            ]);
        }

        $userId = $user->getAuthIdentifier();

        if (!$this->twoFactor->hasPendingEnrollment($userId)) {
            return $this->error('no_pending_enrollment', 400, 'There is no pending two-factor enrollment.');
        }

        $session = SessionMiddleware::sessionFromRequest($request);
        $pendingCodes = $session?->get(self::PENDING_RECOVERY_CODES_KEY);

        if (!is_array($pendingCodes) || $pendingCodes === []) {
            return $this->error(
                'pending_enrollment_session_required',
                409,
                'Pending recovery codes are missing from the session. Start enrollment again.',
            );
        }

        try {
            if (!$this->twoFactor->confirmEnrollment($userId, trim($code))) {
                return $this->error('invalid_code', 422, 'Invalid authentication code.');
            }
        } catch (TooManyAttemptsException) {
            return $this->error('too_many_attempts', 429, 'Too many two-factor authentication attempts.');
        }

        $codes = [];
        $raw = $session->pull(self::PENDING_RECOVERY_CODES_KEY, []);

        if (is_array($raw)) {
            foreach ($raw as $item) {
                if (is_string($item) && $item !== '') {
                    $codes[] = $item;
                }
            }
        }

        return $this->json([
            'enabled' => true,
            'recovery_codes' => $codes,
        ]);
    }

    public function disable(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->requireUser($request);

        if ($user instanceof ResponseInterface) {
            return $user;
        }

        $input = $this->parseInput($request);

        if ($input === null) {
            return $this->error('invalid_json', 400, 'Request body must be a valid JSON object.');
        }

        $code = $input['code'] ?? null;

        if (!is_string($code) || trim($code) === '') {
            return $this->error('validation_failed', 422, 'The given data was invalid.', [
                'code' => ['Code is required.'],
            ]);
        }

        try {
            if (!$this->twoFactor->disable($user->getAuthIdentifier(), trim($code))) {
                return $this->error('invalid_code', 422, 'Invalid authentication code.');
            }
        } catch (TooManyAttemptsException) {
            return $this->error('too_many_attempts', 429, 'Too many two-factor authentication attempts.');
        }

        $session = SessionMiddleware::sessionFromRequest($request);
        $session?->remove(self::PENDING_RECOVERY_CODES_KEY);

        return $this->json(['enabled' => false]);
    }
}
