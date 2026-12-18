<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use InvalidArgumentException;
use Renesans\TwoFactor\Internal\OtpCode;

final class Hotp
{
    private readonly string $hmacAlgorithm;

    public function __construct(
        private readonly TotpAlgorithm $algorithm = TotpAlgorithm::Sha1,
        private readonly int $digits = 6,
    ) {
        if ($this->digits < 6 || $this->digits > 8) {
            throw new InvalidArgumentException('HOTP digits must be between 6 and 8.');
        }

        $this->hmacAlgorithm = $this->algorithm->hmacAlgorithm();
    }

    public function algorithm(): TotpAlgorithm
    {
        return $this->algorithm;
    }

    public function digits(): int
    {
        return $this->digits;
    }

    public function code(string $secretBytes, int $counter, ?int $digits = null): string
    {
        $resolvedDigits = $digits ?? $this->digits;

        return OtpCode::generate($secretBytes, $counter, $this->hmacAlgorithm, $resolvedDigits);
    }

    public function verify(
        string $secretBytes,
        string $code,
        int $counter,
        int $window = 0,
        ?int &$matchedCounter = null,
    ): bool {
        $matchedCounter = null;

        if ($counter < 0) {
            throw new InvalidArgumentException('HOTP counter must not be negative.');
        }

        if ($window < 0) {
            throw new InvalidArgumentException('HOTP verification window must not be negative.');
        }

        $normalized = OtpCode::normalize($code, $this->digits);

        if ($normalized === null) {
            return false;
        }

        if ($secretBytes === '') {
            throw new InvalidArgumentException('OTP secret must not be empty.');
        }

        $matched = null;

        for ($offset = -$window; $offset <= $window; $offset++) {
            $candidateCounter = $counter + $offset;

            if ($candidateCounter < 0) {
                continue;
            }

            $candidate = OtpCode::generateValidated(
                $secretBytes,
                $candidateCounter,
                $this->hmacAlgorithm,
                $this->digits,
            );

            if (hash_equals($candidate, $normalized)) {
                $matched = $candidateCounter;
            }
        }

        if ($matched === null) {
            return false;
        }

        $matchedCounter = $matched;

        return true;
    }

    public function resync(
        string $secretBytes,
        string $code,
        int $lastCounter,
        int $lookahead = 10,
        ?int &$matchedCounter = null,
    ): ?int {
        $matchedCounter = null;

        if ($lastCounter < 0) {
            throw new InvalidArgumentException('HOTP last counter must not be negative.');
        }

        if ($lookahead < 0) {
            throw new InvalidArgumentException('HOTP lookahead must not be negative.');
        }

        $normalized = OtpCode::normalize($code, $this->digits);

        if ($normalized === null) {
            return null;
        }

        if ($secretBytes === '') {
            throw new InvalidArgumentException('OTP secret must not be empty.');
        }

        $matched = null;

        for ($counter = $lastCounter; $counter <= $lastCounter + $lookahead; $counter++) {
            $candidate = OtpCode::generateValidated(
                $secretBytes,
                $counter,
                $this->hmacAlgorithm,
                $this->digits,
            );

            if (hash_equals($candidate, $normalized)) {
                $matched = $counter;
            }
        }

        if ($matched === null) {
            return null;
        }

        $matchedCounter = $matched;

        return $matched;
    }
}
