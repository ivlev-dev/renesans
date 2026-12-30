<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Client\Exception\HttpClientException;
use Renesans\Http\Client\Exception\NetworkException;
use Renesans\Http\Client\Exception\TimeoutException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\ProtocolException;
use Renesans\Http\Message\Request;
use Renesans\Server\Connection;

use function Renesans\Coroutine\delay;

final class RawHttpTest extends HttpClientTestCase
{
    #[Test]
    public function decodesChunkedResponseWithTrailersAndReusesConnection(): void
    {
        $connections = 0;
        $server = $this->startRawServer(function (Connection $connection) use (&$connections): void {
            $connections++;

            while (($request = $this->readServerRequest($connection)) !== null) {
                if ($request['target'] === '/one') {
                    $connection->write(
                        "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nX-Test: a\r\n\r\n"
                        . "5\r\nhello\r\n6\r\n world\r\n0\r\nX-Trailer: ignored\r\n\r\n",
                        2.0,
                    );
                } elseif ($request['target'] === '/two') {
                    $connection->write(
                        "HTTP/1.1 200 OK\r\nContent-Length: 6\r\n\r\nsecond",
                        2.0,
                    );
                }
            }
        });

        $client = $this->createClient();
        $base = $this->serverUrl($server);

        $first = $client->sendRequest(new Request('GET', $base . '/one'));
        self::assertSame(200, $first->getStatusCode());
        self::assertSame('hello world', (string) $first->getBody());
        self::assertSame('a', $first->getHeaderLine('X-Test'));
        self::assertFalse($first->hasHeader('X-Trailer'));

        $second = $client->sendRequest(new Request('GET', $base . '/two'));
        self::assertSame('second', (string) $second->getBody());
        self::assertSame(1, $connections);
    }

    #[Test]
    public function readsChunkedResponseSplitAcrossPacketsWithTrailersAndReusesConnection(): void
    {
        $connections = 0;
        $server = $this->startRawServer(function (Connection $connection) use (&$connections): void {
            $connections++;

            while (($request = $this->readServerRequest($connection)) !== null) {
                if ($request['target'] !== '/split') {
                    $connection->write(
                        "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok",
                        2.0,
                    );

                    continue;
                }

                $connection->write(
                    "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nContent-Type: text/plain\r\n\r\n",
                    2.0,
                );
                $connection->write("5", 2.0);
                delay(0.005);
                $connection->write("\r", 2.0);
                delay(0.005);
                $connection->write("\nhell", 2.0);
                delay(0.005);
                $connection->write("o\r\n", 2.0);
                delay(0.005);
                $connection->write("0\r\nX-Trailer: t\r\n\r\n", 2.0);
            }
        });

        $client = $this->createClient(new HttpClientOptions(responseBufferThreshold: 0));
        $base = $this->serverUrl($server);

        $first = $client->sendRequest(new Request('GET', $base . '/split'));
        self::assertSame(200, $first->getStatusCode());
        self::assertSame('hello', (string) $first->getBody());
        self::assertSame('text/plain', $first->getHeaderLine('Content-Type'));

        $second = $client->sendRequest(new Request('GET', $base . '/next'));
        self::assertSame('ok', (string) $second->getBody());
        self::assertSame(1, $connections);
    }

