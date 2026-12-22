<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\ResponseBodyStream;
use Renesans\Http\Client\Tests\Support\Http2TestConnection;
use Renesans\Http\Message\Request;
use Renesans\Server\Connection;

use function Renesans\Coroutine\delay;

final class CompressionIntegrationTest extends HttpClientTestCase
{
    private function expectedAcceptEncoding(): string
    {
        return 'gzip, deflate'
            . (extension_loaded('brotli') ? ', br' : '')
            . (extension_loaded('zstd') ? ', zstd' : '');
    }

    #[Test]
    public function http1DecompressesGzipDeflateBrotliZstdAndCompositeAndSendsDefaultHeader(): void
    {
        $plain = 'compressed over http1';
        $gzip = gzencode($plain);
        $deflate = gzcompress($plain);
        $brotli = brotli_compress($plain);
        $zstd = zstd_compress($plain);
        self::assertIsString($gzip);
        self::assertIsString($deflate);
        self::assertIsString($brotli);
        self::assertIsString($zstd);
        $comboGzip = gzencode($plain);
        self::assertIsString($comboGzip);
        $combo = brotli_compress($comboGzip);
        self::assertIsString($combo);

        $acceptEncodings = [];
        $server = $this->startRawServer(function (Connection $connection) use (
            $gzip,
            $deflate,
            $brotli,
            $zstd,
            $combo,
            &$acceptEncodings,
        ): void {
            while (($request = $this->readServerRequest($connection)) !== null) {
                $acceptEncodings[] = $request['headers']['accept-encoding'][0] ?? null;
                $body = match ($request['target']) {
                    '/gzip' => $gzip,
                    '/deflate' => $deflate,
                    '/br' => $brotli,
                    '/zstd' => $zstd,
                    '/combo' => $combo,
                    default => '',
                };
                $encoding = match ($request['target']) {
                    '/gzip' => 'gzip',
                    '/deflate' => 'deflate',
                    '/br' => 'br',
                    '/zstd' => 'zstd',
                    '/combo' => 'gzip, br',
                    default => 'identity',
                };
                $connection->write(
                    "HTTP/1.1 200 OK\r\nContent-Encoding: $encoding\r\nContent-Length: "
                    . strlen($body) . "\r\nX-Path: " . $request['target'] . "\r\n\r\n" . $body,
                    2.0,
                );
            }
        });

        $client = $this->createClient();
        $base = $this->serverUrl($server);

        foreach (['/gzip', '/deflate', '/br', '/zstd', '/combo'] as $path) {
            $response = $client->sendRequest(new Request('GET', $base . $path));
            self::assertSame(200, $response->getStatusCode());
            self::assertSame($plain, (string) $response->getBody());
            self::assertFalse($response->hasHeader('Content-Encoding'));
            self::assertSame((string) strlen($plain), $response->getHeaderLine('Content-Length'));
            self::assertSame($path, $response->getHeaderLine('X-Path'));
        }

        self::assertCount(5, $acceptEncodings);
        foreach ($acceptEncodings as $acceptEncoding) {
            self::assertSame($this->expectedAcceptEncoding(), $acceptEncoding);
        }
    }

    #[Test]
    public function explicitOptionHeaderPriorityAndDisabledDecompressionWorkOverHttp1(): void
    {
        $plain = 'header policy';
        $gzip = gzencode($plain);
        self::assertIsString($gzip);
        $seen = [];
        $server = $this->startRawServer(function (Connection $connection) use ($gzip, &$seen): void {
            while (($request = $this->readServerRequest($connection)) !== null) {
                $path = $request['target'];
                $seen[$path] = $request['headers']['accept-encoding'][0] ?? null;

                if ($path === '/compressed') {
                    $connection->write(
                        "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: "
                        . strlen($gzip) . "\r\n\r\n" . $gzip,
                        2.0,
                    );

                    continue;
                }

                $connection->write("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok", 2.0);
            }
        });
        $base = $this->serverUrl($server);

        $explicitClient = $this->createClient(new HttpClientOptions(acceptEncoding: 'br, gzip;q=0.5'));
        self::assertSame('ok', (string) $explicitClient->sendRequest(new Request('GET', $base . '/explicit'))->getBody());

        $disabledClient = $this->createClient(new HttpClientOptions(acceptEncoding: ''));
        self::assertSame('ok', (string) $disabledClient->sendRequest(new Request('GET', $base . '/disabled'))->getBody());

        $defaultHeaderClient = $this->createClient(new HttpClientOptions(
            acceptEncoding: 'br',
            defaultHeaders: ['Accept-Encoding' => 'gzip'],
        ));
        self::assertSame(
            'ok',
            (string) $defaultHeaderClient->sendRequest(new Request('GET', $base . '/default-header'))->getBody(),
        );

        $requestHeaderClient = $this->createClient(new HttpClientOptions(acceptEncoding: 'br'));
        self::assertSame(
            'ok',
            (string) $requestHeaderClient->sendRequest(
                new Request('GET', $base . '/request-header', ['Accept-Encoding' => 'zstd']),
            )->getBody(),
        );

        $rawClient = $this->createClient(new HttpClientOptions(decompress: false));
        $rawResponse = $rawClient->sendRequest(new Request('GET', $base . '/compressed'));
        self::assertSame($gzip, (string) $rawResponse->getBody());
        self::assertSame('gzip', $rawResponse->getHeaderLine('Content-Encoding'));
        self::assertSame((string) strlen($gzip), $rawResponse->getHeaderLine('Content-Length'));

        self::assertSame('br, gzip;q=0.5', $seen['/explicit'] ?? null);
        self::assertArrayHasKey('/disabled', $seen);
        self::assertNull($seen['/disabled']);
        self::assertSame('gzip', $seen['/default-header'] ?? null);
        self::assertSame('zstd', $seen['/request-header'] ?? null);
        self::assertArrayHasKey('/compressed', $seen);
        self::assertNull($seen['/compressed']);
    }

