<?php

declare(strict_types=1);

namespace Renesans\Cookie\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\InvalidCookieException;
use Renesans\Cookie\SameSite;

final class CookieTest extends TestCase
{
    public function testDefaults(): void
    {
        $cookie = new Cookie('session', 'abc');

        self::assertSame('session', $cookie->name);
        self::assertSame('abc', $cookie->value);
        self::assertNull($cookie->expiresAt);
        self::assertNull($cookie->maxAge);
        self::assertSame('/', $cookie->path);
        self::assertNull($cookie->domain);
        self::assertTrue($cookie->secure);
        self::assertTrue($cookie->httpOnly);
        self::assertSame(SameSite::Lax, $cookie->sameSite);
        self::assertFalse($cookie->partitioned);
        self::assertFalse($cookie->isExpired());
    }

    public function testInvalidNameRejected(): void
    {
        foreach (['', 'a b', 'a;b', 'a=b', "a\r\nb", 'имя'] as $name) {
            try {
                new Cookie($name, 'value');
                self::fail('Expected exception for name: ' . $name);
            } catch (InvalidCookieException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTokenNameAccepted(): void
    {
        $cookie = new Cookie("!#$%&'*+-.^_`|~abcZ09", 'v');
        self::assertSame("!#$%&'*+-.^_`|~abcZ09", $cookie->name);
    }

    public function testInvalidValueRejected(): void
    {
        foreach (["a;b", "a\rb", "a\nb", "a\0b", "a\x7Fb"] as $value) {
            try {
                new Cookie('name', $value);
                self::fail('Expected exception for value');
            } catch (InvalidCookieException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testInvalidPathRejected(): void
    {
        foreach (['', 'admin', "/a;b"] as $path) {
            try {
                new Cookie('name', 'v', path: $path);
                self::fail('Expected exception for path');
            } catch (InvalidCookieException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testInvalidDomainRejected(): void
    {
        foreach (['', 'exa mple.com', 'example..com', '-example.com', 'example.com;'] as $domain) {
            try {
                new Cookie('name', 'v', domain: $domain);
                self::fail('Expected exception for domain');
            } catch (InvalidCookieException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testValidDomainsAccepted(): void
    {
        self::assertSame('example.com', (new Cookie('n', 'v', domain: 'example.com'))->domain);
        self::assertSame('.example.com', (new Cookie('n', 'v', domain: '.example.com'))->domain);
        self::assertSame('localhost', (new Cookie('n', 'v', domain: 'localhost'))->domain);
        self::assertSame('127.0.0.1', (new Cookie('n', 'v', domain: '127.0.0.1'))->domain);
    }

    public function testSameSiteNoneRequiresSecure(): void
    {
        $this->expectException(InvalidCookieException::class);
        new Cookie('name', 'v', secure: false, sameSite: SameSite::None);
    }

    public function testPartitionedRequiresSecure(): void
    {
        $cookie = new Cookie('name', 'v', secure: true, partitioned: true);
        self::assertTrue($cookie->partitioned);
        self::assertTrue($cookie->secure);

        foreach ([
            static fn () => new Cookie('name', 'v', secure: false, partitioned: true),
            static fn () => (new Cookie('name', 'v', secure: true, partitioned: true))->withSecure(false),
        ] as $case) {
            try {
                $case();
                self::fail('Expected InvalidCookieException');
            } catch (InvalidCookieException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSameSiteNoneWithSecure(): void
    {
        $cookie = new Cookie('name', 'v', secure: true, sameSite: SameSite::None);
        self::assertTrue($cookie->secure);
        self::assertSame(SameSite::None, $cookie->sameSite);
    }

    public function testHostPrefixValidation(): void
    {
        $cookie = new Cookie('__Host-id', 'v', path: '/', domain: null, secure: true);
        self::assertSame('__Host-id', $cookie->name);

        $cases = [
            static fn () => new Cookie('__Host-id', 'v', secure: false),
            static fn () => new Cookie('__Host-id', 'v', path: '/app', secure: true),
            static fn () => new Cookie('__Host-id', 'v', domain: 'example.com', secure: true),
            static fn () => new Cookie('__Host-id', 'v', secure: true, partitioned: true),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected __Host- validation failure');
            } catch (InvalidCookieException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSecurePrefixValidation(): void
    {
        $cookie = new Cookie('__Secure-id', 'v', secure: true);
        self::assertSame('__Secure-id', $cookie->name);

        $this->expectException(InvalidCookieException::class);
        new Cookie('__Secure-id', 'v', secure: false);
    }

    public function testIsExpired(): void
    {
        $now = 1_700_000_000;
        $cookie = new Cookie('n', 'v', expiresAt: (new DateTimeImmutable('@' . $now)));

        self::assertTrue($cookie->isExpired($now));
        self::assertTrue($cookie->isExpired($now + 1));
        self::assertFalse($cookie->isExpired($now - 1));
        self::assertTrue((new Cookie('n', 'v', maxAge: 0))->isExpired());
        self::assertTrue((new Cookie('n', 'v', maxAge: -5))->isExpired());
        self::assertFalse((new Cookie('n', 'v', maxAge: 60))->isExpired($now));
    }

    public function testWithMethodsReturnNewInstances(): void
    {
        $original = new Cookie('n', 'v');
        $expires = new DateTimeImmutable('2030-01-01 00:00:00 UTC');

        $modified = $original
            ->withValue('x')
            ->withExpiresAt($expires)
            ->withMaxAge(120)
            ->withPath('/app')
            ->withDomain('example.com')
            ->withSecure(true)
            ->withHttpOnly(false)
            ->withSameSite(SameSite::Strict)
            ->withPartitioned(true);

        self::assertNotSame($original, $modified);
        self::assertSame('v', $original->value);
        self::assertNull($original->expiresAt);
        self::assertSame('x', $modified->value);
        self::assertSame($expires, $modified->expiresAt);
        self::assertSame(120, $modified->maxAge);
        self::assertSame('/app', $modified->path);
        self::assertSame('example.com', $modified->domain);
        self::assertTrue($modified->secure);
        self::assertFalse($modified->httpOnly);
        self::assertSame(SameSite::Strict, $modified->sameSite);
        self::assertTrue($modified->partitioned);
    }

    public function testWithSecureFalseBreaksSameSiteNone(): void
    {
        $cookie = new Cookie('n', 'v', secure: true, sameSite: SameSite::None);

        $this->expectException(InvalidCookieException::class);
        $cookie->withSecure(false);
    }
}
