<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use InvalidArgumentException;
use Renesans\Auth\Audit\AuditAction;
use Renesans\Auth\Audit\AuditLogInterface;
use Renesans\Auth\Audit\AuditOutcome;
use Renesans\Auth\Audit\AuditTrail;
use Renesans\Password\PasswordHasher;
use Renesans\TwoFactor\Internal\VerificationStoreInterface;

final class TwoFactorManager
{
    private readonly AuditTrail $audit;

    public function __construct(
        private readonly TwoFactorOptions $options,
        private readonly TwoFactorStoreInterface $store,
        private readonly RecoveryCodeStoreInterface $recoveryStore,
        private readonly TotpManager $totp,
        private readonly RecoveryCodeManager $recoveryCodes,
        AuditLogInterface|AuditTrail|null $audit = null,
    ) {
        $this->audit = AuditTrail::resolve($audit, $options->clock);
    }

    public static function create(
        TwoFactorOptions $options,
        TwoFactorStoreInterface $store,
        RecoveryCodeStoreInterface $recoveryStore,
        PasswordHasher $hasher,
        ?TimeStepStoreInterface $timeStepStore = null,
        AuditLogInterface|AuditTrail|null $audit = null,
    ): self {
        $totp = new Totp(
            $options->algorithm,
            $options->digits,
            $options->period,
            $options->clock,
        );
        if ($timeStepStore === null) {
            if (!$options->allowInMemoryReplayProtection) {
                throw new InsecureTimeStepStoreException(
                    'Refusing to fall back to per-process InMemoryTimeStepStore: TOTP replay protection would not be shared across workers. Pass a shared TimeStepStoreInterface to TwoFactorManager::create() or explicitly set allowInMemoryReplayProtection: true for tests or single-process usage.',
                );
            }

            $timeStepStore = new InMemoryTimeStepStore($options->clock);
        }

        $totpManager = new TotpManager(
            $totp,
            $timeStepStore,
            $options->clock,
            $options->window,
        );

        return new self(
            $options,
            $store,
            $recoveryStore,
            $totpManager,
            new RecoveryCodeManager($hasher, $options->recoveryOptions()),
            $audit,
        );
    }

    public function options(): TwoFactorOptions
    {
        return $this->options;
    }

    public function store(): TwoFactorStoreInterface
    {
        return $this->store;
    }

    public function recoveryStore(): RecoveryCodeStoreInterface
    {
        return $this->recoveryStore;
    }

    public function totp(): TotpManager
    {
        return $this->totp;
    }

    public function recoveryCodes(): RecoveryCodeManager
    {
        return $this->recoveryCodes;
    }

    public function beginEnrollment(string $userId, string $accountName, ?string $issuer = null): EnrollmentResult
    {
        self::assertUserId($userId);
        $accountName = trim($accountName);

        if ($accountName === '') {
            throw new InvalidArgumentException('Account name must not be empty.');
        }

        $resolvedIssuer = trim($issuer ?? $this->options->issuer);

        if ($resolvedIssuer === '') {
            throw new InvalidArgumentException('Issuer must not be empty.');
        }

        $secret = $this->totp->generateSecret($this->options->secretBytes);
        $codes = $this->recoveryCodes->generate($this->options->recoveryCount);
        $uri = $this->totp->provisioningUri(
            $resolvedIssuer,
            $accountName,
            $secret,
            $this->options->digits,
            $this->options->period,
            $this->options->algorithm,
        );

        $this->store->storePendingSecret($userId, $secret);
        $this->store->storePendingRecoveryCodes($userId, $codes->hashedCodes);

        return new EnrollmentResult($secret, $uri, $codes->plainCodes, $codes->hashedCodes);
    }

    public function confirmEnrollment(string $userId, string $code, ?string $identifier = null): bool
    {
        self::assertUserId($userId);
        $pending = $this->store->getPendingSecret($userId);

        if ($pending === null) {
            $this->recordFailure(AuditAction::TWO_FACTOR_ENABLED, $userId, 'no_pending_enrollment');

            return false;
        }

        $verified = $this->totp->verifyWithReplayProtection(
            $identifier ?? $userId,
            $pending,
            $code,
            $this->options->now(),
            $this->options->window,
        );

        if (!$verified) {
            $this->recordFailure(AuditAction::TWO_FACTOR_ENABLED, $userId, 'invalid_code');

            return false;
        }

        $hashedCodes = $this->store->getPendingRecoveryCodes($userId);

        if ($hashedCodes === []) {
            $hashedCodes = $this->recoveryCodes->generate($this->options->recoveryCount)->hashedCodes;
        }

        $this->store->storeSecret($userId, $pending);
        $this->recoveryStore->store($userId, $hashedCodes);
        $this->store->enable($userId);
        $this->store->clearPendingSecret($userId);
        $this->store->clearPendingRecoveryCodes($userId);

        $this->audit->record(
            AuditAction::TWO_FACTOR_ENABLED,
            AuditOutcome::SUCCESS,
            actorId: $userId,
            actorType: AuditAction::ACTOR_USER,
            resource: 'user:' . $userId,
        );

        return true;
    }