    #[Test]
    public function largeCompressedResponseOnStreamingThresholdIsBufferedAndDecoded(): void
    {
        $plain = str_repeat('0123456789abcdef-compressed-stream-', 20_000);
        $gzip = gzencode($plain);
        self::assertIsString($gzip);
        $server = $this->startRawServer(function (Connection $connection) use ($gzip): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            $connection->write(
                "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nContent-Encoding: gzip\r\n\r\n",
                2.0,
            );
            $half = intdiv(strlen($gzip), 2);
            $first = substr($gzip, 0, $half);
            $second = substr($gzip, $half);
            $connection->write(dechex(strlen($first)) . "\r\n" . $first . "\r\n", 2.0);
            delay(0.02);
            $connection->write(
                dechex(strlen($second)) . "\r\n" . $second . "\r\n0\r\n\r\n",
                2.0,
            );
        });

        $client = $this->createClient(new HttpClientOptions(responseBufferThreshold: 0));
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/large'));

        self::assertNotInstanceOf(ResponseBodyStream::class, $response->getBody());
        self::assertSame($plain, (string) $response->getBody());
        self::assertFalse($response->hasHeader('Content-Encoding'));
        self::assertSame((string) strlen($plain), $response->getHeaderLine('Content-Length'));
    }

    #[Test]
    public function http2DecompressesBrotliZstdGzipAndCompositeAndSendsDefaultHeader(): void
    {
        $plain = 'compressed over h2c';
        $gzip = gzencode($plain);
        self::assertIsString($gzip);
        $brotli = brotli_compress($plain);
        self::assertIsString($brotli);
        $zstd = zstd_compress($plain);
        self::assertIsString($zstd);
        $combo = brotli_compress($gzip);
        self::assertIsString($combo);
        $seen = [];
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (
            $gzip,
            $brotli,
            $zstd,
            $combo,
            &$seen,
        ): void {
            while (($request = $h2->readRequest(2.0)) !== null) {
                $path = $request['path'];
                $seen[$path] = $request['headers']['accept-encoding'][0] ?? null;

                if ($path === '/gzip') {
                    $h2->sendResponse($request['streamId'], 200, [
                        'Content-Encoding' => 'gzip',
                        'Content-Length' => (string) strlen($gzip),
                    ], $gzip);
                } elseif ($path === '/br') {
                    $h2->sendResponse($request['streamId'], 200, [
                        'Content-Encoding' => 'br',
                        'Content-Length' => (string) strlen($brotli),
                    ], $brotli);
                } elseif ($path === '/zstd') {
                    $h2->sendResponse($request['streamId'], 200, [
                        'Content-Encoding' => 'zstd',
                        'Content-Length' => (string) strlen($zstd),
                    ], $zstd);
                } elseif ($path === '/combo') {
                    $h2->sendResponse($request['streamId'], 200, [
                        'Content-Encoding' => 'gzip, br',
                        'Content-Length' => (string) strlen($combo),
                    ], $combo);
                } else {
                    $h2->sendResponse($request['streamId'], 200, [], 'ok');
                }
            }
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true));
        $base = 'http://127.0.0.1:' . $server->getPort();

        foreach (['/gzip', '/br', '/zstd', '/combo'] as $path) {
            $response = $client->sendRequest(new Request('GET', $base . $path));
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('2.0', $response->getProtocolVersion());
            self::assertSame($plain, (string) $response->getBody());
            self::assertFalse($response->hasHeader('Content-Encoding'));
            self::assertSame((string) strlen($plain), $response->getHeaderLine('Content-Length'));
        }

        foreach (['/gzip', '/br', '/zstd', '/combo'] as $path) {
            self::assertSame($this->expectedAcceptEncoding(), $seen[$path] ?? null);
        }
    }

    #[Test]
    public function http2PushCompressedResponseIsDecoded(): void
    {
        $plain = 'pushed compressed body';
        $brotli = brotli_compress($plain);
        self::assertIsString($brotli);
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use ($brotli): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendPushPromise($request['streamId'], 2, [
                [':method', 'GET'],
                [':scheme', 'http'],
                [':authority', $request['authority']],
                [':path', '/asset'],
            ]);
            $h2->sendResponse(2, 200, [
                'Content-Encoding' => 'br',
                'Content-Length' => (string) strlen($brotli),
            ], $brotli);
            $h2->sendResponse($request['streamId'], 200, [], 'main-body');
            $h2->readFrame(0.2);
        });

        $pushed = [];
        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));
        $client->onPush(static function (RequestInterface $request, ResponseInterface $response) use (&$pushed): void {
            $pushed[] = $response;
        });
        $response = $client->sendRequest(new Request(
            'GET',
            'http://127.0.0.1:' . $server->getPort() . '/index',
        ));

        self::assertSame('main-body', (string) $response->getBody());
        $this->waitUntil(static function () use (&$pushed): bool {
            return count($pushed) === 1;
        });
        self::assertSame($plain, (string) $pushed[0]->getBody());
        self::assertFalse($pushed[0]->hasHeader('Content-Encoding'));
        self::assertSame((string) strlen($plain), $pushed[0]->getHeaderLine('Content-Length'));
    }

    private function waitUntil(callable $condition, float $timeout = 3.0): void
    {
        $this->inCoroutine(static function () use ($condition, $timeout): void {
            $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);

            while (!$condition()) {
                if (hrtime(true) >= $deadline) {
                    throw new \RuntimeException('Condition was not met in time');
                }

                delay(0.01);
            }
        }, $timeout + 1.0);
    }
}
