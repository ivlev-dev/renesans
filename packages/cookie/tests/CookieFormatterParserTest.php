<?php

declare(strict_types=1);

namespace Renesans\Cookie\Tests;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieFormatter;
use Renesans\Cookie\CookieParser;
use Renesans\Cookie\SameSite;
use Renesans\Http\Message\ServerRequest;

final class CookieFormatterParserTest extends TestCase
{
    public function testFormatFullCookie(): void
    {
        $expires = new DateTimeImmutable('2030-01-02 03:04:05', new DateTimeZone('UTC'));
        $cookie = new Cookie(
            'session',
            'a b/c/+=%',
            $expires,
            3600,
            '/app',
            'Example.COM',
            true,
            true,
            SameSite::None,
            true,
        );

        $header = (new CookieFormatter())->build($cookie);

        self::assertSame(
            'session=a%20b%2Fc%2F%2B%3D%25; Expires=Wed, 02 Jan 2030 03:04:05 GMT; Max-Age=3600; Path=/app; Domain=example.com; Secure; HttpOnly; SameSite=None; Partitioned',
            $header,
        );
        self::assertSame($header, $cookie->toSetCookieHeader());
    }

    public function testFormatMinimalCookie(): void
    {
        $header = (new CookieFormatter())->build(new Cookie('a', 'b'));

        self::assertSame('a=b; Path=/; Secure; HttpOnly; SameSite=Lax', $header);
    }

    public function testFormatterConvertsExpiresToGmt(): void
    {
        $expires = new DateTimeImmutable('2030-01-02 05:04:05', new DateTimeZone('Europe/Moscow'));
        $header = (new CookieFormatter())->build(new Cookie('a', 'b', expiresAt: $expires));

        self::assertStringContainsString('Expires=Wed, 02 Jan 2030 02:04:05 GMT', $header);
    }

    public function testRoundtrip(): void
    {
        $parser = new CookieParser();
        $formatter = new CookieFormatter();
        $expires = new DateTimeImmutable('2030-01-02 03:04:05', new DateTimeZone('UTC'));

        $cookies = [
            new Cookie('simple', 'value'),
            new Cookie('special', 'a b/c/+=%&"\'~', $expires, 60, '/', 'example.com', true, true, SameSite::Strict, true),
            new Cookie('empty', ''),
            new Cookie('__Host-x', 'y', path: '/', secure: true, sameSite: SameSite::None),
            new Cookie('unicode', 'привет мир'),
        ];

        foreach ($cookies as $cookie) {
            $parsed = $parser->parseSetCookieHeader($formatter->build($cookie));
            self::assertNotNull($parsed);
            self::assertEquals($cookie, $parsed);
        }
    }

    public function testParseSetCookieDefaultAttributes(): void
    {
        $cookie = (new CookieParser())->parseSetCookieHeader('a=b');

        self::assertNotNull($cookie);
        self::assertSame('a', $cookie->name);
        self::assertSame('b', $cookie->value);
        self::assertSame('/', $cookie->path);
        self::assertNull($cookie->domain);
        self::assertFalse($cookie->secure);
        self::assertFalse($cookie->httpOnly);
        self::assertSame(SameSite::Lax, $cookie->sameSite);
        self::assertNull($cookie->expiresAt);
        self::assertNull($cookie->maxAge);
    }

    public function testParseSetCookieQuotedAndPercentDecodedValue(): void
    {
        $parser = new CookieParser();
        $quoted = $parser->parseSetCookieHeader('sess="aq%3Dw"; HttpOnly');
        self::assertNotNull($quoted);
        self::assertSame('aq=w', $quoted->value);
        self::assertTrue($quoted->httpOnly);

        $raw = $parser->parseSetCookieHeader('sess=a+b%20c');
        self::assertNotNull($raw);
        self::assertSame('a+b c', $raw->value);
    }

    public function testParseSetCookieDates(): void
    {
        $parser = new CookieParser();

        $rfc1123 = $parser->parseSetCookieHeader('a=b; Expires=Wed, 02 Jan 2030 03:04:05 GMT');
        self::assertNotNull($rfc1123);
        self::assertNotNull($rfc1123->expiresAt);
        self::assertSame('2030-01-02T03:04:05+00:00', $rfc1123->expiresAt->format(DATE_ATOM));

        $rfc850 = $parser->parseSetCookieHeader('a=b; Expires=Wednesday, 02-Jan-30 03:04:05 GMT');
        self::assertNotNull($rfc850);
        self::assertNotNull($rfc850->expiresAt);
        self::assertSame('2030-01-02T03:04:05+00:00', $rfc850->expiresAt->format(DATE_ATOM));

        $asctime = $parser->parseSetCookieHeader('a=b; Expires=Wed Jan 2 03:04:05 2030');
        self::assertNotNull($asctime);
        self::assertNotNull($asctime->expiresAt);
        self::assertSame('2030-01-02T03:04:05+00:00', $asctime->expiresAt->format(DATE_ATOM));

        $invalid = $parser->parseSetCookieHeader('a=b; Expires=not-a-date');
        self::assertNotNull($invalid);
        self::assertNull($invalid->expiresAt);
    }

    public function testParseSetCookieSkipsUnparsableExpiresValue(): void
    {
        $cookie = (new CookieParser())->parseSetCookieHeader('a=b; Expires=; Max-Age=abc; Path=relative; Domain=.Example.COM; SameSite=bogus');
        self::assertNotNull($cookie);
        self::assertNull($cookie->expiresAt);
        self::assertNull($cookie->maxAge);
        self::assertSame('/', $cookie->path);
        self::assertSame('example.com', $cookie->domain);
        self::assertSame(SameSite::Lax, $cookie->sameSite);
    }

