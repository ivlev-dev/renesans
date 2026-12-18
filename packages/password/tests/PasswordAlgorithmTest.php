<?php

declare(strict_types=1);

namespace Renesans\Password\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Password\PasswordAlgorithm;
use Renesans\Password\PasswordException;

final class PasswordAlgorithmTest extends TestCase
{
    #[Test]
    public function defaultIsArgon2id(): void
    {
        self::assertSame(PasswordAlgorithm::Argon2id, PasswordAlgorithm::default());
        self::assertSame('argon2id', PasswordAlgorithm::Argon2id->value);
    }

    #[Test]
    public function allAlgorithmsAreAvailableInContainer(): void
    {
        foreach (PasswordAlgorithm::cases() as $algorithm) {
            self::assertTrue($algorithm->isAvailable());
            $algorithm->assertAvailable();
        }
    }

    #[Test]
    public function passwordAlgoMatchesPhpConstant(): void
    {
        self::assertSame(PASSWORD_ARGON2ID, PasswordAlgorithm::Argon2id->passwordAlgo());
        self::assertSame(PASSWORD_ARGON2I, PasswordAlgorithm::Argon2i->passwordAlgo());
        self::assertSame(PASSWORD_BCRYPT, PasswordAlgorithm::Bcrypt->passwordAlgo());
    }

    #[Test]
    public function hashPrefixesMatchHashFormat(): void
    {
        self::assertSame('argon2id', PasswordAlgorithm::Argon2id->hashPrefix());
        self::assertSame('argon2i', PasswordAlgorithm::Argon2i->hashPrefix());
        self::assertSame('2y', PasswordAlgorithm::Bcrypt->hashPrefix());
    }

    #[Test]
    public function passwordAlgoReturnsAvailableConstant(): void
    {
        self::assertContains(PasswordAlgorithm::Argon2id->passwordAlgo(), password_algos());
        self::assertContains(PasswordAlgorithm::Argon2i->passwordAlgo(), password_algos());
        self::assertContains(PasswordAlgorithm::Bcrypt->passwordAlgo(), password_algos());
    }

    #[Test]
    public function passwordExceptionExtendsRuntimeException(): void
    {
        $exception = new PasswordException('error');

        self::assertInstanceOf(\RuntimeException::class, $exception);
        self::assertSame('error', $exception->getMessage());
    }
}
