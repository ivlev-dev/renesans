<?php

declare(strict_types=1);

namespace Renesans\Auth;

use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordPolicy;

final class PasswordResetManager
{
    /**
     * @var \Closure(): int
     */
    private readonly \Closure $clock;

    private readonly PasswordPolicy $policy;

    public function __construct(
        private readonly PasswordResetStoreInterface $store,
        private readonly UserProviderInterface $provider,
        private readonly PasswordHasher $hasher,
        ?PasswordPolicy $policy = null,
        private readonly PasswordResetOptions $options = new PasswordResetOptions(),
        ?\Closure $clock = null,
    ) {
        $this->policy = $policy ?? PasswordPolicy::defaults();
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function request(string $userId): PasswordResetTokenResult
    {
        if ($userId === '' || str_contains($userId, "\0")) {
            throw new PasswordResetException('User id must be a non-empty string without null bytes.');
        }

        if ($this->provider->retrieveById($userId) === null) {
            throw new PasswordResetException('User not found.');
        }

        $now = $this->now();
        $plainToken = self::base64UrlEncode($this->randomBytes($this->options->tokenBytes));
        $token = new PasswordResetToken(
            $userId,
            hash('sha256', $plainToken),
            $now + $this->options->ttl,
            $now,
        );

        $this->store->save($token);

        return new PasswordResetTokenResult($plainToken, $token);
    }

    public function validateToken(string $plainToken): ?string
    {
        if ($plainToken === '') {
            return null;
        }

        $tokenHash = hash('sha256', $plainToken);
        $token = $this->store->findByTokenHash($tokenHash);

        if ($token === null) {
            return null;
        }

        if ($token->isExpired($this->now())) {
            $this->store->deleteByTokenHash($tokenHash);

            return null;
        }

        return $token->userId;
    }

    public function resetPassword(string $plainToken, string $newPassword): ?UserInterface
    {
        if ($plainToken === '') {
            return null;
        }

        $tokenHash = hash('sha256', $plainToken);
        $token = $this->store->findByTokenHash($tokenHash);

        if ($token === null) {
            return null;
        }

        $now = $this->now();

        if ($token->isExpired($now)) {
            $this->store->deleteByTokenHash($tokenHash);

            return null;
        }

        $user = $this->provider->retrieveById($token->userId);

        if ($user === null) {
            $this->store->deleteByTokenHash($tokenHash);

            return null;
        }

        $this->policy->assertValid($newPassword);
        $consumed = $this->store->consume($tokenHash, $now);

        if ($consumed === null) {
            return null;
        }

        $newHash = $this->hasher->hash($newPassword);
        $this->provider->updatePassword($user, $newHash);

        return $user->withPassword($newHash);
    }

    public function revokeForUser(string $userId): void
    {
        if ($userId === '') {
            return;
        }

        $this->store->deleteForUser($userId);
    }

    public function gc(int $now): int
    {
        return $this->store->gc($now);
    }

    public function options(): PasswordResetOptions
    {
        return $this->options;
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    private function randomBytes(int $length): string
    {
        if ($length < 1) {
            throw new PasswordResetException('Password reset token bytes length must be positive.');
        }

        return random_bytes($length);
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
