<?php

declare(strict_types=1);

namespace Renesans\Password\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Password\InvalidPasswordHashException;
use Renesans\Password\PasswordAlgorithm;
use Renesans\Password\PasswordException;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\Password\PasswordHashInfo;

final class PasswordHasherTest extends TestCase
{
    private function fastOptions(PasswordAlgorithm $algorithm = PasswordAlgorithm::Argon2id): PasswordHasherOptions
    {
        return new PasswordHasherOptions(
            algorithm: $algorithm,
            memoryCost: 1024,
            timeCost: 1,
            threads: 1,
            bcryptCost: 4,
        );
    }

    private function argonHasher(): PasswordHasher
    {
        return new PasswordHasher($this->fastOptions());
    }

    private function skipIfArgon2iUnavailable(): void
    {
        if (PasswordAlgorithm::Argon2i->isAvailable()) {
            return;
        }

        self::markTestSkipped(sprintf(
            'Argon2i указан в password_algos(), но password_hash() недоступен на PHP %s; тест Argon2i пропущен, Argon2id/Bcrypt активны.',
            PHP_VERSION,
        ));
    }

    #[Test]
    public function defaultHasherUsesArgon2idOptions(): void
    {
        $hasher = new PasswordHasher();
        $options = $hasher->options();

        self::assertSame(PasswordAlgorithm::Argon2id, $options->algorithm);
        self::assertSame(65536, $options->memoryCost);
        self::assertSame(4, $options->timeCost);
        self::assertSame(2, $options->threads);
        self::assertSame(12, $options->bcryptCost);
    }

    #[Test]
    public function hashesAndVerifiesWithArgon2id(): void
    {
        $hasher = $this->argonHasher();
        $hash = $hasher->hash('correct horse battery staple');

        self::assertStringStartsWith('$argon2id$', $hash);
        self::assertTrue($hasher->verify('correct horse battery staple', $hash));
        self::assertFalse($hasher->verify('wrong password', $hash));
        self::assertFalse($hasher->verify('', $hash));
    }

    #[Test]
    public function argon2idProducesUniqueSalts(): void
    {
        $hasher = $this->argonHasher();

        self::assertNotSame($hasher->hash('same-password'), $hasher->hash('same-password'));
    }

    #[Test]
    public function hashesAndVerifiesWithArgon2i(): void
    {
        $this->skipIfArgon2iUnavailable();
        $hasher = new PasswordHasher($this->fastOptions(PasswordAlgorithm::Argon2i));
        $hash = $hasher->hash('argon2i-password');

        self::assertStringStartsWith('$argon2i$', $hash);
        self::assertTrue($hasher->verify('argon2i-password', $hash));
        self::assertFalse($hasher->verify('other', $hash));
    }

    #[Test]
    public function hashesAndVerifiesWithBcrypt(): void
    {
        $hasher = new PasswordHasher($this->fastOptions(PasswordAlgorithm::Bcrypt));
        $hash = $hasher->hash('bcrypt-password');

        self::assertStringStartsWith('$2y$04$', $hash);
        self::assertTrue($hasher->verify('bcrypt-password', $hash));
        self::assertFalse($hasher->verify('other', $hash));
    }

    #[Test]
    public function bcryptRejectsPasswordsLongerThan72Bytes(): void
    {
        $hasher = new PasswordHasher($this->fastOptions(PasswordAlgorithm::Bcrypt));
        $tooLong = str_repeat('a', 73);

        try {
            $hasher->hash($tooLong);
            self::fail('Expected PasswordException');
        } catch (PasswordException $exception) {
            self::assertStringContainsString('72', $exception->getMessage());
        }

        $argon = $this->argonHasher();
        $hash = $argon->hash($tooLong);
        self::assertTrue($argon->verify($tooLong, $hash));
        self::assertFalse($argon->verify(str_repeat('a', 72) . 'b', $hash));
    }

    #[Test]
    public function verifyAndRehashWithPrecomputedInfoAvoidsReparsing(): void
    {
        $hasher = $this->argonHasher();
        $hash = $hasher->hash('password');
        $info = $hasher->info($hash);
        self::assertNotNull($info);
        self::assertTrue($hasher->verifyWithInfo('password', $hash, $info));
        self::assertFalse($hasher->verifyWithInfo('wrong', $hash, $info));
        self::assertFalse($hasher->needsRehashWithInfo($hash, $info));
    }

