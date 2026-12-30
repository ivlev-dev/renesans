<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Client\Exception\NetworkException;
use Renesans\Http\Client\Exception\RequestException;
use Renesans\Http\Client\Exception\TimeoutException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\ResponseBodySource;
use Renesans\Http\Client\Internal\ResponseBodyStream;
use Renesans\Http\Client\Tests\Support\StreamingTestBody;
use Renesans\Coroutine\Coroutine;
use Renesans\Http\Message\Request;
use Renesans\Server\Connection;

use function Renesans\Coroutine\delay;

final class StreamingIntegrationTest extends HttpClientTestCase
{
    #[Test]
    public function streamsChunkedRequestBodyFromGenerator(): void
    {
        $received = ['body' => '', 'chunked' => false, 'method' => '', 'target' => ''];
        $server = $this->startRawServer(function (Connection $connection) use (&$received): void {
            $request = $this->readStreamingRequest($connection);

            if ($request === null) {
                return;
            }

            $received['method'] = $request['method'];
            $received['target'] = $request['target'];
            $received['chunked'] = strtolower($request['headers']['transfer-encoding'][0] ?? '') === 'chunked';
            $received['body'] = $request['body'];
            $connection->write("HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok", 2.0);
        });

        $expected = str_repeat('x', 200_000);
        $body = new StreamingTestBody(static function (): \Generator {
            for ($i = 0; $i < 40; $i++) {
                yield str_repeat('x', 5000);
            }
        });
        $client = $this->createClient();
        $response = $client->sendRequest(new Request('POST', $this->serverUrl($server) . '/upload', [], $body));

        self::assertSame('ok', (string) $response->getBody());
        self::assertSame('POST', $received['method']);
        self::assertSame('/upload', $received['target']);
        self::assertTrue($received['chunked']);
        self::assertSame(200_000, strlen($received['body']));
        self::assertSame($expected, $received['body']);
    }

    #[Test]
    public function streamsChunkedResponseLazilyInParts(): void
    {
        $state = new \stdClass();
        $state->secondSent = false;
        $server = $this->startRawServer(function (Connection $connection) use ($state): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            $connection->write(
                "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nContent-Type: text/plain\r\n\r\n"
                . "5\r\nfirst\r\n",
                2.0,
            );
            delay(0.1);
            $state->secondSent = true;
            $connection->write("6\r\nsecond\r\n0\r\n\r\n", 2.0);
        });

        $client = $this->createClient(new HttpClientOptions(responseBufferThreshold: 0));
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/'));
        $stream = $response->getBody();

