<?php

declare(strict_types=1);

namespace Renesans\Jwt\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Exception\InvalidTokenException;
use Renesans\Jwt\Exception\UnsupportedAlgorithmException;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\HmacKey;

final class ParsingTest extends TestCase
{
    private const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private const EXP = 4_000_000_000;

    #[Test]
    public function rejectsMalformedTokenStructure(): void
    {
        $manager = new JwtManager(new HmacKey(self::SECRET));
        $tokens = [
            '',
            'abc',
            'a.b',
            'a.b.c.d',
            '..',
            '.b.c',
            'a..c',
            'a.b.',
            '!!!.e30.e30',
            'e30.!!!.e30',
            'e30.e30.!!!',
            'e30=.e30.e30',
        ];

        foreach ($tokens as $token) {
            try {
                $manager->validate($token);
                self::fail('Expected invalid token rejection for: ' . $token);
            } catch (InvalidTokenException|UnsupportedAlgorithmException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function rejectsInvalidJsonAndNonObjectSegments(): void
    {
        $manager = new JwtManager(new HmacKey(self::SECRET));
        $header = Base64Url::encode('{"alg":"HS256"}');
        $payload = Base64Url::encode('{"sub":"u"}');
        $signature = Base64Url::encode('sig');

        $tokens = [
            Base64Url::encode('not json') . '.' . $payload . '.' . $signature,
            Base64Url::encode('[]') . '.' . $payload . '.' . $signature,
            Base64Url::encode('"header"') . '.' . $payload . '.' . $signature,
            $header . '.' . Base64Url::encode('not json') . '.' . $signature,
            $header . '.' . Base64Url::encode('[1,2]') . '.' . $signature,
            $header . '.' . Base64Url::encode('123') . '.' . $signature,
        ];

        foreach ($tokens as $token) {
            try {
                $manager->validate($token);
                self::fail('Expected invalid JSON rejection');
            } catch (InvalidTokenException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function rejectsHeaderWithoutAlgOrWithInvalidTypes(): void
    {
        $manager = new JwtManager(new HmacKey(self::SECRET));
        $payload = Base64Url::encode('{"sub":"u"}');
        $signature = Base64Url::encode('sig');

        $headers = [
            Base64Url::encode('{"typ":"JWT"}'),
            Base64Url::encode('{"alg":123}'),
            Base64Url::encode('{"alg":""}'),
        ];

        foreach ($headers as $header) {
            try {
                $manager->validate($header . '.' . $payload . '.' . $signature);
                self::fail('Expected invalid header rejection');
            } catch (InvalidTokenException) {
                self::addToAssertionCount(1);
            }
        }

        $badKid = Base64Url::encode('{"alg":"HS256","kid":123}');
        $this->expectException(InvalidTokenException::class);
        $manager->validate($badKid . '.' . $payload . '.' . $signature);
    }

    #[Test]
    public function rejectsUnknownAndNoneAlgorithms(): void
    {
        $manager = new JwtManager(new HmacKey(self::SECRET));
        $payload = Base64Url::encode('{"sub":"u"}');
        $signature = Base64Url::encode('sig');

        foreach (['none', 'None', 'HS999', 'RS128'] as $alg) {
            $header = Base64Url::encode((string) json_encode(['alg' => $alg]));

            try {
                $manager->validate($header . '.' . $payload . '.' . $signature);
                self::fail('Expected unsupported algorithm for ' . $alg);
            } catch (UnsupportedAlgorithmException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function base64UrlIsStrictAndUnpadded(): void
    {
        self::assertSame("\x00\xFF", Base64Url::decode(Base64Url::encode("\x00\xFF")));
        self::assertStringNotContainsString('=', Base64Url::encode("\x00\xFF\x01"));

        foreach (['', 'a', 'abc=', 'a+b', 'a/b', 'a b'] as $invalid) {
            try {
                Base64Url::decode($invalid);
                self::fail('Expected invalid base64url rejection for: ' . $invalid);
            } catch (InvalidTokenException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function decodeUnverifiedReturnsClaimsWithoutVerification(): void
    {
        $manager = new JwtManager(new HmacKey(self::SECRET), new JwtOptions(clock: static fn (): int => 1_000));
        $token = $manager->issue(['sub' => 'alice', 'exp' => 1_001]);
        $parts = explode('.', $token);
        $parts[1] = Base64Url::encode('{"sub":"tampered","exp":1}');
        $tampered = implode('.', $parts);

        $jwt = $manager->decodeUnverified($tampered);

        self::assertSame('tampered', $jwt->getSubject());
        self::assertSame(1, $jwt->getExpiration());
        self::assertSame($tampered, $jwt->raw());
        self::assertSame('HS256', $jwt->getHeader()['alg']);
    }

    #[Test]
    public function base64UrlRoundTripsAllLengthsAndKeepsLenientTrailingBits(): void
    {
        for ($length = 1; $length <= 40; $length++) {
            $data = '';
            for ($index = 0; $index < $length; $index++) {
                $data .= chr(($index * 37 + $length) & 0xFF);
            }

            self::assertSame($data, Base64Url::decode(Base64Url::encode($data)));
        }

        self::assertSame("\x00", Base64Url::decode('AB'));
        self::assertSame("\xFB\xFF", Base64Url::decode('-_8'));
    }

    #[Test]
    public function rejectsCriticalHeadersDuplicateMembersAndOversizedTokens(): void
    {
        $secret = self::SECRET;
        $manager = new JwtManager(new HmacKey($secret), new JwtOptions(maxTokenLength: 1024));

        $sign = static function (string $header, string $payload) use ($secret): string {
            $headerSegment = Base64Url::encode($header);
            $payloadSegment = Base64Url::encode($payload);
            $signature = Base64Url::encode(hash_hmac('sha256', $headerSegment . '.' . $payloadSegment, $secret, true));

            return $headerSegment . '.' . $payloadSegment . '.' . $signature;
        };

        $crit = $sign('{"alg":"HS256","crit":["exp"]}', '{"sub":"u","exp":' . self::EXP . '}');
        $duplicateHeader = $sign('{"alg":"HS256","alg":"HS256"}', '{"sub":"u","exp":' . self::EXP . '}');
        $duplicatePayload = $sign('{"alg":"HS256"}', '{"sub":"a","sub":"b","exp":' . self::EXP . '}');
        $escapedDuplicate = $sign('{"alg":"HS256"}', '{"sub":"a","\u0073ub":"b","exp":' . self::EXP . '}');

        foreach ([$crit, $duplicateHeader, $duplicatePayload, $escapedDuplicate] as $token) {
            try {
                $manager->validate($token);
                self::fail('Expected invalid token rejection');
            } catch (InvalidTokenException) {
                self::addToAssertionCount(1);
            }
        }

        $oversized = $sign('{"alg":"HS256"}', '{"sub":"u","exp":' . self::EXP . ',"pad":"' . str_repeat('a', 2000) . '"}');

        try {
            $manager->validate($oversized);
            self::fail('Expected oversized token rejection');
        } catch (InvalidTokenException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function issueUsesAlgorithmFromOptionsWhenNotPassed(): void
    {
        $options = new JwtOptions(algorithm: \Renesans\Jwt\Algorithm::HS512, typ: 'JWT', clock: static fn (): int => 1_000);
        $manager = new JwtManager(new HmacKey(self::SECRET), $options);
        $jwt = $manager->validate($manager->issue(['sub' => 'u', 'exp' => self::EXP]));

        self::assertSame('HS512', $jwt->getHeader()['alg']);
    }

    #[Test]
    public function issueRejectsUnsupportedAlgorithmString(): void
    {
        $this->expectException(UnsupportedAlgorithmException::class);
        (new JwtManager(new HmacKey(self::SECRET)))->issue(['sub' => 'u', 'exp' => self::EXP], null, 'none');
    }
}
