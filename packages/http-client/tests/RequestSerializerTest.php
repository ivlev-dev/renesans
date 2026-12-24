<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Client\Exception\RequestException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\RequestSerializer;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Stream;

final class RequestSerializerTest extends TestCase
{
    #[Test]
    public function serializesGetRequestWithHostDefaultsAndHeaders(): void
    {
        $options = new HttpClientOptions(defaultHeaders: [
            'X-Default' => 'default',
            'X-Common' => 'from-default',
        ]);
        $request = new Request(
            'GET',
            'http://example.com:8080/path?x=1&y=2',
            ['X-Common' => 'from-request', 'X-Custom' => ['a', 'b']],
        );

        $raw = RequestSerializer::serialize($request, $options, '');

        self::assertStringStartsWith("GET /path?x=1&y=2 HTTP/1.1\r\n", $raw);
        self::assertStringContainsString("\r\nHost: example.com:8080\r\n", $raw);
        self::assertStringContainsString("\r\nUser-Agent: Renesans HttpClient/0.1\r\n", $raw);
        $autoAcceptEncoding = 'gzip, deflate'
            . (extension_loaded('brotli') ? ', br' : '')
            . (extension_loaded('zstd') ? ', zstd' : '');
        self::assertStringContainsString("\r\nAccept-Encoding: " . $autoAcceptEncoding . "\r\n", $raw);
        self::assertStringContainsString("\r\nConnection: keep-alive\r\n", $raw);
        self::assertStringContainsString("\r\nX-Default: default\r\n", $raw);
        self::assertStringContainsString("\r\nX-Common: from-request\r\n", $raw);
        self::assertStringNotContainsString('from-default', $raw);
        self::assertStringContainsString("\r\nX-Custom: a\r\nX-Custom: b\r\n", $raw);
        self::assertStringNotContainsString('Content-Length', $raw);
        self::assertStringEndsWith("\r\n\r\n", $raw);
    }

    #[Test]
    public function hostAlwaysComesFromUriAndSupportsIpv6(): void
    {
        $request = new Request('GET', 'http://[::1]:8080/x', ['Host' => 'wrong.example']);

        $raw = RequestSerializer::serialize($request, new HttpClientOptions(), '');

        self::assertStringContainsString("\r\nHost: [::1]:8080\r\n", $raw);
        self::assertStringNotContainsString('wrong.example', $raw);
        self::assertStringNotContainsString('Host: wrong', $raw);
    }

    #[Test]
    public function defaultPortIsOmittedFromHostHeader(): void
    {
        $raw = RequestSerializer::serialize(
            new Request('GET', 'http://example.com/'),
            new HttpClientOptions(),
            '',
        );

        self::assertStringContainsString("\r\nHost: example.com\r\n", $raw);
    }

    #[Test]
    public function serializesBodyAndContentLength(): void
    {
        $request = new Request(
            'POST',
            'http://example.com/submit',
            ['Content-Length' => '999', 'Transfer-Encoding' => 'chunked'],
            new Stream('payload'),
        );

        $built = RequestSerializer::build($request, new HttpClientOptions(), 'payload');

        self::assertStringContainsString("\r\nContent-Length: 7\r\n", $built->data);
        self::assertStringNotContainsString('999', $built->data);
        self::assertStringNotContainsString('Transfer-Encoding', $built->data);
        self::assertStringEndsWith("\r\n\r\npayload", $built->data);
        self::assertFalse($built->closeRequested);
    }

    #[Test]
    public function chunkedRequestNeverEmitsContentLength(): void
    {
        $request = new Request(
            'POST',
            'http://example.com/stream',
            ['Content-Length' => '999', 'Transfer-Encoding' => 'chunked'],
        );

        $built = RequestSerializer::buildHead($request, new HttpClientOptions(), null, true);

        self::assertStringContainsString("\r\nTransfer-Encoding: chunked\r\n", $built->data);
        self::assertStringNotContainsString('Content-Length', $built->data);
        self::assertStringNotContainsString('999', $built->data);
    }

    #[Test]
    public function emptyPostBodyStillGetsContentLengthZero(): void
    {
        $raw = RequestSerializer::serialize(
            new Request('POST', 'http://example.com/'),
            new HttpClientOptions(),
            '',
        );

        self::assertStringContainsString("\r\nContent-Length: 0\r\n", $raw);
    }

    #[Test]
    public function getWithBodyGetsContentLength(): void
    {
        $raw = RequestSerializer::serialize(
            new Request('GET', 'http://example.com/'),
            new HttpClientOptions(),
            'abc',
        );

        self::assertStringContainsString("\r\nContent-Length: 3\r\n", $raw);
        self::assertStringEndsWith("\r\n\r\nabc", $raw);
    }

    #[Test]
    public function deleteWithoutBodyHasNoContentLength(): void
    {
        $raw = RequestSerializer::serialize(
            new Request('DELETE', 'http://example.com/item'),
            new HttpClientOptions(),
            '',
        );

        self::assertStringNotContainsString('Content-Length', $raw);
    }

    #[Test]
    public function nullUserAgentAndDisabledDecompressionOmitHeaders(): void
    {
        $options = new HttpClientOptions(userAgent: null, decompress: false);
        $raw = RequestSerializer::serialize(new Request('GET', 'http://example.com/'), $options, '');

        self::assertStringNotContainsString('User-Agent', $raw);
        self::assertStringNotContainsString('Accept-Encoding', $raw);
    }

