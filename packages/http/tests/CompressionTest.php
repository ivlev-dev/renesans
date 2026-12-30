<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Compression\AcceptEncoding;
use Renesans\Http\Compression\CompressionAlgorithm;
use Renesans\Http\Compression\CompressionEncoder;
use Renesans\Http\Compression\CompressionOptions;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;
use Renesans\Http\StreamingBody;
use Renesans\Http\Tests\Support\Http2TestClient;

use function Renesans\Coroutine\delay;

require_once __DIR__ . '/HttpTestCase.php';
require_once __DIR__ . '/Support/Http2Response.php';
require_once __DIR__ . '/Support/Http2TestClient.php';

final class CompressionTest extends HttpTestCase
{
    private string $text;

    protected function setUp(): void
    {
        parent::setUp();

        $this->text = \str_repeat('hello world ', 400);
    }

    private function createServer(?HttpServerOptions $options = null): HttpServer
    {
        $text = $this->text;
        $server = $this->startHttpServer($options);
        $server->setHandler(static function (ServerRequestInterface $request) use ($text): ResponseInterface {
            $path = $request->getUri()->getPath();

            return match ($path) {
                '/text' => new Response(200, ['Content-Type' => 'text/plain'], $text),
                '/json' => new Response(200, ['Content-Type' => 'application/json; charset=utf-8'], $text),
                '/binary' => new Response(200, ['Content-Type' => 'image/png'], $text),
                '/small' => new Response(200, ['Content-Type' => 'text/plain'], 'tiny'),
                '/empty' => new Response(204),
                '/unsupported-status' => new Response(304, ['ETag' => '"x"']),
                '/preencoded' => new Response(200, ['Content-Type' => 'text/plain', 'Content-Encoding' => 'gzip'], 'preset'),
                '/no-transform' => new Response(200, ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-transform'], $text),
                '/range' => new Response(206, ['Content-Type' => 'text/plain', 'Content-Range' => 'bytes 0-10/100'], $text),
                '/etag' => new Response(200, ['Content-Type' => 'text/plain', 'ETag' => '"abc"'], $text),
                '/vary' => new Response(200, ['Content-Type' => 'text/plain', 'Vary' => 'Origin, accept-encoding'], $text),
                '/stream' => new Response(
                    200,
                    ['Content-Type' => 'text/plain'],
                    new StreamingBody(static function () use ($text): \Generator {
                        for ($index = 0; $index < 10; $index++) {
                            yield \substr($text, $index * 500, 500);
                            delay(0.005);
                        }
                    }),
                ),
                '/stream-small' => new Response(
                    200,
                    ['Content-Type' => 'text/plain'],
                    new StreamingBody(static function (): \Generator {
                        yield 'small-';
                        yield 'body';
                    }),
                ),
                default => new Response(404, ['Content-Type' => 'text/plain'], 'missing'),
            };
        });

        return $server;
    }

    private static function decode(string $encoding, string $body): string
    {
        $decoded = match ($encoding) {
            'gzip' => \gzdecode($body),
            'deflate' => \gzuncompress($body),
            'zstd' => \zstd_uncompress($body),
            'br' => \brotli_uncompress($body),
            default => false,
        };

        if (!\is_string($decoded)) {
            throw new \RuntimeException('Unable to decode ' . $encoding . ' body');
        }

        return $decoded;
    }

    #[Test]
    public function gzipZstdAndBrotliResponsesAreCompressedAndDecoded(): void
    {
        $server = $this->createServer();

        $this->inCoroutine(function () use ($server): void {
            foreach (['gzip', 'zstd', 'br', 'deflate'] as $encoding) {
                $response = $this->httpRequest($server, 'GET', '/text', ['Accept-Encoding' => $encoding]);
                $this->assertSame(200, $response->status, $encoding);
                $this->assertSame($encoding, $response->getHeader('Content-Encoding'), $encoding);
                $this->assertStringContainsString('Accept-Encoding', (string) $response->getHeader('Vary'), $encoding);
                $this->assertSame((string) \strlen($response->body), $response->getHeader('Content-Length'), $encoding);
                $this->assertSame($this->text, self::decode($encoding, $response->body), $encoding);
            }
        });
    }

    #[Test]
    public function negotiationRespectsQualityValuesAliasesAndPriority(): void
    {
        $server = $this->createServer();

        $this->inCoroutine(function () use ($server): void {
            $preferred = $this->httpRequest($server, 'GET', '/text', ['Accept-Encoding' => 'gzip;q=0.5, br;q=1.0']);
            $this->assertSame('br', $preferred->getHeader('Content-Encoding'));

            $tie = $this->httpRequest($server, 'GET', '/text', ['Accept-Encoding' => 'gzip, br, zstd']);
            $this->assertSame('zstd', $tie->getHeader('Content-Encoding'));

            $xGzip = $this->httpRequest($server, 'GET', '/text', ['Accept-Encoding' => 'x-gzip']);
            $this->assertSame('gzip', $xGzip->getHeader('Content-Encoding'));

            $excluded = $this->httpRequest($server, 'GET', '/text', ['Accept-Encoding' => 'gzip;q=0, *;q=0.5']);
            $this->assertSame('zstd', $excluded->getHeader('Content-Encoding'));

            $identityOnly = $this->httpRequest($server, 'GET', '/text', ['Accept-Encoding' => 'identity']);
            $this->assertFalse($identityOnly->hasHeader('Content-Encoding'));
            $this->assertSame($this->text, $identityOnly->body);

            $noHeader = $this->httpRequest($server, 'GET', '/text');
            $this->assertFalse($noHeader->hasHeader('Content-Encoding'));
            $this->assertSame($this->text, $noHeader->body);
        });

        $custom = $this->startHttpServer(new HttpServerOptions(
            compression: new CompressionOptions(algorithms: ['gzip', 'zstd']),
        ));
        $custom->setHandler(static fn (): ResponseInterface => new Response(
            200,
            ['Content-Type' => 'text/plain'],
            \str_repeat('custom-priority ', 200),
        ));

        $this->inCoroutine(function () use ($custom): void {
            $response = $this->httpRequest($custom, 'GET', '/', ['Accept-Encoding' => 'gzip, zstd']);
            $this->assertSame('gzip', $response->getHeader('Content-Encoding'));
        });
    }

    #[Test]
    public function compressionSkipsIneligibleResponsesAndCanBeDisabled(): void
    {
        $server = $this->createServer();

        $this->inCoroutine(function () use ($server): void {
            $head = $this->httpRequest($server, 'HEAD', '/text', ['Accept-Encoding' => 'gzip']);
            $this->assertFalse($head->hasHeader('Content-Encoding'));

            $small = $this->httpRequest($server, 'GET', '/small', ['Accept-Encoding' => 'gzip']);
            $this->assertFalse($small->hasHeader('Content-Encoding'));
            $this->assertSame('tiny', $small->body);

            $binary = $this->httpRequest($server, 'GET', '/binary', ['Accept-Encoding' => 'gzip']);
            $this->assertFalse($binary->hasHeader('Content-Encoding'));

            $empty = $this->httpRequest($server, 'GET', '/empty', ['Accept-Encoding' => 'gzip']);
            $this->assertSame(204, $empty->status);
            $this->assertFalse($empty->hasHeader('Content-Encoding'));

            $preencoded = $this->httpRequest($server, 'GET', '/preencoded', ['Accept-Encoding' => 'br']);
            $this->assertSame('gzip', $preencoded->getHeader('Content-Encoding'));
            $this->assertSame('preset', $preencoded->body);

            $noTransform = $this->httpRequest($server, 'GET', '/no-transform', ['Accept-Encoding' => 'gzip']);
            $this->assertFalse($noTransform->hasHeader('Content-Encoding'));

            $range = $this->httpRequest($server, 'GET', '/range', ['Accept-Encoding' => 'gzip']);
            $this->assertSame(206, $range->status);
            $this->assertFalse($range->hasHeader('Content-Encoding'));

            $notModified = $this->httpRequest($server, 'GET', '/unsupported-status', ['Accept-Encoding' => 'gzip']);
            $this->assertSame(304, $notModified->status);

            $json = $this->httpRequest($server, 'GET', '/json', ['Accept-Encoding' => 'gzip']);
            $this->assertSame('gzip', $json->getHeader('Content-Encoding'));

            $etag = $this->httpRequest($server, 'GET', '/etag', ['Accept-Encoding' => 'gzip']);
            $this->assertSame('W/"abc"', $etag->getHeader('ETag'));

            $identityEtag = $this->httpRequest($server, 'GET', '/etag');
            $this->assertSame('"abc"', $identityEtag->getHeader('ETag'));

            $vary = $this->httpRequest($server, 'GET', '/vary', ['Accept-Encoding' => 'gzip']);
            $this->assertSame('Origin, accept-encoding', $vary->getHeader('Vary'));
        });

        $disabled = $this->createServer(new HttpServerOptions(
            compression: new CompressionOptions(enabled: false),
        ));

        $this->inCoroutine(function () use ($disabled): void {
            $response = $this->httpRequest($disabled, 'GET', '/text', ['Accept-Encoding' => 'gzip']);
            $this->assertFalse($response->hasHeader('Content-Encoding'));
            $this->assertSame($this->text, $response->body);
        });
    }

    #[Test]
    public function streamingResponsesAreCompressedIncrementally(): void
    {
        $server = $this->createServer();

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/stream', ['Accept-Encoding' => 'zstd']);
            $this->assertSame('zstd', $response->getHeader('Content-Encoding'));
            $this->assertSame('chunked', \strtolower((string) $response->getHeader('Transfer-Encoding')));
            $this->assertSame($this->text, self::decode('zstd', $response->body));

            $small = $this->httpRequest($server, 'GET', '/stream-small', ['Accept-Encoding' => 'gzip']);
            $this->assertSame('gzip', $small->getHeader('Content-Encoding'));
            $this->assertSame('small-body', self::decode('gzip', $small->body));
        });
    }

    #[Test]
    public function compiledTypeMatchingAndOneShotEncoderCacheAreConsistent(): void
    {
        $options = new CompressionOptions();

        $this->assertTrue($options->isCompressibleType('text/plain; charset=utf-8'));
        $this->assertTrue($options->isCompressibleType('APPLICATION/VND.API+JSON'));
        $this->assertTrue($options->isCompressibleType('application/problem+xml'));
        $this->assertTrue($options->isCompressibleType('text/'));
        $this->assertFalse($options->isCompressibleType('image/png'));
        $this->assertFalse($options->isCompressibleType(''));
        $this->assertFalse($options->isCompressibleType('text/event-stream; charset=utf-8'));

        $this->assertSame('br', AcceptEncoding::negotiate(['gzip;q=0.500, br;q=1.000'], $options)?->token());
        $this->assertNull(AcceptEncoding::negotiate(['gzip;q=2'], $options));
        $this->assertNull(AcceptEncoding::negotiate(['gzip;q=1.0000'], $options));
        $this->assertSame('gzip', AcceptEncoding::negotiate(['x-gzip;q=0.9'], $options)?->token());

        $data = \str_repeat('cache-me ', 500);
        $otherData = $data . 'different';

        foreach (CompressionAlgorithm::cases() as $algorithm) {
            $first = CompressionEncoder::encodeAll($algorithm, $options, $data);
            $second = CompressionEncoder::encodeAll($algorithm, $options, $data);
            $this->assertSame($first, $second, $algorithm->value);
            $this->assertSame($data, self::decode($algorithm->value, $first), $algorithm->value);

            $other = CompressionEncoder::encodeAll($algorithm, $options, $otherData);
            $this->assertNotSame($first, $other, $algorithm->value);
            $this->assertSame($otherData, self::decode($algorithm->value, $other), $algorithm->value);
        }
    }

    #[Test]
    public function identityQualityZeroProducesNotAcceptable(): void
    {
        $options = new CompressionOptions();

        $this->assertTrue(AcceptEncoding::isIdentityAcceptable(['gzip;q=0']));
        $this->assertFalse(AcceptEncoding::isIdentityAcceptable(['identity;q=0']));
        $this->assertFalse(AcceptEncoding::isIdentityAcceptable(['*;q=0']));
        $this->assertFalse(AcceptEncoding::isIdentityAcceptable(['gzip;q=0, identity;q=0']));
        $this->assertFalse(AcceptEncoding::isIdentityAcceptable(['identity;q=0, *;q=0.5']));

        $server = $this->createServer();

        $this->inCoroutine(function () use ($server): void {
            foreach (['*;q=0', 'identity;q=0', 'gzip;q=0, identity;q=0'] as $header) {
                $response = $this->httpRequest($server, 'GET', '/text', ['Accept-Encoding' => $header]);
                $this->assertSame(406, $response->status, $header);
                $this->assertFalse($response->hasHeader('Content-Encoding'));
            }

            $identityAllowed = $this->httpRequest($server, 'GET', '/text', ['Accept-Encoding' => 'gzip;q=0']);
            $this->assertSame(200, $identityAllowed->status);
            $this->assertFalse($identityAllowed->hasHeader('Content-Encoding'));
            $this->assertSame($this->text, $identityAllowed->body);

            $http2 = $this->connect($server->getAddress());
            $client = new Http2TestClient($http2, $server->getHost() . ':' . $server->getPort());
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendRequest($streamId, 'GET', '/text', ['accept-encoding' => '*;q=0']);
            $response = $client->readResponse($streamId);
            $this->assertSame(406, $response->status);
        });
    }

    #[Test]
    public function unavailableAlgorithmsAreFilteredFromOptionsAndNegotiation(): void
    {
        $available = [];

        foreach (CompressionOptions::DEFAULT_ALGORITHMS as $token) {
            $algorithm = CompressionAlgorithm::fromToken($token);

            if ($algorithm !== null && CompressionEncoder::isAvailable($algorithm)) {
                $available[] = $token;
            }
        }

        $this->assertNotEmpty($available);
        $this->assertSame($available, (new CompressionOptions())->algorithms);

        $gzipOnly = new CompressionOptions(algorithms: ['gzip']);
        $this->assertSame(['gzip'], $gzipOnly->algorithms);
        $this->assertSame(
            'gzip',
            AcceptEncoding::negotiate(['br, zstd, gzip'], $gzipOnly)?->token(),
        );
        $this->assertNull(AcceptEncoding::negotiate(['br, zstd'], $gzipOnly));
    }

    #[Test]
    public function slowStreamingResponseSendsHeadersBeforeFirstChunk(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static fn (): ResponseInterface => new Response(
            200,
            ['Content-Type' => 'text/plain'],
            new StreamingBody(static function (): \Generator {
                delay(0.15);

                yield \str_repeat('slow-', 600);
            }),
        ));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /slow HTTP/1.1\r\nHost: $host\r\nConnection: close\r\nAccept-Encoding: gzip\r\n\r\n");
            $start = \hrtime(true);
            $head = $client->readUntil("\r\n\r\n");
            $elapsed = (\hrtime(true) - $start) / 1_000_000_000.0;

            $this->assertLessThan(0.1, $elapsed);
            $this->assertStringContainsString('Content-Encoding: gzip', $head);
            $this->assertStringContainsString('Transfer-Encoding: chunked', $head);
            $body = $client->readUntilEof();
            $this->assertNotSame('', $body);
        });
    }

    #[Test]
    public function http2ResponsesAreCompressed(): void
    {
        $server = $this->createServer();

        $this->inCoroutine(function () use ($server): void {
            $transport = $this->connect($server->getAddress());
            $client = new Http2TestClient($transport, $server->getHost() . ':' . $server->getPort());
            $client->open();

            foreach (['gzip', 'zstd', 'br'] as $encoding) {
                $streamId = $client->nextStreamId();
                $client->sendRequest($streamId, 'GET', '/text', ['accept-encoding' => $encoding]);
                $response = $client->readResponse($streamId);
                $this->assertSame(200, $response->status, $encoding);
                $this->assertSame($encoding, $response->getHeader('content-encoding'), $encoding);
                $this->assertStringContainsString('Accept-Encoding', (string) $response->getHeader('vary'), $encoding);
                $this->assertSame($this->text, self::decode($encoding, $response->body), $encoding);
            }

            $headId = $client->nextStreamId();
            $client->sendRequest($headId, 'HEAD', '/text', ['accept-encoding' => 'gzip']);
            $head = $client->readResponse($headId);
            $this->assertFalse($head->hasHeader('content-encoding'));
            $this->assertSame('', $head->body);
        });
    }
}