    #[Test]
    public function emptyPasswordsCanBeHashedAndVerified(): void
    {
        $argon = $this->argonHasher();
        $argonHash = $argon->hash('');

        self::assertTrue($argon->verify('', $argonHash));
        self::assertFalse($argon->verify('not-empty', $argonHash));

        $bcrypt = new PasswordHasher($this->fastOptions(PasswordAlgorithm::Bcrypt));
        $bcryptHash = $bcrypt->hash('');

        self::assertTrue($bcrypt->verify('', $bcryptHash));
        self::assertFalse($bcrypt->verify('not-empty', $bcryptHash));
    }

    #[Test]
    public function malformedHashesAreRejectedSafely(): void
    {
        $hasher = $this->argonHasher();
        $hashes = [
            '',
            'garbage',
            '$argon2id$garbage',
            '$argon2id$v=19$m=1024,t=1,p=1$aa$bb',
            '$2y$04$short',
            '$2y$99$' . str_repeat('a', 53),
            '$2y$03$' . str_repeat('a', 53),
            '$argon2id$v=19$m=4,t=1,p=1$' . str_repeat('a', 22) . '$' . str_repeat('b', 43),
        ];

        foreach ($hashes as $hash) {
            self::assertFalse($hasher->verify('password', $hash), $hash);
            self::assertNull($hasher->info($hash), $hash);
            self::assertNull($hasher->algo($hash), $hash);
            self::assertTrue($hasher->needsRehash($hash), $hash);
            self::assertNull($hasher->verifyAndRehash('password', $hash), $hash);
        }
    }

    #[Test]
    public function verifyHandlesBcryptNullByteWithoutThrowing(): void
    {
        $hasher = new PasswordHasher($this->fastOptions(PasswordAlgorithm::Bcrypt));
        $hash = $hasher->hash('password');

        self::assertFalse($hasher->verify("pass\0word", $hash));
    }

    #[Test]
    public function hashWrapsBcryptNullByteError(): void
    {
        $hasher = new PasswordHasher($this->fastOptions(PasswordAlgorithm::Bcrypt));

        $this->expectException(PasswordException::class);
        $hasher->hash("pass\0word");
    }

    #[Test]
    public function infoExposesArgon2idParameters(): void
    {
        $hasher = $this->argonHasher();
        $hash = $hasher->hash('password');
        $info = $hasher->info($hash);

        self::assertInstanceOf(PasswordHashInfo::class, $info);
        self::assertSame(PasswordAlgorithm::Argon2id, $info->algorithm);
        self::assertSame('argon2id', $info->prefix);
        self::assertSame(1024, $info->memoryCost());
        self::assertSame(1, $info->timeCost());
        self::assertSame(1, $info->threads());
        self::assertNull($info->bcryptCost());
        self::assertSame(PasswordAlgorithm::Argon2id, $hasher->algo($hash));
    }

    #[Test]
    public function infoExposesArgon2iParameters(): void
    {
        $this->skipIfArgon2iUnavailable();
        $hasher = new PasswordHasher($this->fastOptions(PasswordAlgorithm::Argon2i));
        $hash = $hasher->hash('password');
        $info = $hasher->info($hash);

        self::assertInstanceOf(PasswordHashInfo::class, $info);
        self::assertSame(PasswordAlgorithm::Argon2i, $info->algorithm);
        self::assertSame('argon2i', $info->prefix);
        self::assertNull($info->bcryptCost());
    }

    #[Test]
    public function infoSupportsBcryptVariants(): void
    {
        $hasher = new PasswordHasher($this->fastOptions(PasswordAlgorithm::Bcrypt));
        $hash = $hasher->hash('password');

        foreach (['2a', '2b', '2y'] as $variant) {
            $variantHash = '$' . $variant . '$' . substr($hash, 4);
            $info = $hasher->info($variantHash);

            self::assertInstanceOf(PasswordHashInfo::class, $info);
            self::assertSame(PasswordAlgorithm::Bcrypt, $info->algorithm);
            self::assertSame('$' . $variant . '$', $info->prefix);
            self::assertSame(4, $info->bcryptCost());
            self::assertNull($info->memoryCost());
            self::assertNull($info->timeCost());
            self::assertNull($info->threads());
            self::assertTrue($hasher->verify('password', $variantHash));
        }
    }

    #[Test]
    public function needsRehashIsFalseForMatchingParameters(): void
    {
        $hasher = $this->argonHasher();
        $hash = $hasher->hash('password');

        self::assertFalse($hasher->needsRehash($hash));

        $bcrypt = new PasswordHasher($this->fastOptions(PasswordAlgorithm::Bcrypt));
        self::assertFalse($bcrypt->needsRehash($bcrypt->hash('password')));
    }

