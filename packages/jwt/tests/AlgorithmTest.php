<?php

declare(strict_types=1);

namespace Renesans\Jwt\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Exception\JwtException;
use Renesans\Jwt\Exception\UnsupportedAlgorithmException;
use Renesans\Jwt\Key\EcKey;
use Renesans\Jwt\Key\EdDsaKey;
use Renesans\Jwt\Key\HmacKey;
use Renesans\Jwt\Key\RsaKey;
use Renesans\Jwt\Tests\Support\KeyFixtures;

final class AlgorithmTest extends TestCase
{
    private const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    #[Test]
    public function exposesAllSupportedAlgorithms(): void
    {
        self::assertSame(
            ['HS256', 'HS384', 'HS512', 'RS256', 'RS384', 'RS512', 'ES256', 'ES384', 'ES512', 'EdDSA'],
            array_map(static fn (Algorithm $algorithm): string => $algorithm->value, Algorithm::cases()),
        );
    }

    #[Test]
    public function classifiesAlgorithms(): void
    {
        self::assertTrue(Algorithm::HS256->isHmac());
        self::assertFalse(Algorithm::HS256->isAsymmetric());
        self::assertTrue(Algorithm::RS256->isRsa());
        self::assertTrue(Algorithm::RS256->isAsymmetric());
        self::assertTrue(Algorithm::ES384->isEcdsa());
        self::assertTrue(Algorithm::ES384->isAsymmetric());
        self::assertTrue(Algorithm::EdDSA->isEdDsa());
        self::assertTrue(Algorithm::EdDSA->isAsymmetric());
        self::assertFalse(Algorithm::EdDSA->isHmac());
        self::assertFalse(Algorithm::EdDSA->isRsa());
        self::assertFalse(Algorithm::EdDSA->isEcdsa());
        self::assertNull(Algorithm::HS256->ecdsaSignatureLength());
        self::assertNull(Algorithm::RS256->ecdsaSignatureLength());
        self::assertNull(Algorithm::EdDSA->ecdsaSignatureLength());
    }

    /**
     * @return iterable<string, array{Algorithm, string, ?int, string, ?int, ?string, ?string}>
     */
    public static function algorithmProvider(): iterable
    {
        yield 'HS256' => [Algorithm::HS256, 'oct', null, 'sha256', null, null, null];
        yield 'HS384' => [Algorithm::HS384, 'oct', null, 'sha384', null, null, null];
        yield 'HS512' => [Algorithm::HS512, 'oct', null, 'sha512', null, null, null];
        yield 'RS256' => [Algorithm::RS256, 'RSA', OPENSSL_ALGO_SHA256, 'sha256', null, null, null];
        yield 'RS384' => [Algorithm::RS384, 'RSA', OPENSSL_ALGO_SHA384, 'sha384', null, null, null];
        yield 'RS512' => [Algorithm::RS512, 'RSA', OPENSSL_ALGO_SHA512, 'sha512', null, null, null];
        yield 'ES256' => [Algorithm::ES256, 'EC', OPENSSL_ALGO_SHA256, 'sha256', 64, 'P-256', 'prime256v1'];
        yield 'ES384' => [Algorithm::ES384, 'EC', OPENSSL_ALGO_SHA384, 'sha384', 96, 'P-384', 'secp384r1'];
        yield 'ES512' => [Algorithm::ES512, 'EC', OPENSSL_ALGO_SHA512, 'sha512', 132, 'P-521', 'secp521r1'];
        yield 'EdDSA' => [Algorithm::EdDSA, 'OKP', null, 'sha512', null, null, null];
    }

    #[Test]
    #[DataProvider('algorithmProvider')]
    public function reportsAlgorithmParameters(
        Algorithm $algorithm,
        string $keyType,
        ?int $openssl,
        string $hash,
        ?int $ecdsaLength,
        ?string $curve,
        ?string $opensslCurve,
    ): void {
        self::assertSame($keyType, $algorithm->keyType());
        self::assertSame($openssl, $algorithm->opensslAlgorithm());
        self::assertSame($hash, $algorithm->hashAlgorithm());
        self::assertSame($ecdsaLength, $algorithm->ecdsaSignatureLength());
        self::assertSame($curve, $algorithm->curve());
        self::assertSame($opensslCurve, $algorithm->opensslCurve());
    }

    #[Test]
    public function hmacKeySupportsOnlyHmacAndPinnedAlgorithm(): void
    {
        $key = new HmacKey(self::SECRET, 'hmac-1');
        self::assertSame('hmac-1', $key->kid());
        self::assertNull($key->algorithm());
        self::assertSame('oct', $key->keyType());
        self::assertTrue($key->supportsAlgorithm(Algorithm::HS256));
        self::assertTrue($key->supportsAlgorithm(Algorithm::HS512));
        self::assertFalse($key->supportsAlgorithm(Algorithm::RS256));

        $pinned = new HmacKey(self::SECRET, 'hmac-2', Algorithm::HS256);
        self::assertSame(Algorithm::HS256, $pinned->algorithm());
        self::assertTrue($pinned->supportsAlgorithm(Algorithm::HS256));
        self::assertFalse($pinned->supportsAlgorithm(Algorithm::HS384));
    }

