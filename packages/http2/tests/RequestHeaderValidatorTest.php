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