    public function cancelEnrollment(string $userId): void
    {
        self::assertUserId($userId);
        $this->store->clearPendingSecret($userId);
        $this->store->clearPendingRecoveryCodes($userId);
    }

    public function hasPendingEnrollment(string $userId): bool
    {
        self::assertUserId($userId);

        return $this->store->getPendingSecret($userId) !== null;
    }

    public function disable(string $userId, string $code): bool
    {
        self::assertUserId($userId);

        if (!$this->verify($userId, $code)) {
            $this->recordFailure(AuditAction::TWO_FACTOR_DISABLED, $userId, 'verification_failed');

            return false;
        }

        $this->store->disable($userId);
        $this->recoveryStore->clear($userId);
        $this->audit->record(
            AuditAction::TWO_FACTOR_DISABLED,
            AuditOutcome::SUCCESS,
            actorId: $userId,
            actorType: AuditAction::ACTOR_USER,
            resource: 'user:' . $userId,
        );

        return true;
    }

    public function verify(string $userId, string $code): bool
    {
        $secret = $this->resolveEnabledSecret($userId);

        if ($secret === null) {
            $this->recordFailure(AuditAction::TWO_FACTOR_VERIFY_FAILED, $userId, 'not_enabled');

            return false;
        }

        $compact = $this->compactTotpCode($code);

        if ($compact !== null) {
            $verified = $this->totp->verifyWithReplayProtection(
                $userId,
                $secret,
                $compact,
                $this->options->now(),
                $this->options->window,
            );

            if (!$verified) {
                $this->recordFailure(AuditAction::TWO_FACTOR_VERIFY_FAILED, $userId, 'invalid_code');
            }

            return $verified;
        }

        $verified = $this->recoveryStore->consume($userId, $code);

        if (!$verified) {
            $this->recordFailure(AuditAction::TWO_FACTOR_VERIFY_FAILED, $userId, 'invalid_code');
        }

        return $verified;
    }

    public function verifyTotp(string $userId, string $code, ?int &$matchedStep = null): bool
    {
        $secret = $this->resolveEnabledSecret($userId);

        if ($secret === null) {
            $matchedStep = null;

            return false;
        }

        return $this->totp->verifyWithReplayProtection(
            $userId,
            $secret,
            $code,
            $this->options->now(),
            $this->options->window,
            $matchedStep,
        );
    }

    public function verifyRecoveryCode(string $userId, string $code): bool
    {
        if (!$this->store->isEnabled($userId)) {
            return false;
        }

        return $this->recoveryStore->consume($userId, $code);
    }

    public function regenerateRecoveryCodes(string $userId): ?RecoveryCodesResult
    {
        if (!$this->store->isEnabled($userId)) {
            return null;
        }

        $result = $this->recoveryCodes->generate($this->options->recoveryCount);
        $this->recoveryStore->store($userId, $result->hashedCodes);

        return $result;
    }

    public function remainingRecoveryCodes(string $userId): int
    {
        return $this->recoveryStore->count($userId);
    }

    public function status(string $userId): bool
    {
        return $this->store->isEnabled($userId);
    }

    private function recordFailure(string $action, string $userId, string $reason): void
    {
        $this->audit->record(
            $action,
            AuditOutcome::FAILURE,
            actorId: $userId,
            actorType: AuditAction::ACTOR_USER,
            resource: 'user:' . $userId,
            metadata: ['reason' => $reason],
        );
    }

    private function resolveEnabledSecret(string $userId): ?string
    {
        if ($this->store instanceof VerificationStoreInterface) {
            return $this->store->getEnabledSecret($userId);
        }

        if (!$this->store->isEnabled($userId)) {
            return null;
        }

        return $this->store->getSecret($userId);
    }

    private function compactTotpCode(string $code): ?string
    {
        $digits = $this->options->digits;
        $length = strlen($code);

        if ($length === $digits) {
            return ctype_digit($code) ? $code : null;
        }

        if ($length < $digits || strpbrk($code, " \t\n\r\v\f") === false) {
            return null;
        }

        $compact = strtr($code, [
            ' ' => '',
            "\t" => '',
            "\n" => '',
            "\r" => '',
            "\v" => '',
            "\f" => '',
        ]);

        if (strlen($compact) !== $digits || !ctype_digit($compact)) {
            return null;
        }

        return $compact;
    }

    private static function assertUserId(string $userId): void
    {
        if ($userId === '' || str_contains($userId, "\0")) {
            throw new InvalidArgumentException('User ID must be a non-empty string without null bytes.');
        }
    }
}
