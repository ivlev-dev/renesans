<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

final readonly class EnrollmentResult
{
    /**
     * @param list<string> $recoveryCodes
     * @param list<string> $hashedRecoveryCodes
     */
    public function __construct(
        public string $secret,
        public string $uri,
        public array $recoveryCodes,
        public array $hashedRecoveryCodes,
    ) {
    }

    public function secretBase32(): string
    {
        return Base32::encode($this->secret);
    }
}
