<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Coroutine\Future;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Internal\Http2Connection;
use Renesans\Http\Internal\Http2RequestBuilder;
use Renesans\Http\Internal\HttpException;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\Stream;
use Renesans\Http\Tests\Support\FakeLogger;
use Renesans\Http\Tests\Support\Http2TestClient;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Exception\HeaderException;
use Renesans\Http2\FrameType;
use Renesans\Http2\RstStream;
use Renesans\Http2\Server\RequestHead;
use Renesans\Server\Connection;
use Renesans\Server\ServerOptions;
use RuntimeException;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/HttpTestCase.php';
require_once __DIR__ . '/Support/Http2Response.php';
require_once __DIR__ . '/Support/Http2TestClient.php';
require_once __DIR__ . '/Support/FakeLogger.php';

final class Http2HardeningTest extends HttpTestCase
{
    /**
     * @return array{Connection, resource}
     */
    private function createConnectionPair(): array
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);

        if ($pair === false) {
            $this->fail('Unable to create socket pair');
        }

        $connection = new Connection(
            1,
            $pair[0],
            '127.0.0.1:1234',
            '127.0.0.1:5678',
            new ServerOptions(),
            $this->loop,
        );

        return [$connection, $pair[1]];
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function buildRequest(string $method, array $headers, string $body = '', ?int $maxBodyBytes = null): ServerRequestInterface
    {
        [$connection, $peer] = $this->createConnectionPair();

        try {
            $head = new RequestHead(
                $method,
                'http',
                'example.test',
                '/resource',
                $headers,
                null,
                true,
            );

            return Http2RequestBuilder::build(
                $head,
                new Stream($body),
                $connection,
                \microtime(true),
                ['127.0.0.1', 1234],
                ['127.0.0.1', 5678],
                $maxBodyBytes,
            );
        } finally {
            $connection->close();

            if (\is_resource($peer)) {
                \fclose($peer);
            }
        }
    }

    /**
     * @return iterable<string, array{list<array{0: string, 1: string}>}>
     */
    public static function forbiddenHeadersProvider(): iterable
    {
        yield 'connection' => [[['connection', 'close']]];
        yield 'keep-alive' => [[['keep-alive', 'timeout=5']]];
        yield 'proxy-connection' => [[['proxy-connection', 'keep-alive']]];
        yield 'transfer-encoding' => [[['transfer-encoding', 'chunked']]];
        yield 'upgrade' => [[['upgrade', 'websocket']]];
        yield 'te not trailers' => [[['te', 'gzip']]];
        yield 'uppercase name' => [[['X-Bad', 'value']]];
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    #[Test]
    #[DataProvider('forbiddenHeadersProvider')]
    public function requestBuilderRejectsForbiddenConnectionHeaders(array $headers): void
    {
        try {
            $this->buildRequest('POST', $headers, '');
            $this->fail('Expected HeaderException');
        } catch (HeaderException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function requestBuilderAcceptsTeTrailers(): void
    {
        $request = $this->buildRequest('GET', [['te', 'trailers']]);

        $this->assertSame(['trailers'], $request->getHeader('te'));
    }

    /**
     * @return iterable<string, array{list<array{0: string, 1: string}>}>
     */
    public static function invalidContentLengthProvider(): iterable
    {
        yield 'non-numeric' => [[['content-length', 'abc']]];
        yield 'negative' => [[['content-length', '-1']]];
        yield 'conflicting' => [[['content-length', '5'], ['content-length', '6']]];
        yield 'overflow' => [[['content-length', '999999999999999999999999']]];
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    #[Test]
    #[DataProvider('invalidContentLengthProvider')]
    public function requestBuilderRejectsInvalidContentLength(array $headers): void
    {
        try {
            $this->buildRequest('POST', $headers, '');
            $this->fail('Expected HeaderException');
        } catch (HeaderException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function requestBuilderAcceptsMatchingContentLengthAndEquivalentValues(): void
    {
        $request = $this->buildRequest('POST', [
            ['content-length', '0005'],
            ['content-length', '5'],
        ], 'hello');

        $this->assertSame('hello', $request->getBody()->getContents());
    }

    #[Test]
    public function requestBuilderRejectsContentLengthAboveBodyLimit(): void
    {
        try {
            $this->buildRequest('POST', [['content-length', '5']], 'hello', 4);
            $this->fail('Expected HttpException');
        } catch (HttpException $error) {
            $this->assertSame(413, $error->getStatusCode());
        }
    }

    #[Test]
    public function requestBuilderRejectsContentLengthBodyMismatch(): void
    {
        try {
            $this->buildRequest('POST', [['content-length', '5']], 'abc');
            $this->fail('Expected HttpException');
        } catch (HttpException $error) {
            $this->assertSame(400, $error->getStatusCode());
            $this->assertSame('Content-Length mismatch', $error->getMessage());
        }
    }

    private function connectHttp2(HttpServer $server): Http2TestClient
    {
        return new Http2TestClient(
            $this->connect($server->getAddress()),
            $server->getHost() . ':' . $server->getPort(),
        );
    }

    private function readResetCode(Http2TestClient $client, int $streamId): int
    {
        while (true) {
            $frame = $client->readFrame();

            if ($frame->is(FrameType::RST_STREAM) && $frame->streamId === $streamId) {
                return RstStream::decode($frame);
            }
        }
    }

    #[Test]
    public function connectionRejectsConnectionSpecificAndTeHeaders(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectHttp2($server);
            $client->open();
            $authority = $server->getHost() . ':' . $server->getPort();

            $invalidHeaders = [
                ['connection', 'close'],
                ['transfer-encoding', 'chunked'],
                ['te', 'gzip'],
            ];

            foreach ($invalidHeaders as [$name, $value]) {
                $streamId = $client->nextStreamId();
                $client->sendHeaders($streamId, [
                    [':method', 'POST'],
                    [':scheme', 'http'],
                    [':authority', $authority],
                    [':path', '/'],
                    [$name, $value],
                ], false);
                $this->assertSame(ErrorCode::PROTOCOL_ERROR->value, $this->readResetCode($client, $streamId));
            }

            $validId = $client->nextStreamId();
            $client->sendHeaders($validId, [
                [':method', 'GET'],
                [':scheme', 'http'],
                [':authority', $authority],
                [':path', '/'],
                ['te', 'trailers'],
            ], true);
            $response = $client->readResponse($validId);
            $this->assertSame(200, $response->status);
        });
    }

    #[Test]
    public function connectionRejectsInvalidContentLengthHeadersAndBodyMismatch(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            return new Response(200, [], (string) $request->getBody());
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectHttp2($server);
            $client->open();
            $authority = $server->getHost() . ':' . $server->getPort();

            $invalidCases = [
                [[['content-length', 'abc']], ''],
                [[['content-length', '-1']], ''],
                [[['content-length', '5'], ['content-length', '6']], ''],
                [[['content-length', '5']], 'abc'],
                [[['content-length', '2']], 'testing'],
            ];

            foreach ($invalidCases as [$headers, $body]) {
                $streamId = $client->nextStreamId();
                $pairs = [
                    [':method', 'POST'],
                    [':scheme', 'http'],
                    [':authority', $authority],
                    [':path', '/'],
                ];

                foreach ($headers as $header) {
                    $pairs[] = $header;
                }

                $client->sendHeaders($streamId, $pairs, $body === '');
                if ($body !== '') {
                    $client->sendData($streamId, $body, true);
                }

                $this->assertSame(ErrorCode::PROTOCOL_ERROR->value, $this->readResetCode($client, $streamId));
            }
        });
    }

    #[Test]
    public function connectionRejectsContentLengthAboveLimitWith413(): void
    {
        $server = $this->startHttpServer(new HttpServerOptions(maxBodyBytes: 4));
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectHttp2($server);
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendRequest($streamId, 'POST', '/', ['content-length' => '5']);
            $response = $client->readResponse($streamId);
            $this->assertSame(413, $response->status);
        });
    }

    #[Test]
    public function connectionLogsHandlerFailuresAndIgnoresMissingLogger(): void
    {
        $logger = new FakeLogger();
        $this->runFailingConnection($logger);

        $this->assertNotEmpty($logger->records);
        $entry = $logger->records[0];
        $this->assertSame('error', $entry['level']);
        $this->assertSame('HTTP/2 request handler failed', $entry['message']);
        $this->assertArrayHasKey('exception', $entry['context']);
        $error = $entry['context']['exception'] ?? null;
        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertSame('handler exploded', $error->getMessage());
        $this->assertSame(1, $entry['context']['stream_id'] ?? null);

        $this->runFailingConnection(null);
    }

    private function runFailingConnection(?FakeLogger $logger): void
    {
        [$connection, $peer] = $this->createConnectionPair();
        $clientStream = new TestHttpClient($peer);
        $client = new Http2TestClient($clientStream, 'example.test');
        $http2 = new Http2Connection(
            $connection,
            new HttpServerOptions(),
            static function (ServerRequestInterface $request): ResponseInterface {
                throw new RuntimeException('handler exploded');
            },
            logger: $logger,
        );

        try {
            $this->inCoroutine(function () use ($http2, $client): void {
                /** @var Future<mixed> $running */
                $running = async(static function () use ($http2): void {
                    $http2->run('', false);
                });
                $client->open(false);
                $streamId = $client->nextStreamId();
                $client->sendRequest($streamId, 'GET', '/');
                $response = $client->readResponse($streamId);
                $this->assertSame(500, $response->status);
                $client->getTransport()->close();
                $running->await();
            });
        } finally {
            $connection->close();
            $clientStream->close();
        }
    }
}
