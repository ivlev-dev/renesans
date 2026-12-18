<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use Closure;
use InvalidArgumentException;
use Renesans\TwoFactor\Internal\OtpCode;

class Totp
{
    private readonly Closure $clock;

    private readonly string $hmacAlgorithm;

    public function __construct(
        private readonly TotpAlgorithm $algorithm = TotpAlgorithm::Sha1,
        private readonly int $digits = 6,
        private readonly int $period = 30,
        ?Closure $clock = null,
    ) {
        if ($this->digits < 6 || $this->digits > 8) {
            throw new InvalidArgumentException('TOTP digits must be between 6 and 8.');
        }

        if ($this->period < 1) {
            throw new InvalidArgumentException('TOTP period must be positive.');
        }

        $this->hmacAlgorithm = $this->algorithm->hmacAlgorithm();
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function algorithm(): TotpAlgorithm
    {
        return $this->algorithm;
    }

    public function digits(): int
    {
        return $this->digits;
    }

    public function period(): int
    {
        return $this->period;
    }

    public function generateSecret(int $bytes = 20): string
    {
        if ($bytes < 16 || $bytes > 1024) {
            throw new InvalidArgumentException('TOTP secret size must be between 16 and 1024 bytes.');
        }

        return random_bytes($bytes);
    }

    public function timeStep(int $timestamp): int
    {
        if ($timestamp < 0) {
            throw new InvalidArgumentException('Timestamp must not be negative.');
        }

        return intdiv($timestamp, $this->period);
    }

    public function code(string $secretBytes, int $timeStep): string
    {
        return OtpCode::generate($secretBytes, $timeStep, $this->hmacAlgorithm, $this->digits);
    }

    public function codeAt(string $secretBytes, ?int $timestamp = null): string
    {
        $resolved = $timestamp ?? ($this->clock)();

        if ($resolved < 0) {
            throw new InvalidArgumentException('Timestamp must not be negative.');
        }

        return $this->code($secretBytes, intdiv($resolved, $this->period));
    }

    public function verify(
        string $secretBytes,
        string $code,
        ?int $timestamp = null,
        int $window = 1,
        ?int &$matchedStep = null,
    ): bool {
        $matchedStep = null;

        if ($window < 0) {
            throw new InvalidArgumentException('TOTP verification window must not be negative.');
        }

        $normalized = OtpCode::normalize($code, $this->digits);

        if ($normalized === null) {
            return false;
        }

        $resolved = $timestamp ?? ($this->clock)();
        $step = $this->timeStep($resolved);

        if ($secretBytes === '') {
            throw new InvalidArgumentException('OTP secret must not be empty.');
        }

        $matched = null;

        for ($offset = -$window; $offset <= $window; $offset++) {
            $candidateStep = $step + $offset;

            if ($candidateStep < 0) {
                continue;
            }

            $candidate = OtpCode::generateValidated(
                $secretBytes,
                $candidateStep,
                $this->hmacAlgorithm,
                $this->digits,
            );

            if (hash_equals($candidate, $normalized)) {
                $matched = $candidateStep;
            }
        }

        if ($matched === null) {
            return false;
        }

        $matchedStep = $matched;

        return true;
    }
}