        self::assertInstanceOf(ResponseBodyStream::class, $stream);
        self::assertFalse($state->secondSent);
        self::assertSame('first', $stream->read(100));
        self::assertFalse($state->secondSent);
        self::assertSame('second', $stream->read(6));
        self::assertTrue($state->secondSent);
        self::assertSame('', $stream->read(1));
        self::assertTrue($stream->eof());
    }

    #[Test]
    public function streamsLargeFixedLengthResponseOutsideCoroutine(): void
    {
        $payload = str_repeat('0123456789abcdef', 12_500);
        $server = $this->startRawServer(function (Connection $connection) use ($payload): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            $connection->write(
                "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($payload) . "\r\n\r\n",
                2.0,
            );
            $connection->write($payload, 5.0);
        });

        $client = $this->createClient();
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/large'));
        $stream = $response->getBody();

        self::assertInstanceOf(ResponseBodyStream::class, $stream);
        self::assertSame(strlen($payload), $stream->getSize());
        $first = $stream->read(1024);
        self::assertSame(substr($payload, 0, 1024), $first);
        $rest = $stream->getContents();
        self::assertSame($payload, $first . $rest);
        self::assertTrue($stream->eof());
    }

    #[Test]
    public function closingLazyBodyReleasesConnection(): void
    {
        $connections = 0;
        $server = $this->startRawServer(function (Connection $connection) use (&$connections): void {
            $connections++;
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            if ($request['target'] === '/large') {
                $length = 100_000;
                $connection->write("HTTP/1.1 200 OK\r\nContent-Length: {$length}\r\n\r\n", 2.0);
                $connection->write(str_repeat('a', $length), 5.0);

                return;
            }

            $connection->write("HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nsmall", 2.0);
        });

        $client = $this->createClient();
        $base = $this->serverUrl($server);
        $large = $client->sendRequest(new Request('GET', $base . '/large'));
        self::assertInstanceOf(ResponseBodyStream::class, $large->getBody());
        self::assertSame(str_repeat('a', 100), $large->getBody()->read(100));
        $large->getBody()->close();
        self::assertFalse($large->getBody()->isReadable());
        self::assertTrue($large->getBody()->eof());

        $small = $client->sendRequest(new Request('GET', $base . '/small'));
        self::assertSame('small', (string) $small->getBody());
        self::assertSame(2, $connections);
    }

    #[Test]
    public function buffersDelayedSmallFixedLengthResponseWithinThreshold(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            $connection->write("HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\n", 2.0);
            delay(0.05);
            $connection->write('hello', 2.0);
        });

        $client = $this->createClient(new HttpClientOptions(responseBufferThreshold: 8192));
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/small'));

        self::assertNotInstanceOf(ResponseBodyStream::class, $response->getBody());
        self::assertSame('hello', (string) $response->getBody());
    }

    #[Test]
    public function delayedLargeFixedLengthResponseRemainsLazy(): void
    {
        $state = new \stdClass();
        $state->bodySent = false;
        $server = $this->startRawServer(function (Connection $connection) use ($state): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            $connection->write("HTTP/1.1 200 OK\r\nContent-Length: 100000\r\n\r\n", 2.0);
            delay(0.1);
            $state->bodySent = true;
            $connection->write(str_repeat('z', 100000), 2.0);
        });

        $client = $this->createClient(new HttpClientOptions(responseBufferThreshold: 8192));
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/large'));

        self::assertInstanceOf(ResponseBodyStream::class, $response->getBody());
        self::assertFalse($state->bodySent);
        $response->getBody()->close();
    }

    #[Test]
    public function idleEventLoopDuringSyncBodyReadFailsAndClosesSource(): void
    {
        $source = new class () implements ResponseBodySource {
            public int $closed = 0;

            public function readChunk(int $maxBytes, bool $wait, ?int $deadline): string
            {
                Coroutine::suspend();

                return 'never';
            }

            public function isComplete(): bool
            {
                return false;
            }

            public function getLength(): ?int
            {
                return null;
            }

            public function close(): void
            {
                $this->closed++;
            }
        };
        $stream = new ResponseBodyStream(
            $source,
            '',
            new Request('GET', 'http://example.com/'),
            $this->loop,
            null,
        );

        try {
            $stream->read(10);
            self::fail('Expected NetworkException');
        } catch (NetworkException $error) {
            self::assertStringContainsString('idle', $error->getMessage());
        }

        self::assertSame(1, $source->closed);
    }

    #[Test]
    public function bodyReadTimeoutThrowsTimeoutException(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            $connection->write("HTTP/1.1 200 OK\r\nContent-Length: 100000\r\n\r\nabc", 2.0);
            delay(0.3);
            $connection->write('defghij', 2.0);
        });

        $client = $this->createClient(new HttpClientOptions(
            connectTimeout: 1.0,
            requestTimeout: 0.05,
        ));
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/slow-body'));
        self::assertSame('abc', $response->getBody()->read(3));

        $this->expectException(TimeoutException::class);
        $response->getBody()->read(5);
    }

    #[Test]
    public function redirectWithNonRewindableBodyThrowsRequestException(): void
    {
        $requests = 0;
        $server = $this->startRawServer(function (Connection $connection) use (&$requests): void {
            $request = $this->readStreamingRequest($connection);

            if ($request === null) {
                return;
            }

            $requests++;
            $connection->write(
                "HTTP/1.1 307 Temporary Redirect\r\nLocation: /next\r\nContent-Length: 0\r\n\r\n",
                2.0,
            );
        });

        $body = new StreamingTestBody(static function (): \Generator {
            yield 'streamed';
        });
        $client = $this->createClient();
        $request = new Request('POST', $this->serverUrl($server) . '/start', [], $body);

        try {
            $client->sendRequest($request);
            self::fail('Expected RequestException');
        } catch (RequestException $error) {
            self::assertStringContainsString('non-rewindable', $error->getMessage());
            self::assertSame($request, $error->getRequest());
        }

        self::assertSame(1, $requests);
    }

    #[Test]
    public function bufferedRequestBodyAllowsRedirectResend(): void
    {
        $bodies = [];
        $server = $this->startRawServer(function (Connection $connection) use (&$bodies): void {
            while (($request = $this->readStreamingRequest($connection)) !== null) {
                $bodies[] = $request['body'];

                if ($request['target'] === '/start') {
                    $connection->write(
                        "HTTP/1.1 307 Temporary Redirect\r\nLocation: /next\r\nContent-Length: 0\r\n\r\n",
                        2.0,
                    );
                } else {
                    $response = 'done:' . $request['body'];
                    $connection->write(
                        "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($response) . "\r\n\r\n" . $response,
                        2.0,
                    );
                }
            }
        });

        $body = new StreamingTestBody(static function (): \Generator {
            yield 'hello';
            yield ' world';
        });
        $client = $this->createClient(new HttpClientOptions(bufferRequestBodies: true));
        $response = $client->sendRequest(new Request('POST', $this->serverUrl($server) . '/start', [], $body));

        self::assertSame('done:hello world', (string) $response->getBody());
        self::assertSame(['hello world', 'hello world'], $bodies);
    }

    #[Test]
    public function streamsRequestBodyInsideCoroutine(): void
    {
        $received = '';
        $server = $this->startRawServer(function (Connection $connection) use (&$received): void {
            $request = $this->readStreamingRequest($connection);

            if ($request === null) {
                return;
            }

            $received = $request['body'];
            $connection->write("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok", 2.0);
        });

        $client = $this->createClient();
        $url = $this->serverUrl($server) . '/coroutine-stream';
        $body = new StreamingTestBody(static function (): \Generator {
            for ($i = 0; $i < 10; $i++) {
                yield str_repeat('z', 1000);
            }
        });

        $responseBody = $this->inCoroutine(function () use ($client, $url, $body): string {
            $response = $client->sendRequest(new Request('POST', $url, [], $body));

            return (string) $response->getBody();
        });

        self::assertSame('ok', $responseBody);
        self::assertSame(str_repeat('z', 10_000), $received);
    }

    /**
     * @return array{method: string, target: string, headers: array<string, list<string>>, body: string}|null
     */
    private function readStreamingRequest(Connection $connection, float $timeout = 2.0): ?array
    {
        $requestLine = $connection->readLine(8192, $timeout);

        if ($requestLine === null) {
            return null;
        }

        $requestLine = rtrim($requestLine, "\r\n");

        if ($requestLine === '') {
            return null;
        }

        $parts = explode(' ', $requestLine, 3);
        $headers = [];

        while (true) {
            $line = $connection->readLine(8192, $timeout);

            if ($line === null) {
                return null;
            }

            $line = rtrim($line, "\r\n");

            if ($line === '') {
                break;
            }

            $colon = strpos($line, ':');

            if ($colon === false) {
                continue;
            }

            $headers[strtolower(substr($line, 0, $colon))][] = trim(substr($line, $colon + 1));
        }

        $body = '';

        if (strtolower($headers['transfer-encoding'][0] ?? '') === 'chunked') {
            while (true) {
                $line = $connection->readLine(8192, $timeout);

                if ($line === null) {
                    return null;
                }

                $line = trim($line);
                $semicolon = strpos($line, ';');
                $sizePart = trim($semicolon === false ? $line : substr($line, 0, $semicolon));

                if ($sizePart === '' || !ctype_xdigit($sizePart)) {
                    return null;
                }

                $size = (int) hexdec($sizePart);

                if ($size === 0) {
                    $connection->readLine(8192, $timeout);

                    break;
                }

                $body .= $connection->readExactly($size, $timeout);
                $connection->readExactly(2, $timeout);
            }
        } else {
            $length = (int) ($headers['content-length'][0] ?? 0);

            if ($length > 0) {
                $body = $connection->readExactly($length, $timeout);
            }
        }

        return [
            'method' => $parts[0],
            'target' => $parts[1],
            'headers' => $headers,
            'body' => $body,
        ];
    }
}
