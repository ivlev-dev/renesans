<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Renesans\OAuth2\Client\Pkce;

final class PkceTest extends TestCase
{
    public function testGenerateVerifierProducesValidBase64Url(): void
    {
        $verifier = Pkce::generateVerifier();

        self::assertMatchesRegularExpression('/^[A-Za-z0-9\-_]+$/', $verifier);
        self::assertGreaterThanOrEqual(43, strlen($verifier));
        self::assertSame(43, strlen($verifier));
    }

    public function testGenerateVerifierRespectsByteLength(): void
    {
        $short = Pkce::generateVerifier(32);
        $long = Pkce::generateVerifier(64);

        self::assertSame(43, strlen($short));
        self::assertSame(86, strlen($long));
        self::assertNotSame($short, Pkce::generateVerifier(32));
    }

    public function testGenerateVerifierRejectsTooFewBytes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pkce::generateVerifier(16);
    }

    public function testChallengeS256MatchesRfcVector(): void
    {
        $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

        self::assertSame(
            'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            Pkce::challengeS256($verifier),
        );
    }

    public function testChallengePlainReturnsVerifier(): void
    {
        self::assertSame('plain-verifier', Pkce::challengePlain('plain-verifier'));
    }

    public function testBase64UrlRoundTrip(): void
    {
        $data = "\x00\x01\xffbinary?+/";
        $encoded = Pkce::base64UrlEncode($data);

        self::assertStringNotContainsString('+', $encoded);
        self::assertStringNotContainsString('/', $encoded);
        self::assertStringNotContainsString('=', $encoded);
        self::assertSame($data, Pkce::base64UrlDecode($encoded));
    }

    public function testBase64UrlDecodeRejectsInvalidInput(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pkce::base64UrlDecode('a');
    }
}