    #[Test]
    public function rejectsWeakHmacSecretsPerAlgorithm(): void
    {
        $secret32 = \str_repeat('a', 32);
        $secret48 = \str_repeat('b', 48);
        $secret64 = \str_repeat('c', 64);

        foreach ([
            [$secret32, null],
            [\str_repeat('x', 31), null],
            [\str_repeat('x', 31), Algorithm::HS256],
            [\str_repeat('x', 32), Algorithm::HS256],
            [\str_repeat('x', 47), Algorithm::HS384],
            [\str_repeat('x', 48), Algorithm::HS384],
            [\str_repeat('x', 63), Algorithm::HS512],
            [\str_repeat('x', 64), Algorithm::HS512],
        ] as [$secret, $algorithm]) {
            if ($algorithm === null) {
                $valid = \strlen($secret) >= 32;
            } elseif ($algorithm === Algorithm::HS256) {
                $valid = \strlen($secret) >= 32;
            } elseif ($algorithm === Algorithm::HS384) {
                $valid = \strlen($secret) >= 48;
            } else {
                $valid = \strlen($secret) >= 64;
            }

            try {
                new HmacKey($secret, null, $algorithm);

                if (!$valid) {
                    self::fail('Expected weak HMAC secret rejection');
                }

                self::addToAssertionCount(1);
            } catch (JwtException) {
                if ($valid) {
                    self::fail('Expected valid HMAC secret acceptance');
                }

                self::addToAssertionCount(1);
            }
        }

        $short = new HmacKey($secret32);
        self::assertTrue($short->supportsAlgorithm(Algorithm::HS256));
        self::assertFalse($short->supportsAlgorithm(Algorithm::HS384));
        self::assertFalse($short->supportsAlgorithm(Algorithm::HS512));

        self::assertTrue((new HmacKey($secret48))->supportsAlgorithm(Algorithm::HS384));
        self::assertTrue((new HmacKey($secret64))->supportsAlgorithm(Algorithm::HS512));
    }

    #[Test]
    public function rejectsEmptyAndPemHmacSecrets(): void
    {
        try {
            new HmacKey('');
            self::fail('Expected empty secret rejection');
        } catch (JwtException) {
            self::addToAssertionCount(1);
        }

        try {
            new HmacKey(KeyFixtures::rsaPublicPem());
            self::fail('Expected PEM secret rejection');
        } catch (JwtException) {
            self::addToAssertionCount(1);
        }

        try {
            new HmacKey(KeyFixtures::rsaPrivatePem());
            self::fail('Expected PEM secret rejection');
        } catch (JwtException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function rejectsAlgorithmIncompatibleWithKeyType(): void
    {
        try {
            new HmacKey(self::SECRET, null, Algorithm::RS256);
            self::fail('Expected unsupported algorithm');
        } catch (UnsupportedAlgorithmException) {
            self::addToAssertionCount(1);
        }

        try {
            new RsaKey(KeyFixtures::rsaPrivatePem(), null, Algorithm::ES256);
            self::fail('Expected unsupported algorithm');
        } catch (UnsupportedAlgorithmException) {
            self::addToAssertionCount(1);
        }

        try {
            new EcKey(KeyFixtures::ecPrivatePem('prime256v1'), null, Algorithm::ES384);
            self::fail('Expected unsupported algorithm');
        } catch (UnsupportedAlgorithmException) {
            self::addToAssertionCount(1);
        }

        try {
            new EdDsaKey(KeyFixtures::edSecretKey(), null, Algorithm::HS256);
            self::fail('Expected unsupported algorithm');
        } catch (UnsupportedAlgorithmException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function keysSupportMatchingAlgorithms(): void
    {
        $rsa = new RsaKey(KeyFixtures::rsaPrivatePem(), 'rsa');
        self::assertSame('RSA', $rsa->keyType());
        self::assertTrue($rsa->supportsAlgorithm(Algorithm::RS512));
        self::assertFalse($rsa->supportsAlgorithm(Algorithm::HS256));
        self::assertFalse($rsa->supportsAlgorithm(Algorithm::ES256));

        $ec = new EcKey(KeyFixtures::ecPrivatePem('prime256v1'), 'ec');
        self::assertSame('EC', $ec->keyType());
        self::assertSame('P-256', $ec->curve());
        self::assertTrue($ec->supportsAlgorithm(Algorithm::ES256));
        self::assertFalse($ec->supportsAlgorithm(Algorithm::ES384));
        self::assertFalse($ec->supportsAlgorithm(Algorithm::RS256));

        $ed = new EdDsaKey(KeyFixtures::edSecretKey(), 'ed');
        self::assertSame('OKP', $ed->keyType());
        self::assertTrue($ed->supportsAlgorithm(Algorithm::EdDSA));
        self::assertFalse($ed->supportsAlgorithm(Algorithm::ES256));
    }
}
