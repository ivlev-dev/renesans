<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\TwoFactor\InMemoryRecoveryCodeStore;
use Renesans\TwoFactor\RecoveryCodeManager;
use Renesans\TwoFactor\RecoveryCodeOptions;
use Renesans\TwoFactor\RecoveryCodesResult;
use Renesans\TwoFactor\Tests\Support\TwoFactorTestSupport;

final class RecoveryCodeTest extends TestCase
{
    use TwoFactorTestSupport;

    private function manager(?RecoveryCodeOptions $options = null): RecoveryCodeManager
    {
        return new RecoveryCodeManager($this->fastHasher(), $options ?? new RecoveryCodeOptions());
    }

    #[Test]
    public function optionsDefaultsAndValidation(): void
    {
        $options = new RecoveryCodeOptions();

        self::assertSame(10, $options->count);
        self::assertSame(10, $options->length);
        self::assertSame(2, $options->segments);
        self::assertSame(4, $options->withCount(4)->withLength(12)->count);
        self::assertSame(12, $options->withCount(4)->withLength(12)->length);
        self::assertSame(4, $options->withCount(4)->count);

        foreach (
            [
                [0, 10, 2],
                [101, 10, 2],
                [5, 3, 1],
                [5, 129, 2],
                [5, 10, 0],
                [5, 10, 11],
                [5, 10, 3],
            ] as [$count, $length, $segments]
        ) {
            try {
                new RecoveryCodeOptions($count, $length, $segments);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function generatesFormattedCodesAndHashes(): void
    {
        $hasher = $this->fastHasher();
        $manager = new RecoveryCodeManager($hasher);
        $result = $manager->generate();

        self::assertInstanceOf(RecoveryCodesResult::class, $result);
        self::assertSame(10, $result->count());
        self::assertFalse($result->isEmpty());
        self::assertCount(10, $result->plainCodes);
        self::assertCount(10, $result->hashedCodes);
        self::assertSame($result->plainCodes, array_values(array_unique($result->plainCodes)));

        foreach ($result->plainCodes as $code) {
            self::assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{5}-[A-HJ-NP-Z2-9]{5}$/', $code);
        }

        foreach ($result->hashedCodes as $index => $hash) {
            self::assertNotSame($result->plainCodes[$index], $hash);
            self::assertNotSame($manager->normalize($result->plainCodes[$index]), $hash);
            self::assertStringStartsWith('$argon2id$', $hash);
            self::assertTrue($hasher->verify($manager->normalize($result->plainCodes[$index]), $hash));
        }
    }

    #[Test]
    public function supportsCustomCountLengthAndSegments(): void
    {
        $manager = $this->manager(new RecoveryCodeOptions(count: 4, length: 12, segments: 3));
        $result = $manager->generate();
        $custom = $manager->generate(2);

        self::assertCount(4, $result->plainCodes);
        self::assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/', $result->plainCodes[0]);
        self::assertCount(2, $custom->plainCodes);

        $single = $this->manager(new RecoveryCodeOptions(count: 1, length: 8, segments: 1));
        $one = $single->generate();
        self::assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{8}$/', $one->plainCodes[0]);
    }

    #[Test]
    public function generateRejectsInvalidCount(): void
    {
        $manager = $this->manager();

        foreach ([0, -1, 101] as $count) {
            try {
                $manager->generate($count);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function resultRejectsMismatchedCounts(): void
    {
        $result = new RecoveryCodesResult(['ABCD-EFGH'], ['hash']);

        self::assertSame(1, $result->count());
        self::assertFalse($result->isEmpty());
        self::assertTrue((new RecoveryCodesResult([], []))->isEmpty());

        $this->expectException(InvalidArgumentException::class);
        new RecoveryCodesResult(['A'], []);
    }

    #[Test]
    public function normalizesUserInput(): void
    {
        $manager = $this->manager();

        self::assertSame('ABCDE12345', $manager->normalize('abcde-12345'));
        self::assertSame('ABCDE12345', $manager->normalize("  AbCdE - 12345 \t"));
        self::assertSame('', $manager->normalize(' - '));
    }

    #[Test]
    public function verifiesCodesCaseDashAndSpaceInsensitively(): void
    {
        $manager = $this->manager();
        $result = $manager->generate();
        $plain = $result->plainCodes[3];

        self::assertSame(3, $manager->verify($plain, $result->hashedCodes));
        self::assertSame(3, $manager->verify(strtolower($plain), $result->hashedCodes));
        self::assertSame(3, $manager->verify(str_replace('-', '', $plain), $result->hashedCodes));
        self::assertSame(3, $manager->verify(' ' . str_replace('-', ' - ', strtolower($plain)) . ' ', $result->hashedCodes));
        self::assertNull($manager->verify('AAAAA-AAAAA', $result->hashedCodes));
        self::assertNull($manager->verify('', $result->hashedCodes));
        self::assertNull($manager->verify(' - ', $result->hashedCodes));
        self::assertNull($manager->verify($plain, []));
    }

    #[Test]
    public function verifyAndConsumeRemovesUsedHash(): void
    {
        $manager = $this->manager();
        $result = $manager->generate();
        $code = $result->plainCodes[2];
        $remaining = $manager->verifyAndConsume($code, $result->hashedCodes, $index);

        self::assertNotNull($remaining);
        self::assertSame(2, $index);
        self::assertCount(9, $remaining);
        self::assertSame(array_values(array_filter(
            $result->hashedCodes,
            static fn (string $hash): bool => $hash !== $result->hashedCodes[2],
        )), $remaining);
        self::assertNull($manager->verify($code, $remaining));

        $failedIndex = 99;
        self::assertNull($manager->verifyAndConsume('ZZZZZ-ZZZZZ', $remaining, $failedIndex));
        self::assertNull($failedIndex);
    }

    #[Test]
    public function storePersistsConsumesAndRegeneratesCodes(): void
    {
        $manager = $this->manager();
        $store = new InMemoryRecoveryCodeStore($manager);
        $result = $manager->generate();
        $store->store('user-1', $result->hashedCodes);

        self::assertSame(10, $store->count('user-1'));
        self::assertTrue($store->has('user-1'));
        self::assertSame($result->hashedCodes, $store->get('user-1'));
        self::assertSame([], $store->get('user-2'));
        self::assertSame(0, $store->count('user-2'));
        self::assertFalse($store->has('user-2'));

        $first = strtolower($result->plainCodes[0]);
        self::assertTrue($store->consume('user-1', $first));
        self::assertSame(9, $store->count('user-1'));
        self::assertFalse($store->consume('user-1', $first));
        self::assertFalse($store->consume('user-2', $result->plainCodes[1]));
        self::assertFalse($store->consume('user-1', 'WRONG-CODE'));

        $regenerated = $store->regenerate('user-1', 3);
        self::assertCount(3, $regenerated->plainCodes);
        self::assertSame(3, $store->count('user-1'));
        self::assertFalse($store->consume('user-1', $result->plainCodes[1]));
        self::assertTrue($store->consume('user-1', $regenerated->plainCodes[0]));
        self::assertSame(2, $store->count('user-1'));

        $store->store('user-1', []);
        self::assertSame(0, $store->count('user-1'));
        self::assertFalse($store->has('user-1'));

        $store->store('user-1', $result->hashedCodes);
        $store->clear('user-1');
        self::assertSame(0, $store->count('user-1'));
    }

    #[Test]
    public function storeValidatesInput(): void
    {
        $store = new InMemoryRecoveryCodeStore($this->manager());

        try {
            $store->store('', ['hash']);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $store->store("bad\0", ['hash']);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            /** @phpstan-ignore-next-line */
            $store->store('user', ['key' => 'hash']);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            /** @phpstan-ignore-next-line */
            $store->store('user', ['']);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $store->get('');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $store->consume('', 'code');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $store->count('');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $store->regenerate('');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $store->clear('');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $store->has('');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function managerOptionsAreAccessible(): void
    {
        $options = new RecoveryCodeOptions(5, 8, 2);
        $manager = new RecoveryCodeManager(new PasswordHasher(new PasswordHasherOptions(
            algorithm: \Renesans\Password\PasswordAlgorithm::Bcrypt,
            bcryptCost: 8,
        )), $options);

        self::assertSame($options, $manager->options());
    }
}
