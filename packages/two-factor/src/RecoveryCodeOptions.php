<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use InvalidArgumentException;

final readonly class RecoveryCodeOptions
{
    public const string ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        public int $count = 10,
        public int $length = 10,
        public int $segments = 2,
        public ?string $pepper = null,
    ) {
        if ($this->pepper !== null && trim($this->pepper) === '') {
            throw new InvalidArgumentException('Recovery code pepper must not be empty.');
        }

        if ($this->count < 1 || $this->count > 100) {
            throw new InvalidArgumentException('Recovery code count must be between 1 and 100.');
        }

        if ($this->length < 4 || $this->length > 128) {
            throw new InvalidArgumentException('Recovery code length must be between 4 and 128 characters.');
        }

        if ($this->segments < 1 || $this->segments > $this->length) {
            throw new InvalidArgumentException('Recovery code segments must be between 1 and the code length.');
        }

        if ($this->length % $this->segments !== 0) {
            throw new InvalidArgumentException('Recovery code length must be divisible by segments.');
        }
    }

    public function withCount(int $count): self
    {
        return new self($count, $this->length, $this->segments, $this->pepper);
    }

    public function withLength(int $length): self
    {
        return new self($this->count, $length, $this->segments, $this->pepper);
    }
}