    public function testParseSetCookieInvalidReturnsNull(): void
    {
        $parser = new CookieParser();

        self::assertNull($parser->parseSetCookieHeader(''));
        self::assertNull($parser->parseSetCookieHeader('novalue'));
        self::assertNull($parser->parseSetCookieHeader('bad name=value'));
        self::assertNull($parser->parseSetCookieHeader('a=b; SameSite=None'));
        self::assertNull($parser->parseSetCookieHeader('__Host-a=b; Secure; Path=/app'));
    }

    public function testParseSetCookiePrefixes(): void
    {
        $parser = new CookieParser();

        $host = $parser->parseSetCookieHeader('__Host-id=v; Secure; Path=/; SameSite=None');
        self::assertNotNull($host);
        self::assertSame('__Host-id', $host->name);
        self::assertTrue($host->secure);
        self::assertSame('/', $host->path);
        self::assertNull($host->domain);

        $secure = $parser->parseSetCookieHeader('__Secure-id=v; Secure');
        self::assertNotNull($secure);
        self::assertSame('__Secure-id', $secure->name);
    }

    public function testParseCookieHeader(): void
    {
        $parser = new CookieParser();
        $parsed = $parser->parseCookieHeader('a=1; b=hello%20world; c="quoted%3Dvalue"; a=2; empty=; broken; bad name=skip');

        self::assertSame([
            'a' => '2',
            'b' => 'hello world',
            'c' => 'quoted=value',
            'empty' => '',
        ], $parsed);
    }

    public function testParseCookieHeaderEmpty(): void
    {
        $parser = new CookieParser();
        self::assertSame([], $parser->parseCookieHeader(''));
        self::assertSame([], $parser->parseCookieHeader('  ; ; '));
    }

    public function testParseCookieHeaderKeepsPlus(): void
    {
        $parser = new CookieParser();
        self::assertSame(['a' => '1+2'], $parser->parseCookieHeader('a=1+2'));
    }

    public function testFromRequestPrefersCookieParams(): void
    {
        $request = (new ServerRequest('GET', 'https://example.com/', ['Cookie' => 'a=header']))->withCookieParams(['a' => 'param']);
        $result = (new CookieParser())->fromRequest($request);

        self::assertSame(['a' => 'param'], $result);
    }

    public function testFromRequestParsesCookieHeader(): void
    {
        $request = new ServerRequest('GET', 'https://example.com/', ['Cookie' => ['a=1', 'b=two%20words']]);
        $result = (new CookieParser())->fromRequest($request);

        self::assertSame(['a' => '1', 'b' => 'two words'], $result);
    }

    public function testFromRequestWithoutCookies(): void
    {
        $request = new ServerRequest('GET', 'https://example.com/');

        self::assertSame([], (new CookieParser())->fromRequest($request));
    }

    public function testParseDateCacheDoesNotReturnStaleValues(): void
    {
        $parser = new CookieParser();

        $first = $parser->parseSetCookieHeader('a=b; Expires=Wed, 02 Jan 2030 03:04:05 GMT');
        $second = $parser->parseSetCookieHeader('a=b; Expires=Thu, 03 Jan 2030 04:05:06 GMT');
        $firstAgain = $parser->parseSetCookieHeader('a=b; Expires=Wed, 02 Jan 2030 03:04:05 GMT');

        self::assertNotNull($first?->expiresAt);
        self::assertNotNull($second?->expiresAt);
        self::assertNotNull($firstAgain?->expiresAt);
        self::assertSame('2030-01-02T03:04:05+00:00', $first->expiresAt->format(DATE_ATOM));
        self::assertSame('2030-01-03T04:05:06+00:00', $second->expiresAt->format(DATE_ATOM));
        self::assertSame('2030-01-02T03:04:05+00:00', $firstAgain->expiresAt->format(DATE_ATOM));
    }

    public function testParseCookieHeaderHandlesQuotedAndPercentEncodedFastPaths(): void
    {
        $parser = new CookieParser();

        self::assertSame([
            'quoted' => 'plain',
            'raw' => 'a+b',
            'encoded' => 'x y=z',
        ], $parser->parseCookieHeader('quoted="plain"; raw=a+b; encoded=x%20y%3Dz'));
    }

    public function testParseSetCookieRejectsMalformedMaxAgeVariants(): void
    {
        $parser = new CookieParser();

        foreach (['--1', '1.5', '12x', '+5', ''] as $value) {
            $cookie = $parser->parseSetCookieHeader('a=b; Max-Age=' . $value);
            self::assertNotNull($cookie);
            self::assertNull($cookie->maxAge);
        }

        $negative = $parser->parseSetCookieHeader('a=b; Max-Age=-5');
        self::assertSame(-5, $negative?->maxAge);

        $zero = $parser->parseSetCookieHeader('a=b; Max-Age=-0');
        self::assertSame(0, $zero?->maxAge);
    }

    public function testFromRequestUsesSingleCookieHeaderFastPath(): void
    {
        $request = new ServerRequest('GET', 'https://example.com/', ['Cookie' => ['a=1; b=two%20words']]);
        $result = (new CookieParser())->fromRequest($request);

        self::assertSame(['a' => '1', 'b' => 'two words'], $result);
    }
}
