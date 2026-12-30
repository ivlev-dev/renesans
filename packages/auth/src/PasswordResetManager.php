<?php

declare(strict_types=1);

namespace Renesans\Auth;

use Renesans\Auth\Audit\AuditAction;
use Renesans\Auth\Audit\AuditLogInterface;
use Renesans\Auth\Audit\AuditOutcome;
use InvalidArgumentException;
use Renesans\Auth\Audit\AuditTrail;
use Renesans\Auth\Contracts\UserInterface;
use Renesans\Jwt\Base64Url;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordPolicy;
use Renesans\Password\PasswordPolicyException;

final class PasswordResetManager
{
    /**
     * @var \Closure(): int
     */
    private readonly \Closure $clock;

    private readonly PasswordPolicy $policy;

    private readonly AuditTrail $audit;

    /**
     * @var list<\Closure(string): void>
     */
    private array $revokers = [];

    /**
     * @param callable|array<array-key, mixed>|null $revokers
     */
    public function __construct(
        private readonly PasswordResetStoreInterface $store,
        private readonly UserProviderInterface $provider,
        private readonly PasswordHasher $hasher,
        ?PasswordPolicy $policy = null,
        private readonly PasswordResetOptions $options = new PasswordResetOptions(),
        ?\Closure $clock = null,
        AuditLogInterface|AuditTrail|null $audit = null,
        callable|array|null $revokers = null,
    ) {
        $this->policy = $policy ?? PasswordPolicy::forHasher($hasher);
        $this->clock = $clock ?? static fn (): int => time();
        $this->audit = AuditTrail::resolve($audit, $this->clock);

        if ($revokers !== null) {
            if (is_callable($revokers)) {
                $this->addRevoker($revokers);
            } else {
                foreach ($revokers as $revoker) {
                    if (!is_callable($revoker)) {
                        throw new InvalidArgumentException('Password reset revokers must be callable.');
                    }

                    $this->addRevoker($revoker);
                }
            }
        }
    }

    public function addRevoker(callable $revoker): void
    {
        $this->revokers[] = \Closure::fromCallable($revoker);
    }

    public function request(string $userId): PasswordResetTokenResult
    {
        if ($userId === '' || str_contains($userId, "\0")) {
            throw new PasswordResetException('User id must be a non-empty string without null bytes.');
        }

        $user = $this->provider->retrieveById($userId);
        $now = $this->now();
        $plainToken = Base64Url::encode($this->randomBytes($this->options->tokenBytes));
        $token = new PasswordResetToken(
            $userId,
            hash('sha256', $plainToken),
            $now + $this->options->ttl,
            $now,
        );

        // Both branches generate the token above and perform the exact same store
        // operation sequence (save + deleteByTokenHash) so the response time does not
        // reveal whether the user exists. For an unknown user the transient token is
        // removed immediately; for a known user the real token remains and the delete
        // targets a deterministic non-matching probe hash (a no-op).
        $probeHash = hash('sha256', $token->tokenHash . ':probe');
        $removeHash = $user === null ? $token->tokenHash : $probeHash;

        $this->store->save($token);
        $this->store->deleteByTokenHash($removeHash);

        if ($user === null) {
            $this->audit->record(
                AuditAction::PASSWORD_RESET_REQUESTED,
                AuditOutcome::FAILURE,
                actorId: $userId,
                actorType: AuditAction::ACTOR_USER,
                resource: 'user:' . $userId,
                metadata: ['reason' => 'user_not_found', 'expires_at' => $token->expiresAt],
            );

            return new PasswordResetTokenResult($plainToken, $token);
        }

        $this->audit->record(
            AuditAction::PASSWORD_RESET_REQUESTED,
            AuditOutcome::SUCCESS,
            actorId: $userId,
            actorType: AuditAction::ACTOR_USER,
            resource: 'user:' . $userId,
            metadata: ['expires_at' => $token->expiresAt, 'reason' => 'user_requested'],
        );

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
            $this->recordResetFailure(null, 'invalid_token');

            return null;
        }

        $now = $this->now();

        if ($token->isExpired($now)) {
            $this->store->deleteByTokenHash($tokenHash);
            $this->recordResetFailure($token->userId, 'expired_token');

            return null;
        }

        $user = $this->provider->retrieveById($token->userId);

        if ($user === null) {
            $this->store->deleteByTokenHash($tokenHash);
            $this->recordResetFailure($token->userId, 'user_not_found');

            return null;
        }

        try {
            $this->policy->assertValid($newPassword);
        } catch (PasswordPolicyException $exception) {
            $this->recordResetFailure($token->userId, 'policy_violation');

            throw $exception;
        }

        $consumed = $this->store->consume($tokenHash, $now);

        if ($consumed === null) {
            $this->recordResetFailure($token->userId, 'token_already_used');

            return null;
        }

        $newHash = $this->hasher->hash($newPassword);
        $this->provider->updatePassword($user, $newHash);
        $userId = $token->userId;

        foreach ($this->revokers as $revoker) {
            $revoker($userId);
        }

        $this->audit->record(
            AuditAction::PASSWORD_RESET_COMPLETED,
            AuditOutcome::SUCCESS,
            actorId: $userId,
            actorType: AuditAction::ACTOR_USER,
            resource: 'user:' . $userId,
        );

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

    private function recordResetFailure(?string $userId, string $reason): void
    {
        $this->audit->record(
            AuditAction::PASSWORD_RESET_FAILED,
            AuditOutcome::FAILURE,
            actorId: $userId,
            actorType: $userId !== null ? AuditAction::ACTOR_USER : AuditAction::ACTOR_ANONYMOUS,
            resource: $userId !== null ? 'user:' . $userId : 'password_reset',
            metadata: ['reason' => $reason],
        );
    }

    private function randomBytes(int $length): string
    {
        if ($length < 1) {
            throw new PasswordResetException('Password reset token bytes length must be positive.');
        }

        return random_bytes($length);
    }
}