    #[Test]
    public function needsRehashIsTrueWhenCostsChange(): void
    {
        $hash = $this->argonHasher()->hash('password');

        $stronger = new PasswordHasher(new PasswordHasherOptions(
            algorithm: PasswordAlgorithm::Argon2id,
            memoryCost: 2048,
            timeCost: 1,
            threads: 1,
        ));
        self::assertTrue($stronger->needsRehash($hash));

        $moreTime = new PasswordHasher(new PasswordHasherOptions(
            algorithm: PasswordAlgorithm::Argon2id,
            memoryCost: 1024,
            timeCost: 2,
            threads: 1,
        ));
        self::assertTrue($moreTime->needsRehash($hash));

        $moreThreads = new PasswordHasher(new PasswordHasherOptions(
            algorithm: PasswordAlgorithm::Argon2id,
            memoryCost: 1024,
            timeCost: 1,
            threads: 2,
        ));
        self::assertTrue($moreThreads->needsRehash($hash));
    }

    #[Test]
    public function needsRehashIsTrueWhenAlgorithmChanges(): void
    {
        $argonHash = $this->argonHasher()->hash('password');
        $bcryptHasher = new PasswordHasher($this->fastOptions(PasswordAlgorithm::Bcrypt));
        $bcryptHash = $bcryptHasher->hash('password');

        self::assertTrue($bcryptHasher->needsRehash($argonHash));
        self::assertTrue($this->argonHasher()->needsRehash($bcryptHash));
    }

    #[Test]
    public function needsRehashIsTrueWhenArgon2iHashIsComparedToArgon2id(): void
    {
        $this->skipIfArgon2iUnavailable();

        $argonHash = $this->argonHasher()->hash('password');
        $argon2iHasher = new PasswordHasher($this->fastOptions(PasswordAlgorithm::Argon2i));

        self::assertTrue($argon2iHasher->needsRehash($argonHash));
    }

    #[Test]
    public function unavailableArgon2iThrowsClearPasswordException(): void
    {
        if (PasswordAlgorithm::Argon2i->isAvailable()) {
            self::markTestSkipped('Argon2i доступен в этой сборке PHP');
        }

        try {
            new PasswordHasher($this->fastOptions(PasswordAlgorithm::Argon2i));
            self::fail('Expected PasswordException for unavailable Argon2i');
        } catch (PasswordException $exception) {
            self::assertStringContainsString('argon2i', $exception->getMessage());
            self::assertStringContainsString('not available', $exception->getMessage());
        }
    }

    #[Test]
    public function needsRehashIsTrueForBcryptCostChange(): void
    {
        $hash = new PasswordHasher($this->fastOptions(PasswordAlgorithm::Bcrypt))->hash('password');
        $newer = new PasswordHasher(new PasswordHasherOptions(
            algorithm: PasswordAlgorithm::Bcrypt,
            bcryptCost: 5,
        ));

        self::assertTrue($newer->needsRehash($hash));
    }

    #[Test]
    public function verifyAndRehashReturnsNullWhenNoRehashNeeded(): void
    {
        $hasher = $this->argonHasher();
        $hash = $hasher->hash('password');

        self::assertNull($hasher->verifyAndRehash('password', $hash));
    }

    #[Test]
    public function verifyAndRehashReturnsNullOnWrongPassword(): void
    {
        $this->skipIfArgon2iUnavailable();
        $oldHasher = new PasswordHasher($this->fastOptions(PasswordAlgorithm::Argon2i));
        $hash = $oldHasher->hash('password');
        $newHasher = $this->argonHasher();

        self::assertNull($newHasher->verifyAndRehash('wrong', $hash));
    }

    #[Test]
    public function verifyAndRehashReturnsNewHashWhenNeeded(): void
    {
        $this->skipIfArgon2iUnavailable();
        $oldHasher = new PasswordHasher($this->fastOptions(PasswordAlgorithm::Argon2i));
        $oldHash = $oldHasher->hash('password');
        $newHasher = $this->argonHasher();
        $newHash = $newHasher->verifyAndRehash('password', $oldHash);

        self::assertIsString($newHash);
        self::assertStringStartsWith('$argon2id$', $newHash);
        self::assertNotSame($oldHash, $newHash);
        self::assertTrue($newHasher->verify('password', $newHash));
        self::assertFalse($newHasher->needsRehash($newHash));
    }

