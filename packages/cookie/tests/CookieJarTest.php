<?php

declare(strict_types=1);

namespace Renesans\Cookie\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieJar;
use Renesans\Cookie\SameSite;
use Renesans\Http\Message\Response;

final class CookieJarTest extends TestCase
{
    public function testSetGetOverwrite(): void
    {
        $jar = new CookieJar();
        $first = new Cookie('a', '1');
        $second = new Cookie('a', '2', path: '/app');

        $jar->set($first)->set($second);

        self::assertSame($first, $jar->get('a'));
        self::assertSame($second, $jar->get('a', '/app'));
        self::assertTrue($jar->has('a'));
        self::assertFalse($jar->has('a', '/other'));
        self::assertSame(2, $jar->count());
        self::assertSame([$first, $second], $jar->all());

        $replacement = new Cookie('a', '3');
        self::assertSame($jar, $jar->set($replacement));
        self::assertSame($replacement, $jar->get('a'));
        self::assertSame(2, $jar->count());
    }

    public function testAllReturnsList(): void
    {
        $jar = new CookieJar();
        $first = new Cookie('b', '1');
        $second = new Cookie('a', '2');
        $jar->set($first);
        $jar->set($second);

        self::assertSame([$first, $second], $jar->all());
    }

    public function testClear(): void
    {
        $jar = new CookieJar();
        $jar->set(new Cookie('a', '1'));
        $jar->remove('b');
        $jar->clear();

        self::assertSame([], $jar->all());
        self::assertSame(0, $jar->count());
        self::assertSame([], $jar->applyTo(new Response())->getHeader('Set-Cookie'));
    }

    public function testRemoveEmitsExpiredCookie(): void
    {
        $jar = new CookieJar();
        $jar->set(new Cookie('a', '1', path: '/app', domain: 'example.com'));
        $jar->remove('a', '/app', 'example.com');

        self::assertNull($jar->get('a', '/app', 'example.com'));
        self::assertSame([], $jar->all());

        $response = $jar->applyTo(new Response());
        $headers = $response->getHeader('Set-Cookie');

        self::assertCount(1, $headers);
        self::assertStringStartsWith('a=; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; Path=/app; Domain=example.com; Secure; HttpOnly; SameSite=Lax', $headers[0]);
    }

    public function testRemoveMissingStillEmitsDeletion(): void
    {
        $jar = new CookieJar();
        $jar->remove('ghost');

        self::assertCount(1, $jar->applyTo(new Response())->getHeader('Set-Cookie'));
    }

    public function testRemoveEmptyNameRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new CookieJar())->remove('');
    }

    public function testRemoveSecurePrefixCookie(): void
    {
        $jar = new CookieJar();
        $jar->remove('__Host-id');

        $header = $jar->applyTo(new Response())->getHeaderLine('Set-Cookie');
        self::assertStringContainsString('__Host-id=;', $header);
        self::assertStringContainsString('Secure', $header);
        self::assertStringContainsString('Path=/', $header);
    }

    public function testRemovePreservesSecureAndAttributesOfExistingCookie(): void
    {
        $jar = new CookieJar();
        $jar->set(new Cookie(
            'session',
            'abc',
            path: '/app',
            domain: 'example.com',
            secure: true,
            httpOnly: false,
            sameSite: SameSite::Strict,
            partitioned: true,
        ));
        $jar->remove('session', '/app', 'example.com');

        $header = $jar->applyTo(new Response())->getHeaderLine('Set-Cookie');
        self::assertStringStartsWith('session=; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; Path=/app; Domain=example.com; Secure; SameSite=Strict; Partitioned', $header);
        self::assertStringNotContainsString('HttpOnly', $header);
    }

    public function testRemovePreservesSecureForExistingRegularCookie(): void
    {
        $jar = new CookieJar();
        $jar->set(new Cookie('session', 'abc', secure: true));
        $jar->remove('session');

        $header = $jar->applyTo(new Response())->getHeaderLine('Set-Cookie');
        self::assertStringContainsString('; Secure;', $header);
        self::assertStringContainsString('HttpOnly', $header);
    }

    public function testSetAfterRemoveCancelsDeletion(): void
    {
        $jar = new CookieJar();
        $jar->remove('a')->set(new Cookie('a', 'fresh'));

        $headers = $jar->applyTo(new Response())->getHeader('Set-Cookie');

        self::assertCount(1, $headers);
        self::assertStringStartsWith('a=fresh;', $headers[0]);
    }

    public function testApplyToEmptyReturnsSameResponse(): void
    {
        $response = new Response();
        $result = (new CookieJar())->applyTo($response);

        self::assertSame($response, $result);
    }

    public function testApplyToPreservesExistingSetCookie(): void
    {
        $jar = new CookieJar();
        $jar->set(new Cookie('a', '1'));
        $jar->remove('b');

        $response = new Response(200, ['Set-Cookie' => 'existing=1; Path=/']);
        $result = $jar->applyTo($response);
        $headers = $result->getHeader('Set-Cookie');

        self::assertCount(3, $headers);
        self::assertSame('existing=1; Path=/', $headers[0]);
        self::assertStringStartsWith('a=1;', $headers[1]);
        self::assertStringStartsWith('b=;', $headers[2]);
    }

    public function testApplyToSkipsDuplicateHeader(): void
    {
        $jar = new CookieJar();
        $jar->set(new Cookie('a', '1'));

        $response = new Response(200, ['Set-Cookie' => 'a=1; Path=/; Secure; HttpOnly; SameSite=Lax']);
        $result = $jar->applyTo($response);

        self::assertCount(1, $result->getHeader('Set-Cookie'));
    }

    public function testRemoveMovesDeletionToEndAndSetCancelsIt(): void
    {
        $jar = new CookieJar();
        $jar->remove('a')->remove('b')->remove('a');

        $headers = $jar->applyTo(new Response())->getHeader('Set-Cookie');
        self::assertCount(2, $headers);
        self::assertStringStartsWith('b=;', $headers[0]);
        self::assertStringStartsWith('a=;', $headers[1]);

        $jar->set(new Cookie('b', 'fresh'));
        $headers = $jar->applyTo(new Response())->getHeader('Set-Cookie');
        self::assertCount(2, $headers);
        self::assertStringStartsWith('b=fresh;', $headers[0]);
        self::assertStringStartsWith('a=;', $headers[1]);
    }

    public function testGetNormalizesDomainCaseAndLeadingDot(): void
    {
        $jar = new CookieJar();
        $cookie = new Cookie('a', '1', domain: 'example.com');
        $jar->set($cookie);

        self::assertSame($cookie, $jar->get('a', '/', 'EXAMPLE.COM'));
        self::assertSame($cookie, $jar->get('a', '/', '.example.com'));
        self::assertTrue($jar->has('a', '/', '.Example.Com'));
    }
}
