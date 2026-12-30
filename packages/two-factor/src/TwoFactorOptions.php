<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use Closure;
use InvalidArgumentException;

final readonly class TwoFactorOptions
{
    /**
     * @var (Closure(): int)|null
     */
    public ?Closure $clock;

    public function __construct(
        public string $issuer = 'Renesans',
        public int $digits = 6,
        public int $period = 30,
        public TotpAlgorithm $algorithm = TotpAlgorithm::Sha1,
        public int $window = 1,
        public int $recoveryCount = 10,
        public int $recoveryLength = 10,
        public int $recoverySegments = 2,
        public int $challengeTtl = 300,
        public int $maxAttempts = 5,
        public int $secretBytes = 20,
        ?Closure $clock = null,
        public bool $allowInMemoryReplayProtection = false,
        public int $maxVerificationAttempts = 10,
        public int $verificationDecaySeconds = 60,
        public int $maxEnrollmentAttempts = 10,
        public int $enrollmentDecaySeconds = 60,
        public ?string $recoveryPepper = null,
    ) {
        if (trim($this->issuer) === '') {
            throw new InvalidArgumentException('Issuer must not be empty.');
        }

        if ($this->digits < 6 || $this->digits > 8) {
            throw new InvalidArgumentException('TOTP digits must be between 6 and 8.');
        }

        if ($this->period < 1) {
            throw new InvalidArgumentException('TOTP period must be positive.');
        }

        if ($this->window < 0) {
            throw new InvalidArgumentException('TOTP verification window must not be negative.');
        }

        new RecoveryCodeOptions($this->recoveryCount, $this->recoveryLength, $this->recoverySegments, $this->recoveryPepper);

        if ($this->challengeTtl < 1) {
            throw new InvalidArgumentException('Challenge TTL must be positive.');
        }

        if ($this->maxAttempts < 1) {
            throw new InvalidArgumentException('Maximum challenge attempts must be positive.');
        }

        if ($this->secretBytes < 16 || $this->secretBytes > 1024) {
            throw new InvalidArgumentException('Secret size must be between 16 and 1024 bytes.');
        }

        if ($this->maxVerificationAttempts < 1 || $this->maxEnrollmentAttempts < 1) {
            throw new InvalidArgumentException('Maximum verification attempts must be positive.');
        }

        if ($this->verificationDecaySeconds < 1 || $this->enrollmentDecaySeconds < 1) {
            throw new InvalidArgumentException('Verification throttling decay must be positive.');
        }

        $this->clock = $clock;
    }

    public function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    public function recoveryOptions(): RecoveryCodeOptions
    {
        return new RecoveryCodeOptions($this->recoveryCount, $this->recoveryLength, $this->recoverySegments, $this->recoveryPepper);
    }
}
