<?php

declare(strict_types=1);

namespace Renesans\Password;

use InvalidArgumentException;

final readonly class PasswordHasherOptions
{
    public const int MIN_MEMORY_COST = 8;
    public const int MIN_TIME_COST = 1;
    public const int MIN_THREADS = 1;
    public const int MIN_HASH_LENGTH = 16;
    public const int MAX_HASH_LENGTH = 1024;
    public const int MIN_BCRYPT_COST = 4;
    public const int MAX_BCRYPT_COST = 31;

    /**
     * @var array<string, int>
     */
    private array $phpOptions;

    public function __construct(
        public PasswordAlgorithm $algorithm = PasswordAlgorithm::Argon2id,
        public int $memoryCost = 65536,
        public int $timeCost = 4,
        public int $threads = 2,
        public ?int $hashLength = null,
        public int $bcryptCost = 12,
    ) {
        if ($this->memoryCost < self::MIN_MEMORY_COST) {
            throw new InvalidArgumentException(sprintf(
                'Argon2 memory cost must be at least %d KiB.',
                self::MIN_MEMORY_COST,
            ));
        }

        if ($this->timeCost < self::MIN_TIME_COST) {
            throw new InvalidArgumentException(sprintf(
                'Argon2 time cost must be at least %d.',
                self::MIN_TIME_COST,
            ));
        }

        if ($this->threads < self::MIN_THREADS) {
            throw new InvalidArgumentException(sprintf(
                'Argon2 threads count must be at least %d.',
                self::MIN_THREADS,
            ));
        }

        if ($this->memoryCost < $this->threads * self::MIN_MEMORY_COST) {
            throw new InvalidArgumentException(sprintf(
                'Argon2 memory cost must be at least %d KiB for %d thread(s).',
                $this->threads * self::MIN_MEMORY_COST,
                $this->threads,
            ));
        }

        if ($this->hashLength !== null
            && ($this->hashLength < self::MIN_HASH_LENGTH || $this->hashLength > self::MAX_HASH_LENGTH)
        ) {
            throw new InvalidArgumentException(sprintf(
                'Argon2 hash length must be between %d and %d bytes.',
                self::MIN_HASH_LENGTH,
                self::MAX_HASH_LENGTH,
            ));
        }

        if ($this->bcryptCost < self::MIN_BCRYPT_COST || $this->bcryptCost > self::MAX_BCRYPT_COST) {
            throw new InvalidArgumentException(sprintf(
                'Bcrypt cost must be between %d and %d.',
                self::MIN_BCRYPT_COST,
                self::MAX_BCRYPT_COST,
            ));
        }

        if ($this->algorithm === PasswordAlgorithm::Bcrypt) {
            $this->phpOptions = ['cost' => $this->bcryptCost];
        } else {
            $options = [
                'memory_cost' => $this->memoryCost,
                'time_cost' => $this->timeCost,
                'threads' => $this->threads,
            ];

            if ($this->hashLength !== null) {
                $options['hash_length'] = $this->hashLength;
            }

            $this->phpOptions = $options;
        }
    }

    /**
     * @return array<string, int>
     */
    public function toPhpOptions(): array
    {
        return $this->phpOptions;
    }

    public function withAlgorithm(PasswordAlgorithm $algorithm): self
    {
        return new self(
            algorithm: $algorithm,
            memoryCost: $this->memoryCost,
            timeCost: $this->timeCost,
            threads: $this->threads,
            hashLength: $this->hashLength,
            bcryptCost: $this->bcryptCost,
        );
    }
}