    #[Test]
    public function readsCloseDelimitedResponse(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            $connection->write(
                "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\n\r\nclose-body",
                2.0,
            );
        });

        $client = $this->createClient();
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('1.1', $response->getProtocolVersion());
        self::assertSame('close-body', (string) $response->getBody());
    }

    #[Test]
    public function skipsInformationalResponsesBeforeFinalResponse(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            $connection->write(
                "HTTP/1.1 100 Continue\r\n\r\n"
                . "HTTP/1.1 103 Early Hints\r\nLink: </style.css>; rel=preload\r\n\r\n"
                . "HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\ndone",
                2.0,
            );
        });

        $client = $this->createClient();
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('done', (string) $response->getBody());
        self::assertFalse($response->hasHeader('Link'));
    }

    #[Test]
    public function decompressesGzipAndDeflateAndRejectsBrokenEncoding(): void
    {
        $gzipPlain = 'Hello gzip world';
        $gzip = gzencode($gzipPlain);
        self::assertNotFalse($gzip);
        $zlibPlain = 'Hello zlib world';
        $zlib = gzcompress($zlibPlain);
        self::assertNotFalse($zlib);
        $rawPlain = 'Raw deflate world';
        $raw = gzdeflate($rawPlain);
        self::assertNotFalse($raw);

        $server = $this->startRawServer(function (Connection $connection) use (
            $gzip,
            $zlib,
            $raw,
        ): void {
            while (($request = $this->readServerRequest($connection)) !== null) {
                if ($request['target'] === '/gzip') {
                    $connection->write(
                        "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: "
                        . strlen($gzip) . "\r\n\r\n" . $gzip,
                        2.0,
                    );
                } elseif ($request['target'] === '/zlib') {
                    $connection->write(
                        "HTTP/1.1 200 OK\r\nContent-Encoding: deflate\r\nContent-Length: "
                        . strlen($zlib) . "\r\n\r\n" . $zlib,
                        2.0,
                    );
                } elseif ($request['target'] === '/raw') {
                    $connection->write(
                        "HTTP/1.1 200 OK\r\nContent-Encoding: deflate\r\nContent-Length: "
                        . strlen($raw) . "\r\n\r\n" . $raw,
                        2.0,
                    );
                } elseif ($request['target'] === '/broken') {
                    $connection->write(
                        "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: 4\r\n\r\nnope",
                        2.0,
                    );
                }
            }
        });

        $client = $this->createClient();
        $base = $this->serverUrl($server);

        $gzipResponse = $client->sendRequest(new Request('GET', $base . '/gzip'));
        self::assertSame($gzipPlain, (string) $gzipResponse->getBody());
        self::assertFalse($gzipResponse->hasHeader('Content-Encoding'));
        self::assertSame((string) strlen($gzipPlain), $gzipResponse->getHeaderLine('Content-Length'));

        $zlibResponse = $client->sendRequest(new Request('GET', $base . '/zlib'));
        self::assertSame($zlibPlain, (string) $zlibResponse->getBody());
        self::assertFalse($zlibResponse->hasHeader('Content-Encoding'));
        self::assertSame((string) strlen($zlibPlain), $zlibResponse->getHeaderLine('Content-Length'));

        $rawResponse = $client->sendRequest(new Request('GET', $base . '/raw'));
        self::assertSame($rawPlain, (string) $rawResponse->getBody());

        $this->expectException(HttpClientException::class);
        $client->sendRequest(new Request('GET', $base . '/broken'));
    }

    #[Test]
    public function decompressionCanBeDisabled(): void
    {
        $plain = 'compressed';
        $gzip = gzencode($plain);
        self::assertNotFalse($gzip);
        $server = $this->startRawServer(function (Connection $connection) use ($gzip): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            $connection->write(
                "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: "
                . strlen($gzip) . "\r\n\r\n" . $gzip,
                2.0,
            );
        });

        $client = $this->createClient(new HttpClientOptions(decompress: false));
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/'));

        self::assertSame('gzip', $response->getHeaderLine('Content-Encoding'));
        self::assertSame($gzip, (string) $response->getBody());
        self::assertFalse($response->hasHeader('Accept-Encoding'));
    }

    #[Test]
    public function exceedingMaxHeaderBytesThrowsHttpClientException(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            $connection->write(
                "HTTP/1.1 200 OK\r\nX-Long: " . str_repeat('a', 100) . "\r\nContent-Length: 0\r\n\r\n",
                2.0,
            );
        });

        $client = $this->createClient(new HttpClientOptions(maxHeaderBytes: 32));

        $this->expectException(HttpClientException::class);
        $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/'));
    }

    #[Test]
    public function exceedingMaxResponseBytesThrowsHttpClientException(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            if ($request['target'] === '/cl') {
                $connection->write(
                    "HTTP/1.1 200 OK\r\nContent-Length: 11\r\n\r\n01234567890",
                    2.0,
                );
            } else {
                $connection->write(
                    "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n"
                    . "5\r\n12345\r\n6\r\n123456\r\n0\r\n\r\n",
                    2.0,
                );
            }
        });

        $client = $this->createClient(new HttpClientOptions(maxResponseBytes: 10));
        $base = $this->serverUrl($server);

        try {
            $client->sendRequest(new Request('GET', $base . '/cl'));
            self::fail('Expected HttpClientException');
        } catch (HttpClientException) {
        }

        $this->expectException(HttpClientException::class);
        $client->sendRequest(new Request('GET', $base . '/chunked'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function teAndClHeaderOrders(): array
    {
        return [
            'Transfer-Encoding first' => ["Transfer-Encoding: chunked\r\nContent-Length: 5\r\n"],
            'Content-Length first' => ["Content-Length: 5\r\nTransfer-Encoding: chunked\r\n"],
        ];
    }

    #[Test]
    #[DataProvider('teAndClHeaderOrders')]
    public function rejectsResponseWithBothTransferEncodingAndContentLength(string $framingHeaders): void
    {
        $server = $this->startRawServer(function (Connection $connection) use ($framingHeaders): void {
            if ($this->readServerRequest($connection) === null) {
                return;
            }

            $connection->write(
                "HTTP/1.1 200 OK\r\n" . $framingHeaders . "\r\n5\r\nhello\r\n0\r\n\r\n",
                2.0,
            );
        });

        $client = $this->createClient();

        try {
            $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/'));
            self::fail('Expected protocol error');
        } catch (HttpClientException $error) {
            self::assertInstanceOf(ProtocolException::class, $error->getPrevious());
            self::assertStringContainsString('Transfer-Encoding', $error->getMessage());
            self::assertStringContainsString('Content-Length', $error->getMessage());
        }
    }

    #[Test]
    public function malformedStatusLineAndHeadersThrowHttpClientException(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            if ($request['target'] === '/status') {
                $connection->write(
                    "HTTX/1.1 200 OK\r\nContent-Length: 0\r\n\r\n",
                    2.0,
                );
            } else {
                $connection->write(
                    "HTTP/1.1 200 OK\r\nBadHeader\r\nContent-Length: 0\r\n\r\n",
                    2.0,
                );
            }
        });

        $client = $this->createClient();
        $base = $this->serverUrl($server);

        try {
            $client->sendRequest(new Request('GET', $base . '/status'));
            self::fail('Expected HttpClientException');
        } catch (HttpClientException) {
        }

        $this->expectException(HttpClientException::class);
        $client->sendRequest(new Request('GET', $base . '/header'));
    }

    #[Test]
    public function rejectsControlCharactersInResponseStatusAndHeaders(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            if ($request['target'] === '/header') {
                $connection->write(
                    "HTTP/1.1 200 OK\r\nX-Bad: value\x00bad\r\nContent-Length: 0\r\n\r\n",
                    2.0,
                );
            } else {
                $connection->write(
                    "HTTP/1.1 200 OK\x0Bbad\r\nContent-Length: 0\r\n\r\n",
                    2.0,
                );
            }
        });
        $client = $this->createClient();
        $base = $this->serverUrl($server);

        try {
            $client->sendRequest(new Request('GET', $base . '/header'));
            self::fail('Expected HttpClientException');
        } catch (HttpClientException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(HttpClientException::class);
        $client->sendRequest(new Request('GET', $base . '/reason'));
    }

    #[Test]
    public function preservesCompressionHeadersForNoBodyResponsesAndEmptyEncodedBody(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            while (($request = $this->readServerRequest($connection)) !== null) {
                $response = match ($request['target']) {
                    '/head' => "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: 123\r\n\r\n",
                    '/304' => "HTTP/1.1 304 Not Modified\r\nContent-Encoding: br\r\nContent-Length: 456\r\n\r\n",
                    '/204' => "HTTP/1.1 204 No Content\r\nContent-Encoding: zstd\r\nContent-Length: 789\r\n\r\n",
                    '/empty-gzip' => "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: 0\r\n\r\n",
                    '/empty-br' => "HTTP/1.1 200 OK\r\nContent-Encoding: br\r\nContent-Length: 0\r\n\r\n",
                    '/empty-zstd' => "HTTP/1.1 200 OK\r\nContent-Encoding: zstd\r\nContent-Length: 0\r\n\r\n",
                    default => "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\n\r\n",
                };
                $connection->write($response, 2.0);
            }
        });
        $base = $this->serverUrl($server);

        foreach ([8192, 0] as $threshold) {
            $client = $this->createClient(new HttpClientOptions(responseBufferThreshold: $threshold));

            $head = $client->sendRequest(new Request('HEAD', $base . '/head'));
            self::assertSame(200, $head->getStatusCode());
            self::assertSame('gzip', $head->getHeaderLine('Content-Encoding'));
            self::assertSame('123', $head->getHeaderLine('Content-Length'));
            self::assertSame('', (string) $head->getBody());

            $notModified = $client->sendRequest(new Request('GET', $base . '/304'));
            self::assertSame(304, $notModified->getStatusCode());
            self::assertSame('br', $notModified->getHeaderLine('Content-Encoding'));
            self::assertSame('456', $notModified->getHeaderLine('Content-Length'));
            self::assertSame('', (string) $notModified->getBody());

            $noContent = $client->sendRequest(new Request('GET', $base . '/204'));
            self::assertSame(204, $noContent->getStatusCode());
            self::assertSame('zstd', $noContent->getHeaderLine('Content-Encoding'));
            self::assertSame('789', $noContent->getHeaderLine('Content-Length'));
            self::assertSame('', (string) $noContent->getBody());

            foreach (['gzip', 'br', 'zstd'] as $coding) {
                $empty = $client->sendRequest(new Request('GET', $base . '/empty-' . $coding));
                self::assertSame(200, $empty->getStatusCode());
                self::assertSame($coding, $empty->getHeaderLine('Content-Encoding'));
                self::assertSame('0', $empty->getHeaderLine('Content-Length'));
                self::assertSame('', (string) $empty->getBody());
            }
        }
    }

    #[Test]
    public function prematureConnectionCloseDuringBodyThrowsNetworkException(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            if ($request['target'] === '/body') {
                $connection->write(
                    "HTTP/1.1 200 OK\r\nContent-Length: 10\r\n\r\nabc",
                    2.0,
                );
            } else {
                $connection->write(
                    "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nab",
                    2.0,
                );
            }
        });

        $client = $this->createClient();
        $base = $this->serverUrl($server);

        try {
            $client->sendRequest(new Request('GET', $base . '/body'));
            self::fail('Expected NetworkException');
        } catch (NetworkException $error) {
            self::assertNotInstanceOf(TimeoutException::class, $error);
        }

        $this->expectException(NetworkException::class);
        $client->sendRequest(new Request('GET', $base . '/chunked'));
    }

    #[Test]
    public function staleKeepAliveConnectionIsRetriedForIdempotentRequest(): void
    {
        $connections = 0;
        $server = $this->startRawServer(function (Connection $connection) use (&$connections): void {
            $connections++;
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            $body = 'conn-' . $connections;
            $connection->write(
                "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body,
                2.0,
            );
        });

        $client = $this->createClient();
        $base = $this->serverUrl($server);

        $first = $client->sendRequest(new Request('GET', $base . '/first'));
        self::assertSame('conn-1', (string) $first->getBody());

        $second = $client->sendRequest(new Request('GET', $base . '/second'));
        self::assertSame('conn-2', (string) $second->getBody());
        self::assertSame(2, $connections);
    }

    #[Test]
    public function staleKeepAliveConnectionIsNotRetriedForNonIdempotentRequest(): void
    {
        $connections = 0;
        $server = $this->startRawServer(function (Connection $connection) use (&$connections): void {
            $connections++;
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            $body = 'conn-' . $connections;
            $connection->write(
                "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body,
                2.0,
            );
        });

        $client = $this->createClient();
        $base = $this->serverUrl($server);

        $first = $client->sendRequest(new Request('POST', $base . '/first', [], 'x'));
        self::assertSame('conn-1', (string) $first->getBody());

        try {
            $client->sendRequest(new Request('POST', $base . '/second', [], 'y'));
            self::fail('Expected NetworkException');
        } catch (NetworkException $error) {
            self::assertNotInstanceOf(TimeoutException::class, $error);
        }

        self::assertSame(1, $connections);
    }
}
