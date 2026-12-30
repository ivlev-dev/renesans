<?php

declare(strict_types=1);

namespace Renesans\Password\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Password\PasswordException;
use Renesans\Password\PasswordPolicy;
use Renesans\Password\PasswordPolicyException;
use Renesans\Password\PasswordPolicyResult;

final class PasswordPolicyTest extends TestCase
{
    #[Test]
    public function defaultsAreExposed(): void
    {
        $policy = PasswordPolicy::defaults();

        self::assertSame(8, $policy->minLength);
        self::assertSame(128, $policy->maxLength);
        self::assertNull($policy->maxBytes);
        self::assertTrue($policy->requireUppercase);
        self::assertTrue($policy->requireLowercase);
        self::assertTrue($policy->requireDigit);
        self::assertFalse($policy->requireSymbol);
        self::assertFalse($policy->forbidWhitespace);
    }

    #[Test]
    public function bcryptCompatiblePresetLimitsBytes(): void
    {
        $policy = PasswordPolicy::bcryptCompatible();

        self::assertSame(PasswordPolicy::BCRYPT_MAX_BYTES, $policy->maxBytes);
        self::assertSame(72, $policy->maxBytes);
    }

    #[Test]
    public function policyCanBeDerivedFromHasherAlgorithm(): void
    {
        $bcrypt = new \Renesans\Password\PasswordHasher(new \Renesans\Password\PasswordHasherOptions(
            algorithm: \Renesans\Password\PasswordAlgorithm::Bcrypt,
            bcryptCost: 4,
        ));
        $argon = new \Renesans\Password\PasswordHasher(new \Renesans\Password\PasswordHasherOptions(
            memoryCost: 1024,
            timeCost: 1,
            threads: 1,
        ));

        $bcryptPolicy = PasswordPolicy::forHasher($bcrypt);
        $argonPolicy = PasswordPolicy::forHasher($argon);

        self::assertSame(72, $bcryptPolicy->maxBytes);
        self::assertNull($argonPolicy->maxBytes);
        self::assertSame(72, PasswordPolicy::fromHasherOptions($bcrypt->options())->maxBytes);
        self::assertTrue($bcryptPolicy->validate(str_repeat('Aa1', 24))->isValid());
        self::assertFalse($bcryptPolicy->validate(str_repeat('Aa1', 25))->isValid());
        self::assertTrue($argonPolicy->validate(str_repeat('Aa1', 40))->isValid());
    }

    #[Test]
    public function acceptsValidPassword(): void
    {
        $policy = new PasswordPolicy();
        $result = $policy->validate('Password1');

        self::assertInstanceOf(PasswordPolicyResult::class, $result);
        self::assertTrue($result->isValid());
        self::assertSame([], $result->getErrors());
        self::assertNull($result->firstError());
        self::assertSame(0, $result->count());
        $policy->assertValid('Password1');
    }

    #[Test]
    public function reportsAllMissingRequirements(): void
    {
        $policy = new PasswordPolicy(minLength: 12, requireSymbol: true);
        $result = $policy->validate('short');

        self::assertFalse($result->isValid());
        self::assertCount(4, $result->getErrors());
        self::assertSame($result->getErrors()[0], $result->firstError());
        self::assertSame(4, $result->count());

        $joined = implode(' ', $result->getErrors());
        self::assertStringContainsString('12', $joined);
        self::assertStringContainsString('uppercase', $joined);
        self::assertStringContainsString('digit', $joined);
        self::assertStringContainsString('symbol', $joined);
    }

    #[Test]
    public function enforcesLengthBoundaries(): void
    {
        $policy = new PasswordPolicy(
            minLength: 4,
            maxLength: 6,
            requireUppercase: false,
            requireLowercase: false,
            requireDigit: false,
        );

        self::assertFalse($policy->validate('abc')->isValid());
        self::assertTrue($policy->validate('abcd')->isValid());
        self::assertTrue($policy->validate('abcdef')->isValid());
        self::assertFalse($policy->validate('abcdefg')->isValid());
    }