    #[Test]
    public function verifyAndRehashUpgradesBcryptToArgon2id(): void
    {
        $bcrypt = new PasswordHasher($this->fastOptions(PasswordAlgorithm::Bcrypt));
        $oldHash = $bcrypt->hash('secret');
        $newHash = $this->argonHasher()->verifyAndRehash('secret', $oldHash);

        self::assertIsString($newHash);
        self::assertStringStartsWith('$argon2id$', $newHash);
        self::assertTrue($this->argonHasher()->verify('secret', $newHash));
    }

    #[Test]
    public function infoOrFailThrowsTypedException(): void
    {
        $hasher = $this->argonHasher();

        try {
            $hasher->infoOrFail('broken');
            self::fail('Expected exception was not thrown');
        } catch (InvalidPasswordHashException $exception) {
            self::assertInstanceOf(PasswordException::class, $exception);
            self::assertInstanceOf(\RuntimeException::class, $exception);
        }

        $hash = $hasher->hash('password');
        self::assertSame(PasswordAlgorithm::Argon2id, $hasher->infoOrFail($hash)->algorithm);
    }

    #[Test]
    public function dummyHashIsValidAndUsesCurrentAlgorithm(): void
    {
        $hasher = $this->argonHasher();
        $dummy = $hasher->precomputeDummyHash();

        self::assertStringStartsWith('$argon2id$', $dummy);
        self::assertSame($dummy, $hasher->dummyHash());
        self::assertSame($dummy, $hasher->precomputeDummyHash());
        self::assertSame(PasswordAlgorithm::Argon2id, $hasher->algo($dummy));

        $bcrypt = new PasswordHasher($this->fastOptions(PasswordAlgorithm::Bcrypt));
        self::assertStringStartsWith('$2y$04$', $bcrypt->dummyHash());
    }

    #[Test]
    public function verifyDummyAlwaysReturnsFalse(): void
    {
        $hasher = $this->argonHasher();

        self::assertFalse($hasher->verifyDummy(''));
        self::assertFalse($hasher->verifyDummy('password'));
        self::assertFalse($hasher->verifyDummy(str_repeat('я', 100)));

        $bcrypt = new PasswordHasher($this->fastOptions(PasswordAlgorithm::Bcrypt));

        self::assertFalse($bcrypt->verifyDummy("pass\0word"));
    }

    #[Test]
    public function malformedHashVariantsAreRejected(): void
    {
        $hasher = $this->argonHasher();
        $valid = $hasher->hash('password');
        $cases = [
            $valid . '$extra',
            '$argon2id$v=x$m=1024,t=1,p=1$' . str_repeat('a', 22) . '$' . str_repeat('b', 43),
            '$argon2id$v=19$m=1024,t=1$' . str_repeat('a', 22) . '$' . str_repeat('b', 43),
            '$argon2id$v=19$m=1024,t=1,p=1,q=2$' . str_repeat('a', 22) . '$' . str_repeat('b', 43),
            '$argon2id$v=19$m=1024,t=1,p=1$' . str_repeat('a', 22) . '=$' . str_repeat('b', 43),
            '$argon2id$v=19$m=1024,t=1,p=1$' . str_repeat('a', 22) . '$' . str_repeat('!', 43),
            '$argon2id$v=19$m=1024,t=1,p=1$short$' . str_repeat('b', 43),
            '$argon2id$v=19$m=1024,t=1,p=1$' . str_repeat('a', 22) . '$' . str_repeat('b', 21),
            '$2y$04$' . str_repeat('a', 52),
            '$2z$04$' . str_repeat('a', 53),
            '$2y$4$' . str_repeat('a', 53),
            '$2y$04$' . str_repeat('a', 52) . '=',
        ];

        foreach ($cases as $hash) {
            self::assertNull($hasher->info($hash), $hash);
            self::assertFalse($hasher->verify('password', $hash), $hash);
            self::assertTrue($hasher->needsRehash($hash), $hash);
            self::assertNull($hasher->verifyAndRehash('password', $hash), $hash);
        }

        self::assertFalse($hasher->needsRehash($valid));
    }

    #[Test]
    public function verifyAndRehashHandlesExplicitHashLengthOption(): void
    {
        $hasher = new PasswordHasher(new PasswordHasherOptions(
            memoryCost: 1024,
            timeCost: 1,
            threads: 1,
            hashLength: 32,
        ));
        $hash = $hasher->hash('password');

        self::assertNull($hasher->verifyAndRehash('password', $hash));
        self::assertTrue($hasher->verify('password', $hash));
    }
}
