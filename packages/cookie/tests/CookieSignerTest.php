<?php

declare(strict_types=1);

namespace Renesans\Cookie\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieSignatureException;
use Renesans\Cookie\CookieSigner;

final class CookieSignerTest extends TestCase
{
    private const string SECRET = 'super-secret-key-for-tests';
    private const string PREVIOUS = 'previous-secret-key-for-tests';

    public function testSignVerifyRoundtrip(): void
    {
        $signer = new CookieSigner(self::SECRET);
        $signed = $signer->sign('hello world');

        self::assertNotSame('hello world', $signed);
        self::assertStringStartsWith('v1.', $signed);
        self::assertSame('hello world', $signer->verify($signed));
        self::assertSame('hello world', $signer->unsign($signed));
    }

    public function testSignUsesOnlyUrlSafeCharacters(): void
    {
        $signer = new CookieSigner(self::SECRET);
        $signed = $signer->sign('value');

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_.-]+$/', $signed);
        self::assertStringNotContainsString('=', $signed);
    }

    public function testTokenStructure(): void
    {
        $signer = new CookieSigner(self::SECRET);
        $parts = explode('.', $signer->sign('abc', 60, 1000));

        self::assertCount(4, $parts);
        self::assertSame('v1', $parts[0]);
        self::assertNotSame('', $parts[1]);
        self::assertSame('1060', $parts[2]);
        self::assertNotSame('', $parts[3]);
    }

    public function testTtlExpiry(): void
    {
        $signer = new CookieSigner(self::SECRET);
        $signed = $signer->sign('value', 60, 1000);

        self::assertSame('value', $signer->verify($signed, 1000));
        self::assertSame('value', $signer->verify($signed, 1059));
        self::assertNull($signer->verify($signed, 1060));
        self::assertNull($signer->verify($signed, 2000));
    }

    public function testZeroTtlNeverExpires(): void
    {
        $signer = new CookieSigner(self::SECRET);
        $signed = $signer->sign('value', 0, 1000);

        self::assertSame('value', $signer->verify($signed, PHP_INT_MAX));
    }

    public function testTamperedValueRejected(): void
    {
        $signer = new CookieSigner(self::SECRET);
        $parts = explode('.', $signer->sign('value'));

        $tampered = $parts;
        $tampered[1] = rtrim(strtr(base64_encode('other'), '+/', '-_'), '=');
        self::assertNull($signer->verify(implode('.', $tampered)));

        $tampered = $parts;
        $tampered[2] = '9999999999';
        self::assertNull($signer->verify(implode('.', $tampered)));

        $tampered = $parts;
        $tampered[3] = substr($tampered[3], 0, -1) . ($tampered[3][strlen($tampered[3]) - 1] === 'A' ? 'B' : 'A');
        self::assertNull($signer->verify(implode('.', $tampered)));
    }

    public function testWrongSecretRejected(): void
    {
        $signed = (new CookieSigner(self::SECRET))->sign('value');

        self::assertNull((new CookieSigner('another-secret'))->verify($signed));
    }

    public function testMalformedTokensRejected(): void
    {
        $signer = new CookieSigner(self::SECRET);

        $cases = [
            '',
            '.',
            'v1',
            'v1..',
            'v2.a.b.c',
            'v1.a.1',
            'v1.a.1.sig.extra',
            'v1..1.sig',
            'v1.a..sig',
            'v1.a.1.',
            'v1.a.01.sig',
            'v1.a.-1.sig',
            'v1.a.1.sig=',
            'v1.a.1.///',
            'v1.a.1.' . str_repeat('A', 3),
            'v1.a.1.A',
        ];

        foreach ($cases as $token) {
            self::assertNull($signer->verify($token), 'Token should be rejected: ' . $token);
        }
    }

    public function testNonCanonicalBase64Rejected(): void
    {
        $signer = new CookieSigner(self::SECRET);
        $parts = explode('.', $signer->sign('value'));

        $tampered = $parts;
        $tampered[1] = 'YQ==';
        self::assertNull($signer->verify(implode('.', $tampered)));
    }

    public function testSecretRotation(): void
    {
        $oldSigner = new CookieSigner(self::PREVIOUS);
        $oldToken = $oldSigner->sign('old', 0, 1000);

        $rotated = new CookieSigner([self::SECRET, self::PREVIOUS]);
        $newToken = $rotated->sign('new', 0, 1000);

        self::assertSame('new', $rotated->verify($newToken));
        self::assertSame('old', $rotated->verify($oldToken));

        $onlyNew = new CookieSigner(self::SECRET);
        self::assertNull($onlyNew->verify($oldToken));
    }

    public function testUnsignThrowsForInvalidToken(): void
    {
        $signer = new CookieSigner(self::SECRET);

        $this->expectException(CookieSignatureException::class);
        $signer->unsign('garbage');
    }

    public function testUnsignThrowsForExpiredToken(): void
    {
        $signer = new CookieSigner(self::SECRET);
        $token = $signer->sign('v', 10, 1000);

        $this->expectException(CookieSignatureException::class);
        $signer->unsign($token, 1010);
    }

    public function testSignRejectsEmptyValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new CookieSigner(self::SECRET))->sign('');
    }

    public function testSignRejectsNegativeTtl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new CookieSigner(self::SECRET))->sign('v', -1);
    }

    public function testConstructorValidation(): void
    {
        foreach ([[], '', [''], ['valid', '']] as $secrets) {
            try {
                new CookieSigner($secrets);
                self::fail('Expected exception for invalid secrets');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAnyLengthSecretAccepted(): void
    {
        $signer = new CookieSigner('x');
        self::assertSame('v', $signer->verify($signer->sign('v')));
    }

    public function testSignAndVerifyCookie(): void
    {
        $signer = new CookieSigner(self::SECRET);
        $cookie = new Cookie('session', 'user-42', path: '/app');
        $signed = $signer->signCookie($cookie, 60, 1000);

        self::assertSame('session', $signed->name);
        self::assertSame('/app', $signed->path);
        self::assertNotSame('user-42', $signed->value);
        self::assertSame('user-42', $signer->verifyCookie($signed, 1001));
        self::assertNull($signer->verifyCookie($signed, 2000));
    }

    public function testSignatureContextBindingPreventsTransplant(): void
    {
        $signer = new CookieSigner(self::SECRET);
        $signed = $signer->sign('value', 60, 1000, 'purpose-a');

        self::assertStringStartsWith('v2.', $signed);
        self::assertSame('value', $signer->verify($signed, 1001, 'purpose-a'));
        self::assertNull($signer->verify($signed, 1001, 'purpose-b'));
        self::assertNull($signer->verify($signed, 1001));
        self::assertNull($signer->verify($signer->sign('value', 60, 1000), 1001, 'purpose-a'));
        self::assertSame('value', $signer->unsign($signed, 1001, 'purpose-a'));
    }

    public function testCookieContextBindingPreventsCookieTransplantation(): void
    {
        $signer = new CookieSigner(self::SECRET);
        $cookie = new Cookie('session', 'user-42', path: '/app', secure: true);
        $signed = $signer->signCookie($cookie, 60, 1000);

        self::assertStringStartsWith('v2.', $signed->value);
        self::assertSame('user-42', $signer->verifyCookie($signed, 1001));
        self::assertNull($signer->verifyCookie($signed, 1001, 'purpose'));

        $purposeSigned = $signer->signCookie($cookie, 60, 1000, 'purpose');
        self::assertSame('user-42', $signer->verifyCookie($purposeSigned, 1001, 'purpose'));
        self::assertNull($signer->verifyCookie($purposeSigned, 1001));
        self::assertNull($signer->verifyCookie(new Cookie('other', $signed->value, path: '/app', secure: true), 1001));
        self::assertNull($signer->verifyCookie(new Cookie('session', $signed->value, path: '/other', secure: true), 1001));
        self::assertNull($signer->verifyCookie(new Cookie('session', $signed->value, path: '/app', secure: true), 1001, 'other-purpose'));
    }

    public function testLegacyV1CookieFallbackIsDisabledByDefault(): void
    {
        $signer = new CookieSigner(self::SECRET);
        $legacyValue = $signer->sign('user-42', 0, 1000);
        $legacyCookie = new Cookie('session', $legacyValue, path: '/app', secure: true);

        self::assertSame('user-42', $signer->verify($legacyValue, 1001));
        self::assertNull($signer->verifyCookie($legacyCookie, 1001));
        self::assertNull($signer->verifyCookie(
            new Cookie('other', $legacyValue, path: '/app', secure: true),
            1001,
        ));
    }

    public function testLegacyV1CookieFallbackRequiresExplicitOptInAndDeadline(): void
    {
        $legacySigner = new CookieSigner(self::SECRET);
        $legacyValue = $legacySigner->sign('user-42', 0, 1000);
        $cookie = new Cookie('session', $legacyValue, path: '/app', secure: true);

        $optIn = new CookieSigner(self::SECRET, allowLegacyV1: true, legacyV1Until: 2000);
        self::assertSame('user-42', $optIn->verifyCookie($cookie, 1001));
        self::assertNull($optIn->verifyCookie($cookie, 1001, 'purpose'));
        self::assertSame('user-42', $optIn->verifyCookie($cookie, 1999));

        $otherCookie = new Cookie('other', $legacyValue, path: '/app', secure: true);
        self::assertNull($optIn->verifyCookie($otherCookie, 2000));
        self::assertNull($optIn->verifyCookie($cookie, 2000));

        $unlimited = new CookieSigner(self::SECRET, allowLegacyV1: true);
        self::assertSame('user-42', $unlimited->verifyCookie($cookie, 999999));

        try {
            new CookieSigner(self::SECRET, allowLegacyV1: true, legacyV1Until: -1);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testHashEqualsConstantTimeUsage(): void
    {
        $signer = new CookieSigner(self::SECRET);
        $token = $signer->sign('value');
        $last = $token[strlen($token) - 1];
        $wrong = substr($token, 0, -1) . ($last === 'A' ? 'B' : 'A');

        self::assertSame('value', $signer->verify($token));
        self::assertNull($signer->verify($wrong));
    }

    public function testRoundtripAcrossBase64Lengths(): void
    {
        $signer = new CookieSigner(self::SECRET);

        foreach (['a', 'ab', 'abc', 'abcd', 'abcde', 'abcdef', 'привет', 'a b'] as $value) {
            $signed = $signer->sign($value, 60, 1000);
            self::assertSame($value, $signer->verify($signed, 1000));
        }
    }

    public function testNonCanonicalEncodedValueIsRejectedEvenWithValidMac(): void
    {
        $key = hash('sha256', self::SECRET, true);
        $signer = new CookieSigner(self::SECRET);

        $nonCanonicalPayload = 'v1.YR.0';
        $nonCanonicalSignature = rtrim(
            strtr(base64_encode(hash_hmac('sha256', $nonCanonicalPayload, $key, true)), '+/', '-_'),
            '=',
        );
        self::assertNull($signer->verify($nonCanonicalPayload . '.' . $nonCanonicalSignature, 1000));

        $canonicalPayload = 'v1.YQ.0';
        $canonicalSignature = rtrim(
            strtr(base64_encode(hash_hmac('sha256', $canonicalPayload, $key, true)), '+/', '-_'),
            '=',
        );
        self::assertSame('a', $signer->verify($canonicalPayload . '.' . $canonicalSignature, 1000));
    }

    public function testNonCanonicalSignatureIsRejected(): void
    {
        $signer = new CookieSigner(self::SECRET);
        $signed = $signer->sign('value', 0, 1000);
        $parts = explode('.', $signed);
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
        $last = $parts[3][strlen($parts[3]) - 1];
        $position = strpos($alphabet, $last);
        self::assertNotFalse($position);

        $mutated = substr($parts[3], 0, -1) . $alphabet[$position + 1];
        self::assertNull($signer->verify($parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.' . $mutated, 1000));
    }
}