    #[Test]
    public function acceptEncodingOptionControlsHeaderAndRequestHeaderWins(): void
    {
        $explicit = new HttpClientOptions(acceptEncoding: 'br;q=1.0, gzip;q=0.5');
        $raw = RequestSerializer::serialize(new Request('GET', 'http://example.com/'), $explicit, '');
        self::assertStringContainsString("\r\nAccept-Encoding: br;q=1.0, gzip;q=0.5\r\n", $raw);

        $disabled = new HttpClientOptions(acceptEncoding: '');
        $raw = RequestSerializer::serialize(new Request('GET', 'http://example.com/'), $disabled, '');
        self::assertStringNotContainsString('Accept-Encoding', $raw);

        $withDefault = new HttpClientOptions(
            acceptEncoding: 'br',
            defaultHeaders: ['Accept-Encoding' => 'gzip'],
        );
        $raw = RequestSerializer::serialize(new Request('GET', 'http://example.com/'), $withDefault, '');
        self::assertStringContainsString("\r\nAccept-Encoding: gzip\r\n", $raw);
        self::assertStringNotContainsString('Accept-Encoding: br', $raw);

        $withRequest = new HttpClientOptions(
            acceptEncoding: 'br',
            defaultHeaders: ['Accept-Encoding' => 'gzip'],
        );
        $raw = RequestSerializer::serialize(
            new Request('GET', 'http://example.com/', ['Accept-Encoding' => 'zstd']),
            $withRequest,
            '',
        );
        self::assertStringContainsString("\r\nAccept-Encoding: zstd\r\n", $raw);
        self::assertStringNotContainsString('Accept-Encoding: gzip', $raw);
        self::assertStringNotContainsString('Accept-Encoding: br', $raw);
    }

    #[Test]
    public function explicitAcceptEncodingIsSentEvenWhenDecompressionIsDisabled(): void
    {
        $options = new HttpClientOptions(decompress: false, acceptEncoding: 'gzip');
        $raw = RequestSerializer::serialize(new Request('GET', 'http://example.com/'), $options, '');

        self::assertStringContainsString("\r\nAccept-Encoding: gzip\r\n", $raw);
    }

    #[Test]
    public function keepAliveFalseForcesConnectionClose(): void
    {
        $options = new HttpClientOptions(keepAlive: false);
        $request = new Request('GET', 'http://example.com/', ['Connection' => 'keep-alive']);

        $built = RequestSerializer::build($request, $options, '');

        self::assertStringContainsString("\r\nConnection: close\r\n", $built->data);
        self::assertStringNotContainsString('Connection: keep-alive', $built->data);
        self::assertTrue($built->closeRequested);
    }

    #[Test]
    public function requestConnectionCloseIsDetected(): void
    {
        $request = new Request('GET', 'http://example.com/', ['Connection' => 'close']);

        $built = RequestSerializer::build($request, new HttpClientOptions(), '');

        self::assertStringContainsString("\r\nConnection: close\r\n", $built->data);
        self::assertTrue($built->closeRequested);
    }

    #[Test]
    public function readsBodyFromCurrentStreamPosition(): void
    {
        $stream = new Stream('hello');
        $request = new Request('POST', 'http://example.com/', [], $stream);
        self::assertSame('he', $request->getBody()->read(2));

        self::assertSame('llo', RequestSerializer::readBody($request));
    }

    #[Test]
    public function unreadableBodyThrowsRequestException(): void
    {
        $stream = new Stream('hello');
        $request = new Request('POST', 'http://example.com/', [], $stream);
        $stream->close();

        try {
            RequestSerializer::readBody($request);
            self::fail('Expected RequestException');
        } catch (RequestException $error) {
            self::assertSame($request, $error->getRequest());
        }
    }

    #[Test]
    public function invalidMethodThrowsRequestException(): void
    {
        $request = new class ('GET', 'http://example.com/') extends Request {
            public function getMethod(): string
            {
                return 'BAD METHOD';
            }
        };

        $this->expectException(RequestException::class);
        RequestSerializer::serialize($request, new HttpClientOptions(), '');
    }

    #[Test]
    public function invalidTargetThrowsRequestException(): void
    {
        $request = new class ('GET', 'http://example.com/') extends Request {
            public function getRequestTarget(): string
            {
                return '/bad target';
            }
        };

        $this->expectException(RequestException::class);
        RequestSerializer::serialize($request, new HttpClientOptions(), '');
    }

    #[Test]
    public function invalidHeaderNameThrowsRequestException(): void
    {
        $request = new class ('GET', 'http://example.com/') extends Request {
            public function getHeaders(): array
            {
                return ['Bad Name' => ['value']];
            }
        };

        try {
            RequestSerializer::serialize($request, new HttpClientOptions(), '');
            self::fail('Expected RequestException');
        } catch (RequestException $error) {
            self::assertSame($request, $error->getRequest());
        }
    }

    #[Test]
    public function invalidHeaderValueThrowsRequestException(): void
    {
        $request = new class ('GET', 'http://example.com/') extends Request {
            public function getHeaders(): array
            {
                return ['X-Test' => ["a\r\nb"]];
            }
        };

        $this->expectException(RequestException::class);
        RequestSerializer::serialize($request, new HttpClientOptions(), '');
    }

    #[Test]
    public function missingHostThrowsRequestException(): void
    {
        $request = new Request('GET', '/relative');

        $this->expectException(RequestException::class);
        RequestSerializer::serialize($request, new HttpClientOptions(), '');
    }
}
