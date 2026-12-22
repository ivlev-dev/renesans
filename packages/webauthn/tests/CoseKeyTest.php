<?php

declare(strict_types=1);

namespace Renesans\WebAuthn\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebAuthn\CborEncoder;
use Renesans\WebAuthn\CborMap;
use Renesans\WebAuthn\CoseException;
use Renesans\WebAuthn\CoseKey;
use Renesans\WebAuthn\Tests\Support\Authenticator;

final class CoseKeyTest extends TestCase
{
    /**
     * @return array<string, array{int, int, ?int}>
     */
    public static function algorithmProvider(): array
    {
        return [
            'ES256' => [-7, 2, 1],
            'ES384' => [-35, 2, 2],
            'ES512' => [-36, 2, 3],
            'EdDSA' => [-8, 1, 6],
            'RS256' => [-257, 3, null],
            'RS384' => [-258, 3, null],
            'RS512' => [-259, 3, null],
        ];
    }

    #[Test]
    #[DataProvider('algorithmProvider')]
    public function supportedKeysRoundTripAndVerify(int $alg, int $kty, ?int $crv): void
    {
        $testKey = Authenticator::key($alg);
        $coseKey = CoseKey::fromArray($testKey->coseKey);

        self::assertSame($alg, $coseKey->alg());
        self::assertSame($kty, $coseKey->kty());
        self::assertSame($crv, $coseKey->crv());
        self::assertSame($testKey->coseKey, $coseKey->toArray());
        self::assertSame(Authenticator::coseKeyBytes($testKey), $coseKey->toCbor());
        self::assertSame($testKey->coseKey, CoseKey::fromCbor($coseKey->toCbor())->toArray());
        self::assertSame($testKey->coseKey, CoseKey::fromBase64Url($coseKey->toBase64Url())->toArray());
        self::assertStringContainsString('BEGIN PUBLIC KEY', $coseKey->publicKeyPem());

        $data = 'authenticator-data' . hash('sha256', 'client-data', true);
        $signature = Authenticator::sign($testKey, $data);

        self::assertTrue($coseKey->verify($signature, $data));
        self::assertFalse($coseKey->verify($signature, $data . 'x'));
        self::assertFalse($coseKey->verify($signature, 'other-data'));
        self::assertFalse($coseKey->verify('', $data));
        self::assertFalse($coseKey->verify('short', $data));

        $tampered = $signature;
        $tampered[0] = chr(ord($tampered[0]) ^ 0x01);
        self::assertFalse($coseKey->verify($tampered, $data));
    }

