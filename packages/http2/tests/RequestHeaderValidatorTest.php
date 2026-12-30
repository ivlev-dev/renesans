<?php

declare(strict_types=1);

namespace Renesans\Http2\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\Exception\HeaderException;
use Renesans\Http2\Server\RequestHeaderValidator;

final class RequestHeaderValidatorTest extends TestCase
{
    #[Test]
    public function validatesRequestPseudoHeadersAndRegularHeaders(): void
    {
        $head = RequestHeaderValidator::validate([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':authority', 'example.test:8080'],
            [':path', '/items?x=1'],
            ['x-test', 'one'],
            ['cookie', 'a=b'],
        ]);

        self::assertSame('GET', $head->method);
        self::assertSame('http', $head->scheme);
        self::assertSame('example.test:8080', $head->authority);
        self::assertSame('/items?x=1', $head->path);
        self::assertSame(['one'], $head->getHeaderValues('x-test'));
        self::assertNull($head->getContentLength());
    }

    #[Test]
    public function hostHeaderSuppliesAuthorityWhenPseudoHeaderIsAbsent(): void
    {
        $head = RequestHeaderValidator::validate([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':path', '/'],
            ['host', 'example.test'],
        ]);

        self::assertSame('example.test', $head->authority);
    }

    #[Test]
    public function contentLengthIsParsed(): void
    {
        $head = RequestHeaderValidator::validate([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', '/'],
            ['content-length', '5'],
        ]);

        self::assertSame(5, $head->getContentLength());
    }

    /**
     * @return iterable<string, array{list<array{0: string, 1: string}>}>
     */
    public static function invalidHeadersProvider(): iterable
    {
        yield 'uppercase name' => [[
            [':method', 'GET'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', '/'],
            ['X-Test', '1'],
        ]];
        yield 'connection header' => [[
            [':method', 'GET'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', '/'],
            ['connection', 'close'],
        ]];
        yield 'transfer encoding' => [[
            [':method', 'POST'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', '/'],
            ['transfer-encoding', 'chunked'],
        ]];
        yield 'te not trailers' => [[
            [':method', 'GET'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', '/'],
            ['te', 'gzip'],
        ]];
        yield 'missing method' => [[
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', '/'],
        ]];
        yield 'missing scheme' => [[
            [':method', 'GET'],
            [':authority', 'example.test'],
            [':path', '/'],
        ]];
        yield 'missing path' => [[
            [':method', 'GET'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
        ]];
        yield 'missing authority' => [[
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/'],
        ]];
        yield 'duplicate pseudo header' => [[
            [':method', 'GET'],
            [':method', 'POST'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', '/'],
        ]];
        yield 'pseudo after regular' => [[
            [':method', 'GET'],
            [':scheme', 'http'],
            ['x-test', '1'],
            [':authority', 'example.test'],
            [':path', '/'],
        ]];
        yield 'unknown pseudo header' => [[
            [':method', 'GET'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', '/'],
            [':unknown', 'x'],
        ]];
        yield 'invalid path' => [[
            [':method', 'GET'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', 'relative'],
        ]];
        yield 'asterisk non-options' => [[
            [':method', 'GET'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', '*'],
        ]];
        yield 'invalid content length' => [[
            [':method', 'POST'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', '/'],
            ['content-length', 'abc'],
        ]];
        yield 'conflicting content length' => [[
            [':method', 'POST'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', '/'],
            ['content-length', '5'],
            ['content-length', '6'],
        ]];
        yield 'conflicting authority and host' => [[
            [':method', 'GET'],
            [':scheme', 'http'],
            [':authority', 'a.test'],
            [':path', '/'],
            ['host', 'b.test'],
        ]];
        yield 'conflicting host headers without authority' => [[
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/'],
            ['host', 'a.test'],
            ['host', 'b.test'],
        ]];
        yield 'duplicate host headers without authority' => [[
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/'],
            ['host', 'a.test'],
            ['host', 'a.test'],
        ]];
        yield 'content length overflow' => [[
            [':method', 'POST'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', '/'],
            ['content-length', '999999999999999999999'],
        ]];
        yield 'connect with scheme and path without protocol' => [[
            [':method', 'CONNECT'],
            [':scheme', 'https'],
            [':authority', 'example.test:443'],
            [':path', '/'],
        ]];
        yield 'connect missing authority' => [[
            [':method', 'CONNECT'],
            [':scheme', 'https'],
            [':path', '/'],
        ]];
        yield 'extended connect invalid protocol token' => [[
            [':method', 'CONNECT'],
            [':protocol', 'a b'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', '/wt'],
        ]];
        yield 'extended connect missing path' => [[
            [':method', 'CONNECT'],
            [':protocol', 'webtransport'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
        ]];
        yield 'protocol on regular request' => [[
            [':method', 'GET'],
            [':protocol', 'webtransport'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', '/'],
        ]];
        yield 'invalid method token' => [[
            [':method', 'GE T'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', '/'],
        ]];
    }

    #[Test]
    public function acceptsConnectAndExtendedConnectRequests(): void
    {
        $connect = RequestHeaderValidator::validate([
            [':method', 'CONNECT'],
            [':authority', 'example.test:443'],
        ]);
        self::assertSame('CONNECT', $connect->method);
        self::assertSame('', $connect->scheme);
        self::assertSame('', $connect->path);
        self::assertSame('example.test:443', $connect->authority);

        $connectHost = RequestHeaderValidator::validate([
            [':method', 'CONNECT'],
            ['host', 'example.test:443'],
        ]);
        self::assertSame('example.test:443', $connectHost->authority);

        $extended = RequestHeaderValidator::validate([
            [':method', 'CONNECT'],
            [':protocol', 'webtransport'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', '/wt'],
        ]);
        self::assertSame('CONNECT', $extended->method);
        self::assertSame('https', $extended->scheme);
        self::assertSame('/wt', $extended->path);
    }

    #[Test]
    public function acceptsAuthorityAndHostWithEquivalentDefaultPorts(): void
    {
        $head = RequestHeaderValidator::validate([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':authority', 'Example.Test:80'],
            [':path', '/'],
            ['host', 'example.test'],
        ]);

        self::assertSame('Example.Test:80', $head->authority);
    }

    #[Test]
    public function acceptsMaximumContentLengthWithinIntRange(): void
    {
        $head = RequestHeaderValidator::validate([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', '/'],
            ['content-length', (string) \PHP_INT_MAX],
        ]);

        self::assertSame(\PHP_INT_MAX, $head->getContentLength());
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidHeadersProvider')]
    public function rejectsInvalidHeaders(array $headers): void
    {
        $this->expectException(HeaderException::class);
        RequestHeaderValidator::validate($headers);
    }
}
