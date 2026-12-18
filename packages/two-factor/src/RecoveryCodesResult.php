<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

final readonly class RecoveryCodesResult
{
    /**
     * @param list<string> $plainCodes
     * @param list<string> $hashedCodes
     */
    public function __construct(
        public array $plainCodes,
        public array $hashedCodes,
    ) {
        if (count($this->plainCodes) !== count($this->hashedCodes)) {
            throw new \InvalidArgumentException('Plain and hashed recovery code counts must match.');
        }
    }

    public function count(): int
    {
        return count($this->plainCodes);
    }

    public function isEmpty(): bool
    {
        return $this->plainCodes === [];
    }
}
