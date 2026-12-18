<?php

declare(strict_types=1);

namespace Renesans\Password\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Password\PasswordAlgorithm;
use Renesans\Password\PasswordHasherOptions;

final class PasswordHasherOptionsTest extends TestCase
{
    #[Test]
    public function defaultsUseOwaspClassArgon2id(): void
    {
        $options = new PasswordHasherOptions();

        self::assertSame(PasswordAlgorithm::Argon2id, $options->algorithm);
        self::assertSame(65536, $options->memoryCost);
        self::assertSame(4, $options->timeCost);
        self::assertSame(2, $options->threads);
        self::assertNull($options->hashLength);
        self::assertSame(12, $options->bcryptCost);
    }

    #[Test]
    public function argonOptionsContainArgonParameters(): void
    {
        $options = new PasswordHasherOptions(
            algorithm: PasswordAlgorithm::Argon2id,
            memoryCost: 1024,
            timeCost: 1,
            threads: 1,
            hashLength: 32,
        );

        self::assertSame(
            [
                'memory_cost' => 1024,
                'time_cost' => 1,
                'threads' => 1,
                'hash_length' => 32,
            ],
            $options->toPhpOptions(),
        );
    }

    #[Test]
    public function argonOptionsWithoutHashLengthOmitIt(): void
    {
        $options = new PasswordHasherOptions(memoryCost: 1024, timeCost: 1, threads: 1);

        self::assertSame(
            [
                'memory_cost' => 1024,
                'time_cost' => 1,
                'threads' => 1,
            ],
            $options->toPhpOptions(),
        );
    }

    #[Test]
    public function bcryptOptionsContainOnlyCost(): void
    {
        $options = new PasswordHasherOptions(
            algorithm: PasswordAlgorithm::Bcrypt,
            memoryCost: 1024,
            timeCost: 1,
            threads: 1,
            hashLength: 32,
            bcryptCost: 10,
        );

        self::assertSame(['cost' => 10], $options->toPhpOptions());
    }

    #[Test]
    public function withAlgorithmPreservesOtherOptions(): void
    {
        $options = new PasswordHasherOptions(memoryCost: 1024, timeCost: 1, threads: 1, hashLength: 32, bcryptCost: 10);
        $bcrypt = $options->withAlgorithm(PasswordAlgorithm::Bcrypt);

        self::assertSame(PasswordAlgorithm::Bcrypt, $bcrypt->algorithm);
        self::assertSame(1024, $bcrypt->memoryCost);
        self::assertSame(1, $bcrypt->timeCost);
        self::assertSame(1, $bcrypt->threads);
        self::assertSame(32, $bcrypt->hashLength);
        self::assertSame(10, $bcrypt->bcryptCost);
    }

    #[Test]
    public function rejectsMemoryCostBelowMinimum(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PasswordHasherOptions(memoryCost: 7);
    }

    #[Test]
    public function rejectsMemoryCostBelowEightTimesThreads(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PasswordHasherOptions(memoryCost: 16, threads: 3);
    }

    #[Test]
    public function rejectsNonPositiveTimeCost(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PasswordHasherOptions(timeCost: 0);
    }

    #[Test]
    public function rejectsNonPositiveThreads(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PasswordHasherOptions(threads: 0);
    }

    #[Test]
    public function rejectsTooSmallHashLength(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PasswordHasherOptions(hashLength: 15);
    }

    #[Test]
    public function rejectsTooLargeHashLength(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PasswordHasherOptions(hashLength: 1025);
    }

    #[Test]
    public function rejectsBcryptCostBelowMinimum(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PasswordHasherOptions(bcryptCost: 3);
    }

    #[Test]
    public function rejectsBcryptCostAboveMaximum(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PasswordHasherOptions(bcryptCost: 32);
    }

    #[Test]
    public function acceptsBoundaryValues(): void
    {
        $low = new PasswordHasherOptions(timeCost: 1, threads: 1, memoryCost: 8, hashLength: 16, bcryptCost: 4);
        $high = new PasswordHasherOptions(memoryCost: 1000, hashLength: 1024, bcryptCost: 31);

        self::assertSame(8, $low->memoryCost);
        self::assertSame(16, $low->hashLength);
        self::assertSame(4, $low->bcryptCost);
        self::assertSame(1024, $high->hashLength);
        self::assertSame(31, $high->bcryptCost);
    }
}
