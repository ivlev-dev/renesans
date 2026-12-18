<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\AuthManager;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\UserInterface;
use Renesans\Auth\UserProviderInterface;

final class TwoFactorLoginService
{
    public function __construct(
        private readonly TwoFactorManager $twoFactor,
        private readonly TwoFactorChallengeManager $challenges,
        private readonly ?PasswordAuthenticator $authenticator = null,
        private readonly ?AuthManager $auth = null,
    ) {
    }

    /**
     * @param array<string, mixed> $credentials
     */
    public function attempt(
        ServerRequestInterface $request,
        array $credentials,
        bool $remember = false,
    ): TwoFactorAttemptResult {
        if ($this->authenticator === null || $this->auth === null) {
            throw new TwoFactorException(
                'TwoFactorLoginService requires PasswordAuthenticator and AuthManager to perform attempt().',
            );
        }

        $user = $this->authenticator->validate($credentials);

        if ($user === null) {
            return TwoFactorAttemptResult::failed();
        }

        $userId = $user->getAuthIdentifier();

        if (!$this->twoFactor->status($userId)) {
            $this->auth->login($request, $user, $remember);

            return TwoFactorAttemptResult::authenticated($user);
        }

        $challenge = $this->challenges->begin($request, $userId, $remember);

        return TwoFactorAttemptResult::challengeRequired($challenge);
    }

    public function start(ServerRequestInterface $request, UserInterface $user, bool $remember = false): TwoFactorChallenge
    {
        $userId = $user->getAuthIdentifier();

        if (!$this->twoFactor->status($userId)) {
            throw new TwoFactorNotEnabledException('Two-factor authentication is not enabled for this user.');
        }

        return $this->challenges->begin($request, $userId, $remember);
    }

    public function verifyCode(
        ServerRequestInterface $request,
        string $code,
        AuthManager $auth,
        UserProviderInterface $provider,
    ): ?UserInterface {
        $challenges = $this->challenges;
        $store = $challenges->store();
        $challenge = $store->get($request);

        if ($challenge === null) {
            return null;
        }

        $options = $challenges->options();
        $now = $options->now();
        $maxAttempts = $options->maxAttempts;

        if ($challenge->expiresAt <= $now) {
            $store->remove($request);

            throw new ChallengeExpiredException('Two-factor challenge has expired.');
        }

        if ($challenge->attempts >= $maxAttempts) {
            $store->remove($request);

            throw new TooManyAttemptsException('Too many two-factor authentication attempts.');
        }

        if (!$this->twoFactor->verify($challenge->userId, $code)) {
            $attempts = $challenge->attempts + 1;

            if ($attempts >= $maxAttempts) {
                $store->remove($request);

                throw new TooManyAttemptsException('Too many two-factor authentication attempts.');
            }

            $store->put($request, new TwoFactorChallenge(
                $challenge->userId,
                $challenge->remember,
                $challenge->expiresAt,
                $attempts,
            ));

            return null;
        }

        $user = $provider->retrieveById($challenge->userId);

        if ($user === null) {
            $store->remove($request);

            return null;
        }

        $auth->login($request, $user, $challenge->remember);
        $store->remove($request);

        return $user;
    }

    public function cancel(ServerRequestInterface $request): void
    {
        $this->challenges->complete($request);
    }

    public function pendingUserId(ServerRequestInterface $request): ?string
    {
        return $this->challenges->pendingUserId($request);
    }
}
