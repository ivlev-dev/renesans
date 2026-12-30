<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Client\Exception\RequestException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\Http2\Http2RequestSerializer;
use Renesans\Http\Client\Internal\Http2\Http2ResponseHeaders;
use Renesans\Http\Client\Internal\ProtocolException;
use Renesans\Http\Client\Internal\RequestSerializer;
use Renesans\Http\Message\Request;

final class HeaderValidationTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function forbiddenControlCharacters(): iterable
    {
        yield 'nul' => ["a\x00b"];
        yield 'vertical tab' => ["a\x0Bb"];
        yield 'del' => ["a\x7Fb"];
        yield 'crlf' => ["a\r\nb"];
    }

    #[Test]
    #[DataProvider('forbiddenControlCharacters')]
    public function rejectsControlCharactersInSerializedHeadersAndTargets(string $value): void
    {
        $options = new HttpClientOptions();

        foreach (['/path', '/target' . $value] as $index => $target) {
            $request = $index === 0
                ? new class ($value) extends Request {
                    public function __construct(private string $badValue)
                    {
                        parent::__construct('GET', 'http://example.com/');
                    }

                    public function getHeaders(): array
                    {
                        return ['X-Bad' => [$this->badValue]];
                    }
                }
            : new class ($target) extends Request {
                public function __construct(private string $badTarget)
                {
                    parent::__construct('GET', 'http://example.com/');
                }

                public function getRequestTarget(): string
                {
                    return $this->badTarget;
                }
            };

            try {
                RequestSerializer::buildHead($request, $options, null, false);
                self::fail('Expected RequestException');
            } catch (RequestException) {
                $this->addToAssertionCount(1);
            }

            try {
                Http2RequestSerializer::build($request, $options, null);
                self::fail('Expected RequestException');
            } catch (RequestException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    #[DataProvider('forbiddenControlCharacters')]
    public function rejectsControlCharactersInOptions(string $value): void
    {
        foreach ([
            static fn () => new HttpClientOptions(userAgent: 'Agent' . $value),
            static fn () => new HttpClientOptions(defaultHeaders: ['X-Test' => 'v' . $value]),
            static fn () => new HttpClientOptions(acceptEncoding: 'gzip' . $value),
        ] as $factory) {
            try {
                $factory();
                self::fail('Expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        new HttpClientOptions(sensitiveHeaders: ['Bad Header']);
    }

    #[Test]
    #[DataProvider('forbiddenControlCharacters')]
    public function rejectsControlCharactersInResponseHeaders(string $value): void
    {
        try {
            Http2ResponseHeaders::parse([
                [':status', '200'],
                ['x-bad', $value],
            ]);
            self::fail('Expected ProtocolException');
        } catch (ProtocolException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(ProtocolException::class);
        Http2ResponseHeaders::parseTrailers([
            ['x-bad', $value],
        ]);
    }

    #[Test]
    public function allowsHorizontalTabInHeaderValues(): void
    {
        $parsed = Http2ResponseHeaders::parse([
            [':status', '200'],
            ['x-tab', "a\tb"],
        ]);

        self::assertSame(["a\tb"], $parsed['headers']['x-tab']);
        $raw = RequestSerializer::serialize(
            new Request('GET', 'http://example.com/', ['X-Tab' => "a\tb"]),
            new HttpClientOptions(),
            '',
        );
        self::assertStringContainsString("X-Tab: a\tb\r\n", $raw);
    }

    #[Test]
    #[DataProvider('forbiddenConnectionHeaders')]
    public function rejectsConnectionSpecificRequestHeadersInHttp2(string $headerName): void
    {
        $request = new Request('GET', 'http://example.com/', [$headerName => 'x']);

        $this->expectException(RequestException::class);
        Http2RequestSerializer::build($request, new HttpClientOptions(), null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forbiddenConnectionHeaders(): iterable
    {
        yield 'connection' => ['Connection'];
        yield 'keep-alive' => ['Keep-Alive'];
        yield 'proxy-connection' => ['Proxy-Connection'];
        yield 'transfer-encoding' => ['Transfer-Encoding'];
        yield 'upgrade' => ['Upgrade'];
        yield 'te other' => ['TE'];
    }

    #[Test]
    public function rejectsForbiddenDefaultHeaderInHttp2(): void
    {
        $request = new Request('GET', 'http://example.com/');

        $this->expectException(RequestException::class);
        Http2RequestSerializer::build(
            $request,
            new HttpClientOptions(defaultHeaders: ['Connection' => 'keep-alive']),
            null,
        );
    }

    #[Test]
    public function rejectsTeHeaderWithoutTrailersValueInHttp2(): void
    {
        $request = new Request('GET', 'http://example.com/', ['TE' => ['gzip, trailers']]);

        $this->expectException(RequestException::class);
        Http2RequestSerializer::build($request, new HttpClientOptions(), null);
    }

    #[Test]
    public function preservesTeTrailersAndSkipsSuppressedHeadersInHttp2(): void
    {
        $request = new Request('GET', 'http://example.com/', ['TE' => ['trailers'], 'X-Keep' => ['yes']]);
        $headers = Http2RequestSerializer::build(
            $request,
            new HttpClientOptions(defaultHeaders: [
                'Authorization' => 'Bearer secret',
                'Cookie' => 'a=1',
                'X-Default' => 'default',
            ]),
            null,
            null,
            ['authorization', 'cookie'],
        );

        $pairs = [];

        foreach ($headers as [$name, $value]) {
            $pairs[] = $name . ': ' . $value;
        }

        self::assertContains('te: trailers', $pairs);
        self::assertContains('x-keep: yes', $pairs);
        self::assertContains('x-default: default', $pairs);
        self::assertNotContains('authorization: Bearer secret', $pairs);
        self::assertNotContains('cookie: a=1', $pairs);
    }

    #[Test]
    public function skipsSuppressedHeadersInHttp1(): void
    {
        $request = new Request('GET', 'http://example.com/', ['X-Keep' => 'yes']);
        $built = RequestSerializer::buildHead(
            $request,
            new HttpClientOptions(defaultHeaders: [
                'Authorization' => 'Bearer secret',
                'Cookie' => 'a=1',
                'X-Default' => 'default',
            ]),
            null,
            false,
            origin: null,
            suppressedHeaders: ['authorization', 'cookie'],
        );

        self::assertStringNotContainsString('Authorization', $built->data);
        self::assertStringNotContainsString('Cookie', $built->data);
        self::assertStringContainsString('X-Default: default', $built->data);
        self::assertStringContainsString('X-Keep: yes', $built->data);
    }
}