    #[Test]
    public function requiresEachCharacterClass(): void
    {
        $policy = new PasswordPolicy(
            minLength: 1,
            maxLength: null,
            requireUppercase: true,
            requireLowercase: true,
            requireDigit: true,
            requireSymbol: true,
        );

        self::assertTrue($policy->validate('Aa1!')->isValid());
        self::assertFalse($policy->validate('aa1!')->isValid());
        self::assertFalse($policy->validate('AA1!')->isValid());
        self::assertFalse($policy->validate('Aaa!')->isValid());
        self::assertFalse($policy->validate('Aa11')->isValid());
    }

    #[Test]
    public function uppercaseAndLowercaseCanBeDisabled(): void
    {
        $policy = new PasswordPolicy(
            minLength: 3,
            requireUppercase: false,
            requireLowercase: false,
            requireDigit: false,
        );

        self::assertTrue($policy->validate('abc')->isValid());
        self::assertTrue($policy->validate('123')->isValid());
    }

    #[Test]
    public function handlesMultibyteCharacters(): void
    {
        $policy = new PasswordPolicy(
            minLength: 3,
            maxLength: 3,
            requireUppercase: true,
            requireLowercase: true,
            requireDigit: true,
            requireSymbol: false,
        );

        self::assertTrue($policy->validate('Яя1')->isValid());
        self::assertFalse($policy->validate('Яя')->isValid());
        self::assertFalse($policy->validate('Яя12')->isValid());
    }

    #[Test]
    public function multibyteSymbolIsDetected(): void
    {
        $policy = new PasswordPolicy(
            minLength: 2,
            maxLength: null,
            requireUppercase: false,
            requireLowercase: false,
            requireDigit: false,
            requireSymbol: true,
        );

        self::assertTrue($policy->validate('a№')->isValid());
        self::assertFalse($policy->validate('аб')->isValid());
    }

    #[Test]
    public function forbidWhitespaceRejectsAnyWhitespace(): void
    {
        $policy = new PasswordPolicy(
            minLength: 1,
            maxLength: null,
            requireUppercase: false,
            requireLowercase: false,
            requireDigit: false,
            forbidWhitespace: true,
        );

        self::assertFalse($policy->validate('has space')->isValid());
        self::assertFalse($policy->validate("tab\there")->isValid());
        self::assertTrue($policy->validate('nospaces')->isValid());
    }

    #[Test]
    public function emptyPasswordIsRejectedByDefault(): void
    {
        $result = PasswordPolicy::defaults()->validate('');

        self::assertFalse($result->isValid());
        self::assertNotEmpty($result->getErrors());
    }

    #[Test]
    public function emptyPasswordCanBeAllowedExplicitly(): void
    {
        $policy = new PasswordPolicy(
            minLength: 0,
            maxLength: null,
            requireUppercase: false,
            requireLowercase: false,
            requireDigit: false,
        );

        self::assertTrue($policy->validate('')->isValid());
    }

    #[Test]
    public function maxBytesBoundaryIsEnforced(): void
    {
        $policy = new PasswordPolicy(
            minLength: 1,
            maxLength: null,
            maxBytes: 72,
            requireUppercase: false,
            requireLowercase: false,
            requireDigit: false,
        );

        self::assertTrue($policy->validate(str_repeat('a', 72))->isValid());
        self::assertFalse($policy->validate(str_repeat('a', 73))->isValid());
    }

    #[Test]
    public function defaultPolicyDoesNotBreakLongArgon2Passwords(): void
    {
        $password = str_repeat('A1b', 40);

        self::assertTrue(PasswordPolicy::defaults()->validate($password)->isValid());
        self::assertFalse(PasswordPolicy::bcryptCompatible()->validate($password)->isValid());
    }

