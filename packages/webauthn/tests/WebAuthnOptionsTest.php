<?php

declare(strict_types=1);

namespace Renesans\WebAuthn\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebAuthn\WebAuthnOptions;

final class WebAuthnOptionsTest extends TestCase
{
    #[Test]
    public function defaultsAreApplied(): void
    {
        $options = new WebAuthnOptions('Example.COM', 'Example RP');

        self::assertSame('example.com', $options->rpId);
        self::assertSame('Example RP', $options->rpName);
        self::assertSame(['https://example.com'], $options->allowedOrigins);
        self::assertSame(60000, $options->timeout);
        self::assertSame(32, $options->challengeBytes);
        self::assertSame('none', $options->attestation);
        self::assertSame('preferred', $options->userVerification);
        self::assertSame('preferred', $options->residentKey);
        self::assertNull($options->clock);
    }

    #[Test]
    public function customValuesAndOriginsAreNormalized(): void
    {
        $clock = static fn (): int => 123;
        $options = new WebAuthnOptions(
            rpId: 'Login.Example.COM',
            rpName: 'Custom RP',
            allowedOrigins: [
                'HTTPS://Login.Example.COM:443',
                'https://login.example.com',
                'http://localhost:5173',
                'http://127.0.0.1:8080',
                'http://[::1]:3000',
                'https://login.example.com:8443',
            ],
            timeout: 30000,
            challengeBytes: 16,
            attestation: 'packed',
            userVerification: 'required',
            residentKey: 'required',
            clock: $clock,
        );

        self::assertSame('login.example.com', $options->rpId);
        self::assertSame([
            'https://login.example.com',
            'http://localhost:5173',
            'http://127.0.0.1:8080',
            'http://[::1]:3000',
            'https://login.example.com:8443',
        ], $options->allowedOrigins);
        self::assertSame(['https://login.example.com'], (new WebAuthnOptions('login.example.com', 'RP'))->allowedOrigins);
        self::assertSame(30000, $options->timeout);
        self::assertSame(16, $options->challengeBytes);
        self::assertSame('packed', $options->attestation);
        self::assertSame('required', $options->userVerification);
        self::assertSame('required', $options->residentKey);
        self::assertNotNull($options->clock);
        self::assertSame(123, ($options->clock)());
    }

    #[Test]
    public function localhostHttpOriginIsAllowedExplicitly(): void
    {
        $options = new WebAuthnOptions('localhost', 'Local RP', ['http://localhost:3000', 'http://127.0.0.1']);

        self::assertSame(['http://localhost:3000', 'http://127.0.0.1'], $options->allowedOrigins);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidRpIdProvider(): array
    {
        return [
            'empty' => [''],
            'scheme' => ['https://example.com'],
            'port' => ['example.com:443'],
            'path' => ['example.com/path'],
            'underscore' => ['exa_mple.com'],
            'leading hyphen' => ['-example.com'],
            'trailing hyphen' => ['example-.com'],
            'double dot' => ['example..com'],
            'leading dot' => ['.example.com'],
            'trailing dot' => ['example.com.'],
            'space' => ['exa mple.com'],
            'label too long' => [str_repeat('a', 64) . '.com'],
            'too long' => [str_repeat('a.', 127) . 'com'],
            'unicode' => ['例え.jp'],
            'ip address' => ['127.0.0.1'],
        ];
    }

    #[Test]
    #[DataProvider('invalidRpIdProvider')]
    public function invalidRpIdIsRejected(string $rpId): void
    {
        $this->expectException(InvalidArgumentException::class);
        new WebAuthnOptions($rpId, 'Example RP');
    }

    #[Test]
    public function invalidRpNameTimeoutAndChallengeBytesAreRejected(): void
    {
        foreach ([
            fn () => new WebAuthnOptions('example.com', ''),
            fn () => new WebAuthnOptions('example.com', str_repeat('a', 129)),
            fn () => new WebAuthnOptions('example.com', 'RP', timeout: 0),
            fn () => new WebAuthnOptions('example.com', 'RP', timeout: 600001),
            fn () => new WebAuthnOptions('example.com', 'RP', challengeBytes: 15),
            fn () => new WebAuthnOptions('example.com', 'RP', challengeBytes: 65),
        ] as $call) {
            try {
                $call();
                self::fail('Invalid options input was accepted.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function invalidEnumValuesAreRejectedAtRuntime(): void
    {
        foreach ([
            fn () => new WebAuthnOptions('example.com', 'RP', attestation: 'direct'),
            fn () => new WebAuthnOptions('example.com', 'RP', userVerification: 'sometimes'),
            fn () => new WebAuthnOptions('example.com', 'RP', residentKey: 'always'),
        ] as $call) {
            try {
                $call();
                self::fail('Invalid enum value was accepted.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function invalidOriginsProvider(): array
    {
        return [
            'empty list' => [[]],
            'http non-loopback' => [['http://example.com']],
            'ftp' => [['ftp://example.com']],
            'path' => [['https://example.com/path']],
            'trailing slash' => [['https://example.com/']],
            'userinfo' => [['https://user:pass@example.com']],
            'query' => [['https://example.com?x=1']],
            'fragment' => [['https://example.com#x']],
            'space' => [['https://exa mple.com']],
            'tab' => [["https://exa\tmple.com"]],
            'vertical tab' => [["https://exa\x0bmple.com"]],
            'not a url' => [['not-an-origin']],
            'port zero' => [['https://example.com:0']],
            'port too large' => [['https://example.com:99999']],
            'empty string' => [['']],
        ];
    }

    /**
     * @param list<string> $origins
     */
    #[Test]
    #[DataProvider('invalidOriginsProvider')]
    public function invalidAllowedOriginsAreRejected(array $origins): void
    {
        $this->expectException(InvalidArgumentException::class);
        new WebAuthnOptions('example.com', 'RP', $origins);
    }

    #[Test]
    public function nonStringAllowedOriginIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new WebAuthnOptions('example.com', 'RP', [123]);
    }
}
