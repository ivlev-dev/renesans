<?php

declare(strict_types=1);

namespace Renesans\Jwt\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Exception\SignatureException;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\Key\DerSignature;
use Renesans\Jwt\Key\EcKey;
use Renesans\Jwt\Tests\Support\KeyFixtures;

final class EcdsaSignatureTest extends TestCase
{
    private const EXP = 4_000_000_000;

    /**
     * @return iterable<string, array{int}>
     */
    public static function partLengthProvider(): iterable
    {
        yield 'P-256' => [32];
        yield 'P-384' => [48];
        yield 'P-521' => [66];
    }

    #[Test]
    #[DataProvider('partLengthProvider')]
    public function derAndRawRoundTrip(int $partLength): void
    {
        $raw = '';
        $offset = 0;

        for ($i = 0; $i < $partLength * 2; $i++) {
            $raw .= chr(($offset * 37 + 11) & 0xFF);
            $offset++;
        }

        $der = DerSignature::rawToDer($raw, $partLength);
        self::assertSame($raw, DerSignature::derToRaw($der, $partLength));
    }

    #[Test]
    public function handlesHighBitAndLeadingZeroComponents(): void
    {
        $raw = "\x80" . str_repeat("\x00", 30) . "\x7F"
            . str_repeat("\xFF", 32);
        $der = DerSignature::rawToDer($raw, 32);

        self::assertSame($raw, DerSignature::derToRaw($der, 32));
    }

    #[Test]
    public function rejectsInvalidRawLengths(): void
    {
        foreach ([0, 1, 63, 65, 128] as $length) {
            try {
                DerSignature::rawToDer(str_repeat("\x01", $length), 32);
                self::fail('Expected invalid length rejection for ' . $length);
            } catch (SignatureException) {
                self::addToAssertionCount(1);
            }
        }

        try {
            DerSignature::rawToDer('', 0);
            self::fail('Expected invalid part length rejection');
        } catch (SignatureException) {
            self::addToAssertionCount(1);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedDerProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'truncated' => ["\x30\x82\x01"];
        yield 'wrong root tag' => ["\x31\x06\x02\x01\x01\x02\x01\x02"];
        yield 'trailing bytes' => ["\x30\x06\x02\x01\x01\x02\x01\x02\x00"];
        yield 'single integer' => ["\x30\x03\x02\x01\x01"];
        yield 'three integers' => ["\x30\x09\x02\x01\x01\x02\x01\x02\x02\x01\x03"];
        yield 'wrong child tag' => ["\x30\x06\x02\x01\x01\x04\x01\x02"];
        yield 'negative component' => ["\x30\x06\x02\x01\x80\x02\x01\x02"];
        yield 'zero component' => ["\x30\x06\x02\x01\x00\x02\x01\x02"];
        yield 'too long component' => ["\x30\x26\x02\x21" . str_repeat("\x01", 33) . "\x02\x01\x02"];
    }

    #[Test]
    #[DataProvider('malformedDerProvider')]
    public function rejectsMalformedDerSignatures(string $der): void
    {
        $this->expectException(SignatureException::class);
        DerSignature::derToRaw($der, 32);
    }

    #[Test]
    public function returnsRawSignatureOfExactLengthForAllEcdsaAlgorithms(): void
    {
        foreach (['ES256' => ['prime256v1', 64], 'ES384' => ['secp384r1', 96], 'ES512' => ['secp521r1', 132]] as $algorithm => [$curve, $length]) {
            $manager = new JwtManager(new EcKey(KeyFixtures::ecPrivatePem($curve), 'ec'));
            $jwt = $manager->validate($manager->issue(['sub' => 'u', 'exp' => self::EXP], algorithm: $algorithm));

            self::assertSame($length, strlen($jwt->getSignature()));
        }
    }

    #[Test]
    public function rejectsTokenWithWrongRawSignatureLength(): void
    {
        $manager = new JwtManager(new EcKey(KeyFixtures::ecPrivatePem('prime256v1'), 'ec'));
        $token = $manager->issue(['sub' => 'u', 'exp' => self::EXP], algorithm: 'ES256');
        $parts = explode('.', $token);
        $parts[2] = Base64Url::encode(str_repeat("\x01", 63));

        $this->expectException(SignatureException::class);
        $manager->validate(implode('.', $parts));
    }
}