    #[Test]
    public function repeatedKeyConstructionCachesValidatedKeyAndStillRejectsOffCurve(): void
    {
        $testKey = Authenticator::key(-7);
        $first = CoseKey::fromArray($testKey->coseKey);
        $second = CoseKey::fromArray($testKey->coseKey);

        self::assertNotSame($first, $second);
        self::assertSame($first->publicKeyPem(), $second->publicKeyPem());
        self::assertSame($first->toCbor(), $second->toCbor());
        self::assertSame($first->toBase64Url(), $second->toBase64Url());

        $data = 'cached-key-data';
        $signature = Authenticator::sign($testKey, $data);
        self::assertTrue($first->verify($signature, $data));
        self::assertTrue($second->verify($signature, $data));

        $offCurve = $testKey->coseKey;
        $offCurve[-2] = str_repeat("\x00", 32);
        $offCurve[-3] = str_repeat("\x00", 32);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                CoseKey::fromArray($offCurve);
                self::fail('Off-curve key was accepted on repeated validation.');
            } catch (CoseException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function ed25519RejectsInvalidSignatureLengths(): void
    {
        $testKey = Authenticator::key(-8);
        $coseKey = CoseKey::fromArray($testKey->coseKey);
        $data = 'data';
        $signature = Authenticator::sign($testKey, $data);

        self::assertTrue($coseKey->verify($signature, $data));
        self::assertFalse($coseKey->verify(substr($signature, 0, 63), $data));
        self::assertFalse($coseKey->verify($signature . "\x00", $data));
    }

    #[Test]
    public function helperMethodsDescribeAlgorithms(): void
    {
        self::assertTrue(CoseKey::isSupportedAlgorithm(-7));
        self::assertTrue(CoseKey::isSupportedAlgorithm(-259));
        self::assertFalse(CoseKey::isSupportedAlgorithm(0));
        self::assertFalse(CoseKey::isSupportedAlgorithm(-65535));
        self::assertSame(OPENSSL_ALGO_SHA256, CoseKey::opensslAlgorithm(-7));
        self::assertSame(OPENSSL_ALGO_SHA256, CoseKey::opensslAlgorithm(-257));
        self::assertSame(OPENSSL_ALGO_SHA384, CoseKey::opensslAlgorithm(-35));
        self::assertSame(OPENSSL_ALGO_SHA384, CoseKey::opensslAlgorithm(-258));
        self::assertSame(OPENSSL_ALGO_SHA512, CoseKey::opensslAlgorithm(-36));
        self::assertSame(OPENSSL_ALGO_SHA512, CoseKey::opensslAlgorithm(-259));
        self::assertNull(CoseKey::opensslAlgorithm(-8));
        self::assertNull(CoseKey::opensslAlgorithm(0));
    }

    /**
     * @return array<string, array{array<int|string, mixed>}>
     */
    public static function invalidKeyProvider(): array
    {
        $ec = Authenticator::key(-7)->coseKey;
        $ed = Authenticator::key(-8)->coseKey;
        $rsa = Authenticator::key(-257)->coseKey;

        $missingX = $ec;
        unset($missingX[-2]);

        $xNotString = $ec;
        $xNotString[-2] = 123;

        $badAlg = $ec;
        $badAlg[3] = -65535;

        $ktyMismatch = $ec;
        $ktyMismatch[1] = 1;

        $wrongCurve = $ec;
        $wrongCurve[-1] = 2;

        $shortX = $ec;
        $shortX[-2] = substr((string) $ec[-2], 1);

        $offCurve = $ec;
        $offCurve[-2] = str_repeat("\x00", 32);
        $offCurve[-3] = str_repeat("\x00", 32);

        $edShort = $ed;
        $edShort[-2] = str_repeat("\x00", 31);

        $edWrongCurve = $ed;
        $edWrongCurve[-1] = 1;

        $edKtyMismatch = $ed;
        $edKtyMismatch[1] = 2;

        $rsaSmall = [1 => 3, 3 => -257, -1 => str_repeat("\x01", 128), -2 => "\x01\x00\x01"];
        $rsaEven = [1 => 3, 3 => -257, -1 => "\x80" . str_repeat("\x01", 255) . "\x00", -2 => "\x01\x00\x01"];
        $rsaShortBits = [1 => 3, 3 => -257, -1 => "\x01" . str_repeat("\x01", 255), -2 => "\x01\x00\x01"];
        $rsaEvenExponent = $rsa;
        $rsaEvenExponent[-2] = "\x02";
        $rsaExponentOne = $rsa;
        $rsaExponentOne[-2] = "\x01";
        $rsaHugeExponent = $rsa;
        $rsaHugeExponent[-2] = "\x01\x00\x00\x00\x01";
        $rsaEmptyExponent = $rsa;
        $rsaEmptyExponent[-2] = "\x00";

        return [
            'unsupported alg' => [$badAlg],
            'kty mismatch' => [$ktyMismatch],
            'wrong EC curve' => [$wrongCurve],
            'short x coordinate' => [$shortX],
            'off-curve point' => [$offCurve],
            'missing x' => [$missingX],
            'x is not bytes' => [$xNotString],
            'short Ed25519 key' => [$edShort],
            'wrong OKP curve' => [$edWrongCurve],
            'OKP kty mismatch' => [$edKtyMismatch],
            'small RSA modulus' => [$rsaSmall],
            'even RSA modulus' => [$rsaEven],
            'RSA modulus below 2048 bits' => [$rsaShortBits],
            'even RSA exponent' => [$rsaEvenExponent],
            'RSA exponent one' => [$rsaExponentOne],
            'oversized RSA exponent' => [$rsaHugeExponent],
            'zero RSA exponent' => [$rsaEmptyExponent],
            'unsupported kty' => [[1 => 4, 3 => -7]],
            'missing kty' => [[3 => -7]],
            'kty not int' => [[1 => '2', 3 => -7]],
        ];
    }

    /**
     * @param array<int|string, mixed> $map
     */
    #[Test]
    #[DataProvider('invalidKeyProvider')]
    public function invalidKeysAreRejected(array $map): void
    {
        $this->expectException(CoseException::class);
        CoseKey::fromArray($map);
    }

    #[Test]
    public function invalidCborAndBase64KeysAreRejected(): void
    {
        foreach ([
            "\x01",
            "\x80",
            "\xa0",
            "\xa1\x01\x02",
        ] as $cbor) {
            try {
                CoseKey::fromCbor($cbor);
                self::fail('Invalid CBOR key was accepted.');
            } catch (CoseException) {
                self::addToAssertionCount(1);
            }
        }

        $valid = Authenticator::coseKeyBytes(Authenticator::key(-7));

        try {
            CoseKey::fromCbor($valid . "\x00");
            self::fail('Trailing bytes after COSE key were accepted.');
        } catch (CoseException) {
            self::addToAssertionCount(1);
        }

        try {
            CoseKey::fromCbor("\xa1\x01");
            self::fail('Truncated COSE key was accepted.');
        } catch (CoseException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(CoseException::class);
        CoseKey::fromBase64Url('***');
    }
}