    #[Test]
    public function assertValidThrowsPasswordPolicyException(): void
    {
        $policy = PasswordPolicy::defaults();

        try {
            $policy->assertValid('weak');
            self::fail('Expected exception was not thrown');
        } catch (PasswordPolicyException $exception) {
            self::assertInstanceOf(PasswordException::class, $exception);
            self::assertInstanceOf(\RuntimeException::class, $exception);
            self::assertFalse($exception->getResult()->isValid());
            self::assertSame($policy->validate('weak')->getErrors(), $exception->getErrors());
            self::assertStringContainsString('Password', $exception->getMessage());
        }
    }

    #[Test]
    public function policyExceptionAcceptsCustomMessage(): void
    {
        $result = new PasswordPolicyResult(['bad']);
        $exception = new PasswordPolicyException($result, 'Custom message');

        self::assertSame('Custom message', $exception->getMessage());
        self::assertSame($result, $exception->getResult());
        self::assertSame(['bad'], $exception->getErrors());
    }

    #[Test]
    public function rejectsNegativeMinLength(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PasswordPolicy(minLength: -1);
    }

    #[Test]
    public function rejectsMaxLengthSmallerThanMinLength(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PasswordPolicy(minLength: 10, maxLength: 5);
    }

    #[Test]
    public function rejectsNonPositiveMaxBytes(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PasswordPolicy(maxBytes: 0);
    }

    #[Test]
    public function asciiFastPathReportsMissingClassesAndWhitespace(): void
    {
        $policy = new PasswordPolicy(
            minLength: 0,
            maxLength: null,
            requireUppercase: true,
            requireLowercase: true,
            requireDigit: true,
            requireSymbol: true,
            forbidWhitespace: true,
        );

        $errors = $policy->validate("abc\tdef")->getErrors();

        self::assertSame([
            'Password must contain at least one uppercase letter.',
            'Password must contain at least one digit.',
            'Password must contain at least one symbol.',
            'Password must not contain whitespace.',
        ], $errors);

        self::assertTrue($policy->validate('Abc1!')->isValid());
        self::assertSame([
            'Password must not contain whitespace.',
        ], $policy->validate("Abc1!\n")->getErrors());
    }

    #[Test]
    public function unicodeFastPathHandlesAllCharacterClasses(): void
    {
        $policy = new PasswordPolicy(
            minLength: 4,
            maxLength: null,
            requireUppercase: true,
            requireLowercase: true,
            requireDigit: true,
            requireSymbol: true,
            forbidWhitespace: true,
        );

        self::assertTrue($policy->validate('Яя1№')->isValid());
        self::assertSame([
            'Password must contain at least one uppercase letter.',
        ], $policy->validate('яя1№')->getErrors());
        self::assertSame([
            'Password must contain at least one lowercase letter.',
        ], $policy->validate('ЯЯ1№')->getErrors());
        self::assertSame([
            'Password must contain at least one digit.',
        ], $policy->validate('ЯяA№')->getErrors());
        self::assertSame([
            'Password must contain at least one symbol.',
        ], $policy->validate('Яя1A')->getErrors());
        self::assertSame([
            'Password must contain at least one symbol.',
            'Password must not contain whitespace.',
        ], $policy->validate("Яя1A\u{00A0}")->getErrors());
    }

    #[Test]
    public function unicodeLengthUsesCharactersNotBytes(): void
    {
        $policy = new PasswordPolicy(
            minLength: 3,
            maxLength: 4,
            requireUppercase: false,
            requireLowercase: false,
            requireDigit: false,
        );

        self::assertTrue($policy->validate('прив')->isValid());
        self::assertFalse($policy->validate('привет')->isValid());
        self::assertSame([
            'Password must be at least 5 characters long.',
        ], (new PasswordPolicy(
            minLength: 5,
            maxLength: null,
            requireUppercase: false,
            requireLowercase: false,
            requireDigit: false,
        ))->validate('аб')->getErrors());
    }
}
