<?php

declare(strict_types=1);

namespace Renesans\Auth;

use Closure;
use Renesans\Auth\Audit\AuditAction;
use Renesans\Auth\Audit\AuditLogInterface;
use Renesans\Auth\Audit\AuditOutcome;
use Renesans\Auth\Audit\AuditTrail;
use Renesans\Auth\Contracts\UserInterface;
use Renesans\Jwt\Base64Url;

final class EmailVerificationManager
{
    /**
     * @var \Closure(): int
     */
    private readonly \Closure $clock;

    /**
     * @var (Closure(UserInterface): void)|null
     */
    private readonly ?Closure $onVerified;

    private readonly AuditTrail $audit;

    public function __construct(
        private readonly EmailVerificationStoreInterface $store,
        private readonly UserProviderInterface $provider,
        private readonly EmailVerificationOptions $options = new EmailVerificationOptions(),
        ?\Closure $clock = null,
        ?callable $onVerified = null,
        AuditLogInterface|AuditTrail|null $audit = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
        $this->onVerified = $onVerified === null ? null : Closure::fromCallable($onVerified);
        $this->audit = AuditTrail::resolve($audit, $this->clock);
    }

    public function request(string $userId, ?string $email = null): EmailVerificationResult
    {
        if ($userId === '' || str_contains($userId, "\0")) {
            throw new EmailVerificationException('User id must be a non-empty string without null bytes.');
        }

        $user = $this->provider->retrieveById($userId);

        if ($email === null && $user instanceof GenericUser) {
            $email = $user->getEmail();
        }

        $email = self::normalizeEmail($email);
        $now = $this->now();
        $plainToken = Base64Url::encode($this->randomBytes($this->options->tokenBytes));
        $token = new EmailVerificationToken(
            $userId,
            hash('sha256', $plainToken),
            $now + $this->options->ttl,
            $now,
            $email,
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
                AuditAction::EMAIL_VERIFICATION_REQUESTED,
                AuditOutcome::FAILURE,
                actorId: $userId,
                actorType: AuditAction::ACTOR_USER,
                resource: 'user:' . $userId,
                metadata: ['reason' => 'user_not_found', 'expires_at' => $token->expiresAt],
            );

            return new EmailVerificationResult($plainToken, $token);
        }

        $this->audit->record(
            AuditAction::EMAIL_VERIFICATION_REQUESTED,
            AuditOutcome::SUCCESS,
            actorId: $userId,
            actorType: AuditAction::ACTOR_USER,
            resource: 'user:' . $userId,
            metadata: ['expires_at' => $token->expiresAt, 'reason' => 'user_requested'],
        );

        return new EmailVerificationResult($plainToken, $token);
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

    public function verify(string $plainToken, ?string $expectedEmail = null): ?UserInterface
    {
        if ($plainToken === '') {
            $this->recordVerifyFailure(null, 'invalid_token');

            return null;
        }

        $now = $this->now();
        $token = $this->store->consume(hash('sha256', $plainToken), $now);

        if ($token === null) {
            $this->recordVerifyFailure(null, 'invalid_token');

            return null;
        }

        $user = $this->provider->retrieveById($token->userId);

        if ($user === null) {
            $this->recordVerifyFailure($token->userId, 'user_not_found');

            return null;
        }

        if ($token->email !== null) {
            $currentEmail = $expectedEmail;

            if ($currentEmail === null && $user instanceof GenericUser) {
                $currentEmail = $user->getEmail();
            }

            $normalizedCurrent = self::normalizeEmail($currentEmail);

            if ($normalizedCurrent === null || !hash_equals($token->email, $normalizedCurrent)) {
                $this->recordVerifyFailure($token->userId, 'email_mismatch');

                return null;
            }
        }

        if ($this->onVerified !== null) {
            ($this->onVerified)($user);
        }

        $userId = $user->getAuthIdentifier();
        $this->audit->record(
            AuditAction::EMAIL_VERIFICATION_COMPLETED,
            AuditOutcome::SUCCESS,
            actorId: $userId,
            actorType: AuditAction::ACTOR_USER,
            resource: 'user:' . $userId,
        );

        return $user;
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

    public function options(): EmailVerificationOptions
    {
        return $this->options;
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    private function recordVerifyFailure(?string $userId, string $reason): void
    {
        $this->audit->record(
            AuditAction::EMAIL_VERIFICATION_FAILED,
            AuditOutcome::FAILURE,
            actorId: $userId,
            actorType: $userId !== null ? AuditAction::ACTOR_USER : AuditAction::ACTOR_ANONYMOUS,
            resource: $userId !== null ? 'user:' . $userId : 'email_verification',
            metadata: ['reason' => $reason],
        );
    }

    private static function normalizeEmail(?string $email): ?string
    {
        if ($email === null) {
            return null;
        }

        $normalized = strtolower(trim($email));

        return $normalized === '' ? null : $normalized;
    }

    private function randomBytes(int $length): string
    {
        if ($length < 1) {
            throw new EmailVerificationException('Email verification token bytes length must be positive.');
        }

        return random_bytes($length);
    }
}
