<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Compression\AcceptEncoding;
use Renesans\Http\Compression\CompressionAlgorithm;
use Renesans\Http\Compression\CompressionOptions;
use Renesans\Http\Compression\ResponseCompressor;
use Renesans\Http\Exception\NotAcceptableException;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Serialization\ContentNegotiator;
use Renesans\Http\Serialization\DefaultPayloadNormalizer;
use Renesans\Http\Serialization\SerializationException;
use Renesans\Http\Tests\Support\ForeignResponse;

require_once __DIR__ . '/HttpTestCase.php';
require_once __DIR__ . '/Support/ForeignResponse.php';

final class PerfHttpEquivalenceTest extends HttpTestCase
{
    #[Test]
    public function headerParsingPreservesTrimmingDuplicatesAndLimits(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            return new Response(200, ['Content-Type' => 'application/json'], \json_encode([
                'headers' => $request->getHeaders(),
                'cookies' => $request->getCookieParams(),
            ], \JSON_THROW_ON_ERROR));
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $client->write(
                "GET / HTTP/1.1\r\n"
                . "Host: example.test\r\n"
                . "X-Trim:\t  value with colon: inside \t \r\n"
                . "X-Empty:   \r\n"
                . "X-Dup: one\r\n"
                . "X-Dup: two\r\n"
                . "Cookie: a=b%20c; plain=value%\r\n"
                . "\r\n",
            );
            $response = $client->readResponse();
            $this->assertSame(200, $response->status);
            $payload = \json_decode($response->body, true, 512, \JSON_THROW_ON_ERROR);
            $this->assertSame(['value with colon: inside'], $payload['headers']['X-Trim']);
            $this->assertSame([''], $payload['headers']['X-Empty']);
            $this->assertSame(['one', 'two'], $payload['headers']['X-Dup']);
            $this->assertSame(['a' => 'b c', 'plain' => 'value%'], $payload['cookies']);
        });

        $limited = $this->startHttpServer(new \Renesans\Http\HttpServerOptions(maxHeaderCount: 3));
        $limited->setHandler(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $this->inCoroutine(function () use ($limited): void {
            $client = $this->connect($limited->getAddress());
            $client->write("GET / HTTP/1.1\r\nHost: x\r\nA: 1\r\nB: 2\r\n\r\n");
            $this->assertSame(200, $client->readResponse()->status);

            $client = $this->connect($limited->getAddress());
            $client->write("GET / HTTP/1.1\r\nHost: x\r\nA: 1\r\nB: 2\r\nBroken\r\n\r\n");
            $this->assertSame(431, $client->readResponse()->status);
        });
    }

    #[Test]
    public function acceptEncodingFastPathsAndCacheAreEquivalent(): void
    {
        $options = new CompressionOptions();
        $available = [];

        foreach (CompressionOptions::DEFAULT_ALGORITHMS as $token) {
            $algorithm = CompressionAlgorithm::fromToken($token);

            if ($algorithm !== null && \Renesans\Http\Compression\CompressionEncoder::isAvailable($algorithm)) {
                $available[] = $token;
            }
        }

        $expected = CompressionAlgorithm::Gzip;

        if (\in_array('zstd', $available, true)) {
            $expected = CompressionAlgorithm::Zstd;
        } elseif (\in_array('br', $available, true)) {
            $expected = CompressionAlgorithm::Brotli;
        }

        $this->assertSame('gzip', AcceptEncoding::negotiate(['gzip, deflate'], $options)?->token());
        $this->assertNull(AcceptEncoding::negotiate(['identity'], $options));
        $this->assertNull(AcceptEncoding::negotiate(['*/*'], $options));
        $this->assertTrue(AcceptEncoding::isIdentityAcceptable(['*']));
        $this->assertFalse(AcceptEncoding::isIdentityAcceptable(['*;q=0']));
        $this->assertSame('gzip', AcceptEncoding::negotiate(['gzip'], new CompressionOptions(algorithms: ['gzip']))?->token());

        $header = ['gzip;q=0.5, br;q=0.9, zstd;q=0.9'];
        $first = AcceptEncoding::negotiate($header, $options)?->token();
        $second = AcceptEncoding::negotiate($header, $options)?->token();
        $this->assertSame($first, $second);
        $this->assertSame($first, AcceptEncoding::negotiateTokens($header, $available, ['gzip']));
        $this->assertSame($expected->token(), AcceptEncoding::negotiate(['gzip, br, zstd'], $options)?->token());

        for ($index = 0; $index < 1030; $index++) {
            $unique = ['gzip;q=0.5, application/x-' . $index . ';q=0.8'];
            $this->assertSame(
                CompressionAlgorithm::Gzip->token(),
                AcceptEncoding::negotiate($unique, new CompressionOptions(algorithms: ['gzip']))?->token(),
            );
        }

        $this->assertSame($first, AcceptEncoding::negotiate($header, $options)?->token());
    }

    #[Test]
    public function compressionTrustedPathMatchesForeignResponseBehavior(): void
    {
        $text = \str_repeat('compressible ', 200);
        $trustedHeaders = [
            'Content-Type' => 'text/plain',
            'Vary' => 'Origin, accept-encoding',
            'ETag' => '"abc"',
            'Transfer-Encoding' => 'chunked',
        ];
        $foreignHeaders = [
            'content-type' => ['text/plain'],
            'vary' => ['Origin, accept-encoding'],
            'etag' => ['"abc"'],
            'transfer-encoding' => ['chunked'],
        ];
        $options = new CompressionOptions(algorithms: ['gzip']);
        $request = new ServerRequest('GET', 'http://localhost/', ['Accept-Encoding' => 'gzip']);

        $trusted = ResponseCompressor::transform(
            new Response(200, $trustedHeaders, $text),
            $request,
            'GET',
            $options,
        );
        $foreign = ResponseCompressor::transform(
            new ForeignResponse(200, $foreignHeaders, $text),
            $request,
            'GET',
            $options,
        );

        $this->assertInstanceOf(Response::class, $trusted);
        $this->assertNotInstanceOf(Response::class, $foreign);
        $this->assertSame(200, $trusted->getStatusCode());
        $this->assertSame('gzip', $trusted->getHeaderLine('Content-Encoding'));
        $this->assertSame('Origin, accept-encoding', $trusted->getHeaderLine('Vary'));
        $this->assertSame('W/"abc"', $trusted->getHeaderLine('ETag'));
        $this->assertFalse($trusted->hasHeader('Transfer-Encoding'));
        $this->assertSame((string) \strlen((string) $trusted->getBody()), $trusted->getHeaderLine('Content-Length'));
        $this->assertSame($text, \gzdecode((string) $trusted->getBody()));

        foreach (['Content-Encoding', 'Vary', 'ETag', 'Content-Length'] as $name) {
            $this->assertSame($trusted->getHeaderLine($name), $foreign->getHeaderLine($name), $name);
        }

        $this->assertFalse($foreign->hasHeader('Transfer-Encoding'));

        $small = ResponseCompressor::transform(
            new Response(200, ['Content-Type' => 'text/plain', 'X-Keep' => 'yes'], str_repeat('a', 10)),
            $request,
            'GET',
            new CompressionOptions(algorithms: ['gzip'], minSize: 50),
        );

        $this->assertInstanceOf(Response::class, $small);
        $this->assertSame('yes', $small->getHeaderLine('X-Keep'));
        $this->assertSame(str_repeat('a', 10), (string) $small->getBody());

        $notAcceptable = ResponseCompressor::transform(
            new Response(200, ['Content-Type' => 'text/plain'], $text),
            new ServerRequest('GET', 'http://localhost/', ['Accept-Encoding' => 'identity;q=0']),
            'GET',
            $options,
        );

        $this->assertSame(406, $notAcceptable->getStatusCode());
        $this->assertSame('Not Acceptable', $notAcceptable->getReasonPhrase());
        $this->assertSame('text/plain', $notAcceptable->getHeaderLine('Content-Type'));
        $this->assertSame('Not Acceptable', (string) $notAcceptable->getBody());
    }

    #[Test]
    public function contentNegotiatorCacheAndNormalizerFastPathsPreserveBehavior(): void
    {
        $json = new ContentNegotiator();
        $this->assertSame('application/json', $json->negotiate('application/json'));
        $this->assertSame('application/json', $json->negotiate('*/*'));
        $this->assertSame('application/json', $json->negotiate(''));
        $this->assertSame('application/json', $json->negotiate('application/vnd.api+json'));

        $headers = [
            'application/json;q=0.5, application/xml;q=0.9',
            'text/xml, application/xml;q=0.9',
            'application/*',
            'text/plain',
        ];
        $expected = ['application/xml', 'application/xml', 'application/json', null];
        $negotiator = new ContentNegotiator(xmlFormatter: new \Renesans\Http\Serialization\CallbackFormatter(
            'application/xml',
            static fn (mixed $value, callable $normalize): string => '<xml/>',
        ));

        foreach ($headers as $index => $header) {
            try {
                $result = $negotiator->negotiate($header);
                $this->assertSame($expected[$index], $result);
            } catch (NotAcceptableException) {
                $this->assertNull($expected[$index], $header);
            }

            try {
                $this->assertSame($negotiator->negotiate($header), $negotiator->negotiate($header));
            } catch (NotAcceptableException) {
                $this->assertSame($expected[$index], null);
            }
        }

        for ($index = 0; $index < 1030; $index++) {
            $this->assertSame(
                'application/json',
                $negotiator->negotiate('application/json;x=' . $index),
            );
        }

        $this->assertSame('application/xml', $negotiator->negotiate('application/xml'));

        $normalizer = new DefaultPayloadNormalizer();
        $scalarArray = ['a' => 1, 'b' => 'two', 'c' => null, 'd' => true, 'e' => 1.5];
        $this->assertSame($scalarArray, $normalizer->normalize($scalarArray));

        $date = new DateTimeImmutable('2024-01-02T03:04:05+00:00');
        $enum = \Renesans\Http\Tests\PerfHttpEnum::VALUE;
        $payload = ['flat' => $scalarArray, 'date' => $date, 'enum' => $enum, 'nested' => [null, 1, $scalarArray]];
        $normalized = $normalizer->normalize($payload);
        $this->assertSame($scalarArray, $normalized['flat']);
        $this->assertSame('2024-01-02T03:04:05+00:00', $normalized['date']);
        $this->assertSame('value', $normalized['enum']);
        $this->assertSame([null, 1, $scalarArray], $normalized['nested']);

        $cyclic = new \stdClass();
        $cyclic->self = $cyclic;

        try {
            $normalizer->normalize($cyclic);
            $this->fail('Expected circular reference exception');
        } catch (SerializationException) {
            $this->addToAssertionCount(1);
        }
    }
}

enum PerfHttpEnum: string
{
    case VALUE = 'value';
}
