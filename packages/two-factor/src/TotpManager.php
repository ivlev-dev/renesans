<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use Closure;
use InvalidArgumentException;

class TotpManager
{
    private readonly Closure $clock;

    public function __construct(
        private readonly Totp $totp,
        private readonly TimeStepStoreInterface $timeStepStore,
        ?Closure $clock = null,
        private readonly int $window = 1,
    ) {
        if ($this->window < 0) {
            throw new InvalidArgumentException('TOTP verification window must not be negative.');
        }

        $this->clock = $clock ?? static fn (): int => time();
    }

    public function totp(): Totp
    {
        return $this->totp;
    }

    public function timeStepStore(): TimeStepStoreInterface
    {
        return $this->timeStepStore;
    }

    public function window(): int
    {
        return $this->window;
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    public function generateSecret(int $bytes = 20): string
    {
        return $this->totp->generateSecret($bytes);
    }

    public function provisioningUri(
        string $issuer,
        string $accountName,
        string $secretBytes,
        ?int $digits = null,
        ?int $period = null,
        ?TotpAlgorithm $algorithm = null,
    ): string {
        $issuer = trim($issuer);
        $accountName = trim($accountName);

        if ($issuer === '') {
            throw new InvalidArgumentException('Issuer must not be empty.');
        }

        if ($accountName === '') {
            throw new InvalidArgumentException('Account name must not be empty.');
        }

        if ($secretBytes === '') {
            throw new InvalidArgumentException('TOTP secret must not be empty.');
        }

        $resolvedDigits = $digits ?? $this->totp->digits();
        $resolvedPeriod = $period ?? $this->totp->period();
        $resolvedAlgorithm = $algorithm ?? $this->totp->algorithm();

        if ($resolvedDigits < 6 || $resolvedDigits > 8) {
            throw new InvalidArgumentException('TOTP digits must be between 6 and 8.');
        }

        if ($resolvedPeriod < 1) {
            throw new InvalidArgumentException('TOTP period must be positive.');
        }

        return 'otpauth://totp/'
            . rawurlencode($issuer . ':' . $accountName)
            . '?secret=' . Base32::encode($secretBytes)
            . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=' . $resolvedAlgorithm->uriName()
            . '&digits=' . $resolvedDigits
            . '&period=' . $resolvedPeriod;
    }

    public function code(string $secretBytes, ?int $timestamp = null): string
    {
        $resolved = $timestamp ?? $this->now();

        return $this->totp->code($secretBytes, $this->totp->timeStep($resolved));
    }

    public function verifyCode(
        string $secretBytes,
        string $code,
        ?int $timestamp = null,
        ?int $window = null,
        ?int &$matchedStep = null,
    ): bool {
        return $this->totp->verify(
            $secretBytes,
            $code,
            $timestamp ?? $this->now(),
            $window ?? $this->window,
            $matchedStep,
        );
    }

    public function verifyWithReplayProtection(
        string $identifier,
        string $secretBytes,
        string $code,
        ?int $timestamp = null,
        ?int $window = null,
        ?int &$matchedStep = null,
    ): bool {
        $matchedStep = null;

        if ($identifier === '' || str_contains($identifier, "\0")) {
            throw new InvalidArgumentException('Replay protection identifier must be a non-empty string without null bytes.');
        }

        $effectiveWindow = $window ?? $this->window;
        $resolvedTime = $timestamp ?? $this->now();
        $matched = null;

        if (!$this->totp->verify($secretBytes, $code, $resolvedTime, $effectiveWindow, $matched)) {
            return false;
        }

        if ($matched === null) {
            return false;
        }

        $expiresAt = $resolvedTime + $this->totp->period() * (2 * $effectiveWindow + 3);

        if (!$this->timeStepStore->reserve($identifier, $matched, $expiresAt)) {
            return false;
        }

        $matchedStep = $matched;

        return true;
    }
}
