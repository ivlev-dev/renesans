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
    public function argon2idAndBcryptAreAvailable(): void
    {
        foreach ([PasswordAlgorithm::Argon2id, PasswordAlgorithm::Bcrypt] as $algorithm) {
            self::assertTrue($algorithm->isAvailable());
            $algorithm->assertAvailable();
        }
    }

    #[Test]
    public function argon2iAvailabilityMatchesActualHashProbe(): void
    {
        $algorithm = PasswordAlgorithm::Argon2i;

        if ($algorithm->isAvailable()) {
            $hash = password_hash('probe', PASSWORD_ARGON2I, [
                'memory_cost' => 1024,
                'time_cost' => 1,
                'threads' => 1,
            ]);
            self::assertStringStartsWith('$argon2i$', $hash);
            $algorithm->assertAvailable();
            self::assertSame(PASSWORD_ARGON2I, $algorithm->passwordAlgo());

            return;
        }

        self::assertFalse($algorithm->isAvailable());

        try {
            $algorithm->assertAvailable();
            self::fail('Expected PasswordException for unavailable Argon2i');
        } catch (PasswordException $exception) {
            self::assertStringContainsString('argon2i', $exception->getMessage());
            self::assertStringContainsString('not available', $exception->getMessage());
        }

        self::markTestSkipped(sprintf(
            'Argon2i указан в password_algos(), но password_hash() бросил ValueError на PHP %s; используется Argon2id/Bcrypt.',
            PHP_VERSION,
        ));
    }

    #[Test]
    public function passwordAlgoMatchesPhpConstant(): void
    {
        self::assertSame(PASSWORD_ARGON2ID, PasswordAlgorithm::Argon2id->passwordAlgo());
        self::assertSame(PASSWORD_BCRYPT, PasswordAlgorithm::Bcrypt->passwordAlgo());

        if (PasswordAlgorithm::Argon2i->isAvailable()) {
            self::assertSame(PASSWORD_ARGON2I, PasswordAlgorithm::Argon2i->passwordAlgo());
        } else {
            try {
                PasswordAlgorithm::Argon2i->passwordAlgo();
                self::fail('Expected PasswordException for unavailable Argon2i');
            } catch (PasswordException) {
                self::addToAssertionCount(1);
            }
        }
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
        foreach (PasswordAlgorithm::cases() as $algorithm) {
            if (!$algorithm->isAvailable()) {
                try {
                    $algorithm->passwordAlgo();
                    self::fail('Expected PasswordException for unavailable algorithm ' . $algorithm->value);
                } catch (PasswordException $exception) {
                    self::assertStringContainsString($algorithm->value, $exception->getMessage());
                }

                continue;
            }

            self::assertContains($algorithm->passwordAlgo(), password_algos());
        }
    }

    #[Test]
    public function passwordExceptionExtendsRuntimeException(): void
    {
        $exception = new PasswordException('error');

        self::assertInstanceOf(\RuntimeException::class, $exception);
        self::assertSame('error', $exception->getMessage());
    }
}
