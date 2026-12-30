<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;
use Renesans\Http\Tests\Support\ForeignResponse;
use Renesans\Http\Tests\Support\UnboundedStream;

require_once __DIR__ . '/HttpTestCase.php';
require_once __DIR__ . '/Support/UnboundedStream.php';
require_once __DIR__ . '/Support/ForeignResponse.php';

final class ResponseSerializationTest extends HttpTestCase
{
    private function createResponseServer(?HttpServerOptions $options = null): HttpServer
    {
        $server = $this->startHttpServer($options);
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $path = $request->getUri()->getPath();

            return match ($path) {
                '/auto' => new Response(200, [], 'hello'),
                '/empty' => new Response(204, ['X-Custom' => 'yes']),
                '/not-modified' => new Response(304, ['ETag' => '"abc"']),
                '/chunked' => new Response(200, ['Content-Type' => 'text/plain'], new UnboundedStream('chunked-body-data')),
                '/chunked-declared' => new Response(
                    200,
                    ['Transfer-Encoding' => 'chunked'],
                    new UnboundedStream('manual-chunked'),
                ),
                '/head' => new Response(200, ['X-Head' => '1'], 'hello world'),
                '/head-stream' => new Response(200, ['X-Head' => '1'], new UnboundedStream('never-send')),
                '/informational' => new Response(103, ['Link' => '</style.css>; rel=preload'], 'ignored'),
                '/cookies' => new Response(
                    200,
                    ['Set-Cookie' => ['a=1; Path=/', 'b=2; Path=/'], 'X-Multi' => ['one', 'two'], 'Date' => 'Mon, 01 Jan 2024 00:00:00 GMT'],
                    'cookies',
                ),
                '/custom-status' => new Response(418, [], 'teapot'),
                '/custom-reason' => new Response(200, [], 'fine', '1.1', 'Everything Fine'),
                '/explicit-length' => new Response(200, ['Content-Length' => '5'], 'hello'),
                '/mismatched-length' => new Response(200, ['Content-Length' => '999'], 'hello'),
                '/conflicting-framing' => new Response(
                    200,
                    ['Content-Length' => '5', 'Transfer-Encoding' => 'chunked'],
                    'hello',
                ),
                '/close' => new Response(200, ['Connection' => 'close'], 'bye'),
                '/http10-chunked' => new Response(200, [], new UnboundedStream('raw-until-close')),
                default => new Response(404, ['Content-Type' => 'text/plain'], 'missing'),
            };
        });

        return $server;
    }

    #[Test]
    public function responseAddsContentLengthAndDate(): void
    {
        $server = $this->createResponseServer();

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/auto');
            $this->assertSame(200, $response->status);
            $this->assertSame('5', $response->getHeader('Content-Length'));
            $this->assertSame('hello', $response->body);
            $this->assertNotNull($response->getHeader('Date'));
            $this->assertSame('HTTP/1.1', $response->protocolVersion);
        });
    }

    #[Test]
    public function dateHeaderCanBeDisabledAndCustomDateIsPreserved(): void
    {
        $server = $this->createResponseServer(new HttpServerOptions(includeDateHeader: false));

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/auto');
            $this->assertFalse($response->hasHeader('Date'));

            $cookies = $this->httpRequest($server, 'GET', '/cookies');
            $this->assertSame(['Mon, 01 Jan 2024 00:00:00 GMT'], $cookies->getHeaderValues('Date'));
        });
    }

    #[Test]
    public function mismatchedContentLengthIsReplacedWithChunkedFraming(): void
    {
        $server = $this->createResponseServer();

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/mismatched-length');
            $this->assertSame(200, $response->status);
            $this->assertFalse($response->hasHeader('Content-Length'));
            $this->assertSame('chunked', \strtolower((string) $response->getHeader('Transfer-Encoding')));
            $this->assertSame('hello', $response->body);
        });
    }

    #[Test]
    public function transferEncodingSupersedesContentLength(): void
    {
        $server = $this->createResponseServer();

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/conflicting-framing');
            $this->assertSame(200, $response->status);
            $this->assertFalse($response->hasHeader('Content-Length'));
            $this->assertSame('chunked', \strtolower((string) $response->getHeader('Transfer-Encoding')));
            $this->assertSame('hello', $response->body);
        });
    }

    #[Test]
    public function unknownBodySizeUsesChunkedTransferEncodingForHttp11(): void
    {
        $server = $this->createResponseServer();

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/chunked');
            $this->assertSame(200, $response->status);
            $this->assertSame('chunked', \strtolower((string) $response->getHeader('Transfer-Encoding')));
            $this->assertFalse($response->hasHeader('Content-Length'));
            $this->assertSame('chunked-body-data', $response->body);
        });
    }

    #[Test]
    public function explicitlyDeclaredChunkedEncodingIsEncoded(): void
    {
        $server = $this->createResponseServer();

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/chunked-declared');
            $this->assertSame('chunked', \strtolower((string) $response->getHeader('Transfer-Encoding')));
            $this->assertSame('manual-chunked', $response->body);
        });
    }

    #[Test]
    public function unknownBodySizeForHttp10IsSentRawAndClosesConnection(): void
    {
        $server = $this->createResponseServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $client->write("GET /http10-chunked HTTP/1.0\r\n\r\n");
            $response = $client->readResponse();
            $this->assertSame(200, $response->status);
            $this->assertFalse($response->hasHeader('Transfer-Encoding'));
            $this->assertFalse($response->hasHeader('Content-Length'));
            $this->assertSame('close', \strtolower((string) $response->getHeader('Connection')));
            $this->assertSame('raw-until-close', $response->body);
        });
    }

    #[Test]
    public function foreignResponseHeadersAreValidatedBeforeSerialization(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            if ($request->getUri()->getPath() !== '/foreign') {
                return new Response(200, [], 'next-ok');
            }

            return new ForeignResponse(
                200,
                [
                    'X-Good' => ['ok'],
                    'X-Bad' => ["value\r\nInjected: yes"],
                    'Bad Name' => ['drop'],
                    'X-Nul' => ["bad\0value"],
                ],
                'foreign-body',
            );
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /foreign HTTP/1.1\r\nHost: $host\r\n\r\n");
            $response = $client->readResponse();
            $this->assertSame(200, $response->status);
            $this->assertSame('ok', $response->getHeader('X-Good'));
            $this->assertFalse($response->hasHeader('Injected'));
            $this->assertFalse($response->hasHeader('X-Bad'));
            $this->assertFalse($response->hasHeader('X-Nul'));
            $this->assertSame('foreign-body', $response->body);

            $client->write("GET /next HTTP/1.1\r\nHost: $host\r\n\r\n");
            $this->assertSame('next-ok', $client->readResponse()->body);
        });
    }

    #[Test]
    public function headResponseHasContentLengthButNoBodyAndConnectionStaysUsable(): void
    {
        $server = $this->createResponseServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("HEAD /head HTTP/1.1\r\nHost: $host\r\n\r\n");
            $response = $client->readResponse(true);
            $this->assertSame(200, $response->status);
            $this->assertSame('11', $response->getHeader('Content-Length'));
            $this->assertSame('1', $response->getHeader('X-Head'));
            $this->assertSame('', $response->body);

            $client->write("GET /auto HTTP/1.1\r\nHost: $host\r\n\r\n");
            $second = $client->readResponse();
            $this->assertSame('hello', $second->body);
        });
    }

    #[Test]
    public function headResponseWithUnknownBodySizeHasNoFramingHeaders(): void
    {
        $server = $this->createResponseServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("HEAD /head-stream HTTP/1.1\r\nHost: $host\r\n\r\n");
            $response = $client->readResponse(true);
            $this->assertSame(200, $response->status);
            $this->assertSame('1', $response->getHeader('X-Head'));
            $this->assertFalse($response->hasHeader('Content-Length'));
            $this->assertFalse($response->hasHeader('Transfer-Encoding'));

            $client->write("GET /auto HTTP/1.1\r\nHost: $host\r\n\r\n");
            $this->assertSame('hello', $client->readResponse()->body);
        });
    }

    #[Test]
    public function informationalResponseHasNoBodyAndKeepsConnectionFraming(): void
    {
        $server = $this->createResponseServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /informational HTTP/1.1\r\nHost: $host\r\n\r\n");
            $informational = $client->readResponse();
            $this->assertSame(103, $informational->status);
            $this->assertFalse($informational->hasHeader('Content-Length'));
            $this->assertFalse($informational->hasHeader('Transfer-Encoding'));
            $this->assertSame('</style.css>; rel=preload', $informational->getHeader('Link'));
            $this->assertSame('', $informational->body);

            $client->write("GET /auto HTTP/1.1\r\nHost: $host\r\n\r\n");
            $this->assertSame('hello', $client->readResponse()->body);
        });
    }

    #[Test]
    public function noContentAndNotModifiedHaveNoBodyOrFramingHeaders(): void
    {
        $server = $this->createResponseServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /empty HTTP/1.1\r\nHost: $host\r\n\r\n");
            $empty = $client->readResponse();
            $this->assertSame(204, $empty->status);
            $this->assertFalse($empty->hasHeader('Content-Length'));
            $this->assertFalse($empty->hasHeader('Transfer-Encoding'));
            $this->assertSame('yes', $empty->getHeader('X-Custom'));
            $this->assertSame('', $empty->body);

            $client->write("GET /not-modified HTTP/1.1\r\nHost: $host\r\n\r\n");
            $notModified = $client->readResponse();
            $this->assertSame(304, $notModified->status);
            $this->assertFalse($notModified->hasHeader('Content-Length'));
            $this->assertFalse($notModified->hasHeader('Transfer-Encoding'));
            $this->assertSame('"abc"', $notModified->getHeader('ETag'));

            $client->write("GET /auto HTTP/1.1\r\nHost: $host\r\n\r\n");
            $this->assertSame(200, $client->readResponse()->status);
        });
    }

    #[Test]
    public function multipleHeaderValuesAreSerializedAsSeparateLines(): void
    {
        $server = $this->createResponseServer();

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/cookies');
            $this->assertSame(['a=1; Path=/', 'b=2; Path=/'], $response->getHeaderValues('Set-Cookie'));
            $this->assertSame(['one', 'two'], $response->getHeaderValues('X-Multi'));
        });
    }

    #[Test]
    public function customStatusAndReasonAreSerialized(): void
    {
        $server = $this->createResponseServer();

        $this->inCoroutine(function () use ($server): void {
            $teapot = $this->httpRequest($server, 'GET', '/custom-status');
            $this->assertSame(418, $teapot->status);
            $this->assertSame("I'm a teapot", $teapot->reason);

            $custom = $this->httpRequest($server, 'GET', '/custom-reason');
            $this->assertSame(200, $custom->status);
            $this->assertSame('Everything Fine', $custom->reason);
        });
    }

    #[Test]
    public function serializerSanitizesControlCharactersFromForeignReasonPhrase(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $inner = new Response(200, ['Content-Type' => 'text/plain'], 'safe-body');

            return new class ($inner) implements ResponseInterface {
                public function __construct(private readonly ResponseInterface $inner)
                {
                }

                public function getStatusCode(): int
                {
                    return $this->inner->getStatusCode();
                }

                /**
                 * @return ResponseInterface
                 */
                public function withStatus(int $code, string $reasonPhrase = ''): ResponseInterface
                {
                    return $this->inner->withStatus($code, $reasonPhrase);
                }

                public function getReasonPhrase(): string
                {
                    return "OK\r\nX-Injected: 1";
                }

                public function getProtocolVersion(): string
                {
                    return $this->inner->getProtocolVersion();
                }

                /**
                 * @return ResponseInterface
                 */
                public function withProtocolVersion(string $version): ResponseInterface
                {
                    return $this->inner->withProtocolVersion($version);
                }

                public function getHeaders(): array
                {
                    return $this->inner->getHeaders();
                }

                public function hasHeader(string $name): bool
                {
                    return $this->inner->hasHeader($name);
                }

                public function getHeader(string $name): array
                {
                    return $this->inner->getHeader($name);
                }

                public function getHeaderLine(string $name): string
                {
                    return $this->inner->getHeaderLine($name);
                }

                /**
                 * @return ResponseInterface
                 */
                public function withHeader(string $name, $value): ResponseInterface
                {
                    return $this->inner->withHeader($name, $value);
                }

                /**
                 * @return ResponseInterface
                 */
                public function withAddedHeader(string $name, $value): ResponseInterface
                {
                    return $this->inner->withAddedHeader($name, $value);
                }

                /**
                 * @return ResponseInterface
                 */
                public function withoutHeader(string $name): ResponseInterface
                {
                    return $this->inner->withoutHeader($name);
                }

                public function getBody(): StreamInterface
                {
                    return $this->inner->getBody();
                }

                /**
                 * @return ResponseInterface
                 */
                public function withBody(StreamInterface $body): ResponseInterface
                {
                    return $this->inner->withBody($body);
                }
            };
        });

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/crlf');
            $this->assertSame(200, $response->status);
            $this->assertSame('safe-body', $response->body);
            $this->assertFalse($response->hasHeader('X-Injected'));
            $this->assertStringNotContainsString("\r", $response->reason);
            $this->assertStringNotContainsString("\n", $response->reason);
        });
    }

    #[Test]
    public function explicitContentLengthIsRespected(): void
    {
        $server = $this->createResponseServer();

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/explicit-length');
            $this->assertSame(['5'], $response->getHeaderValues('Content-Length'));
            $this->assertSame('hello', $response->body);
        });
    }

    #[Test]
    public function responseConnectionCloseClosesConnection(): void
    {
        $server = $this->createResponseServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /close HTTP/1.1\r\nHost: $host\r\n\r\n");
            $response = $client->readResponse();
            $this->assertSame('close', \strtolower((string) $response->getHeader('Connection')));
            $this->assertSame('bye', $response->body);
            $this->assertSame('', $client->readUntilEof());
        });
    }
}
