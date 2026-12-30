<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Events\RequestHandled;
use Renesans\Http\Events\RequestReceived;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;
use Renesans\Http\Tests\Support\ForeignResponse;
use Renesans\Http\Tests\Support\Http2TestClient;
use Renesans\Http2\ConnectionPreface;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameType;
use Renesans\Http2\GoAway;
use Renesans\Http2\Ping;
use Renesans\Http2\RstStream;
use Renesans\Http2\Settings;
use Renesans\Http2\WindowUpdate;

use function Renesans\Coroutine\delay;

require_once __DIR__ . '/HttpTestCase.php';
require_once __DIR__ . '/Support/Http2Response.php';
require_once __DIR__ . '/Support/Http2TestClient.php';
require_once __DIR__ . '/Support/ForeignResponse.php';

final class Http2ServerTest extends HttpTestCase
{
    private function createEchoServer(?HttpServerOptions $options = null): HttpServer
    {
        $server = $this->startHttpServer($options);
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $payload = [
                'method' => $request->getMethod(),
                'path' => $request->getUri()->getPath(),
                'query' => $request->getUri()->getQuery(),
                'protocol' => $request->getProtocolVersion(),
                'headers' => $request->getHeaders(),
                'body' => (string) $request->getBody(),
                'serverProtocol' => $request->getServerParams()['SERVER_PROTOCOL'] ?? null,
                'parsedBody' => $request->getParsedBody(),
                'cookies' => $request->getCookieParams(),
            ];

            return new Response(
                200,
                ['Content-Type' => 'application/json'],
                \json_encode($payload, \JSON_THROW_ON_ERROR),
            );
        });

        return $server;
    }

    private function connectClient(HttpServer $server): Http2TestClient
    {
        $transport = $this->connect($server->getAddress());

        return new Http2TestClient($transport, $server->getHost() . ':' . $server->getPort());
    }

    private function readSkippingSettings(Http2TestClient $client): Frame
    {
        while (true) {
            $frame = $client->readFrame();

            if ($frame->is(FrameType::SETTINGS)) {
                if (!$frame->hasFlag(Flags::ACK)) {
                    $client->sendFrame(Frame::settings('', true));
                }

                continue;
            }

            return $frame;
        }
    }

    private function readUntilType(Http2TestClient $client, FrameType $type, ?int $streamId = null): Frame
    {
        while (true) {
            $frame = $this->readSkippingSettings($client);

            if ($frame->is($type) && ($streamId === null || $frame->streamId === $streamId)) {
                return $frame;
            }
        }
    }

    #[Test]
    public function priorKnowledgeGetReturnsPsrResponseWithVersion2(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendRequest($streamId, 'GET', '/hello?x=1', ['x-test' => 'one']);
            $response = $client->readResponse($streamId);

            $this->assertSame(200, $response->status);
            $this->assertNotEmpty($response->getHeader('content-length'));
            $this->assertNotEmpty($response->getHeader('date'));
            $payload = \json_decode($response->body, true, 512, \JSON_THROW_ON_ERROR);
            $this->assertSame('GET', $payload['method']);
            $this->assertSame('/hello', $payload['path']);
            $this->assertSame('x=1', $payload['query']);
            $this->assertSame('2.0', $payload['protocol']);
            $this->assertSame('HTTP/2.0', $payload['serverProtocol']);
            $this->assertSame(['one'], $payload['headers']['x-test']);
        });
    }

    #[Test]
    public function http2CanBeDisabled(): void
    {
        $server = $this->startHttpServer(new HttpServerOptions(http2Enabled: false));
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'http1'));

        $this->inCoroutine(function () use ($server): void {
            $transport = $this->connect($server->getAddress());
            $transport->write(ConnectionPreface::BYTES);
            $response = $transport->readResponse();
            $this->assertSame(505, $response->status);
        });
    }

    #[Test]
    public function h2cUpgradeSwitchesProtocolAndServesStreamOne(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $authority = $server->getHost() . ':' . $server->getPort();
            $settingsPayload = (new Settings(initialWindowSize: 1048576))->toFrame()->payload;
            $encodedSettings = \rtrim(\strtr(\base64_encode($settingsPayload), '+/', '-_'), '=');
            $transport = $this->connect($server->getAddress());
            $transport->write(
                "GET /upgrade?x=1 HTTP/1.1\r\n"
                . "Host: $authority\r\n"
                . "Connection: Upgrade, HTTP2-Settings\r\n"
                . "Upgrade: h2c\r\n"
                . "HTTP2-Settings: $encodedSettings\r\n\r\n"
                . ConnectionPreface::BYTES
                . FrameCodec::encode(Frame::settings('')),
            );
            $switching = $transport->readResponse();
            $this->assertSame(101, $switching->status);
            $this->assertSame('Switching Protocols', $switching->reason);
            $this->assertSame('h2c', \strtolower((string) $switching->getHeader('Upgrade')));
            $this->assertSame('upgrade', \strtolower((string) $switching->getHeader('Connection')));

            $client = new Http2TestClient($transport, $authority);
            $client->open(false);
            $response = $client->readResponse(1);
            $this->assertSame(200, $response->status);
            $payload = \json_decode($response->body, true, 512, \JSON_THROW_ON_ERROR);
            $this->assertSame('/upgrade', $payload['path']);
            $this->assertSame('x=1', $payload['query']);
            $this->assertSame('2.0', $payload['protocol']);
            $this->assertSame('HTTP/2.0', $payload['serverProtocol']);
        });
    }

    #[Test]
    public function h2cUpgradeWithoutSettingsIsRejected(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $transport = $this->connect($server->getAddress());
            $authority = $server->getHost() . ':' . $server->getPort();
            $transport->write(
                "GET /upgrade HTTP/1.1\r\n"
                . "Host: $authority\r\n"
                . "Connection: Upgrade\r\n"
                . "Upgrade: h2c\r\n\r\n",
            );
            $response = $transport->readResponse();
            $this->assertSame(400, $response->status);
        });
    }

    #[Test]
    public function postBodyFormHeadAndLargeResponseWork(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();

            $postId = $client->nextStreamId();
            $client->sendRequest($postId, 'POST', '/echo', [
                'content-type' => 'application/x-www-form-urlencoded',
                'cookie' => 'a=b; c=hello%20world',
            ], 'name=John+Doe');
            $post = $client->readResponse($postId);
            $payload = \json_decode($post->body, true, 512, \JSON_THROW_ON_ERROR);
            $this->assertSame('POST', $payload['method']);
            $this->assertSame('name=John+Doe', $payload['body']);
            $this->assertSame('John Doe', $payload['parsedBody']['name']);
            $this->assertSame(['a' => 'b', 'c' => 'hello world'], $payload['cookies']);

            $headId = $client->nextStreamId();
            $client->sendRequest($headId, 'HEAD', '/echo');
            $head = $client->readResponse($headId);
            $this->assertSame(200, $head->status);
            $this->assertSame('', $head->body);
        });

        $largeServer = $this->startHttpServer();
        $largeBody = \str_repeat('0123456789abcdef', 12000);
        $largeServer->setHandler(static fn (): ResponseInterface => new Response(200, ['Content-Type' => 'text/plain'], $largeBody));

        $this->inCoroutine(function () use ($largeServer, $largeBody): void {
            $client = $this->connectClient($largeServer);
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendRequest($streamId, 'GET', '/large');
            $response = $client->readResponse($streamId);
            $this->assertSame(200, $response->status);
            $this->assertSame(\strlen($largeBody), \strlen($response->body));
            $this->assertSame($largeBody, $response->body);
        });
    }

    #[Test]
    public function multipleStreamsAreMultiplexed(): void
    {
        $server = $this->startHttpServer();
        $log = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$log): ResponseInterface {
            $path = $request->getUri()->getPath();
            $log[] = $path . ':start';

            if ($path === '/slow') {
                delay(0.05);
            }

            $log[] = $path . ':end';

            return new Response(200, [], 'body:' . $path);
        });

        $this->inCoroutine(function () use ($server, &$log): void {
            $client = $this->connectClient($server);
            $client->open();
            $slowId = $client->nextStreamId();
            $fastId = $client->nextStreamId();
            $client->sendRequest($slowId, 'GET', '/slow');
            $client->sendRequest($fastId, 'GET', '/fast');
            $responses = $client->readResponses([$slowId, $fastId]);
            $this->assertSame('body:/slow', $responses[$slowId]->body);
            $this->assertSame('body:/fast', $responses[$fastId]->body);
            $this->assertSame(['/slow:start', '/fast:start', '/fast:end', '/slow:end'], $log);
        });
    }

    #[Test]
    public function streamingRequestBodyReceivesChunksBeforeEnd(): void
    {
        $server = $this->startHttpServer();
        $log = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$log): ResponseInterface {
            $body = $request->getBody();
            $chunks = [];

            while (true) {
                $chunk = $body->read(8192);

                if ($chunk === '') {
                    break;
                }

                $chunks[] = $chunk;
                $log[] = $chunk;
            }

            return new Response(200, [], \implode('|', $chunks));
        });

        $this->inCoroutine(function () use ($server, &$log): void {
            $client = $this->connectClient($server);
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendHeaders($streamId, [
                [':method', 'POST'],
                [':scheme', 'http'],
                [':authority', $server->getHost() . ':' . $server->getPort()],
                [':path', '/stream'],
            ], false);
            $client->sendData($streamId, 'first', false);
            delay(0.1);
            $this->assertSame(['first'], $log);
            $client->sendData($streamId, 'second', true);
            $response = $client->readResponse($streamId);
            $this->assertSame(200, $response->status);
            $this->assertSame('first|second', $response->body);
            $this->assertSame(['first', 'second'], $log);
        });
    }

    #[Test]
    public function serverSendsWindowUpdatesForIncomingData(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            return new Response(200, [], (string) $request->getBody());
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendHeaders($streamId, [
                [':method', 'POST'],
                [':scheme', 'http'],
                [':authority', $server->getHost() . ':' . $server->getPort()],
                [':path', '/upload'],
            ], false);
            $payload = \str_repeat('a', 100);
            $client->sendData($streamId, $payload, false);
            $updates = [];

            while (\count($updates) < 2) {
                $frame = $this->readSkippingSettings($client);

                if ($frame->is(FrameType::WINDOW_UPDATE)) {
                    $decoded = WindowUpdate::decode($frame);
                    $updates[$decoded['streamId']] = $decoded['increment'];
                }
            }

            $this->assertSame(100, $updates[0]);
            $this->assertSame(100, $updates[$streamId]);
            $client->sendData($streamId, '', true);
            $response = $client->readResponse($streamId);
            $this->assertSame($payload, $response->body);
        });
    }

    #[Test]
    public function outboundFlowControlWaitsForWindowUpdates(): void
    {
        $server = $this->startHttpServer();
        $body = \str_repeat('z', 64);
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], $body));

        $this->inCoroutine(function () use ($server, $body): void {
            $client = $this->connectClient($server);
            $client->open(true, (new Settings(initialWindowSize: 16))->toFrame());
            $streamId = $client->nextStreamId();
            $client->sendRequest($streamId, 'GET', '/window');

            $headersFrame = $this->readUntilType($client, FrameType::HEADERS, $streamId);
            $pairs = $client->decodeHeaderBlock($headersFrame->payload);
            $this->assertContains([':status', '200'], $pairs);

            $firstData = $this->readUntilType($client, FrameType::DATA, $streamId);
            $this->assertSame(16, \strlen($firstData->payload));
            $this->assertFalse($firstData->hasFlag(Flags::END_STREAM));
            $received = $firstData->payload;

            $client->sendWindowUpdate(0, 48);
            $client->sendWindowUpdate($streamId, 48);

            while (true) {
                $frame = $this->readSkippingSettings($client);

                if (!$frame->is(FrameType::DATA) || $frame->streamId !== $streamId) {
                    continue;
                }

                $received .= $frame->payload;

                if ($frame->hasFlag(Flags::END_STREAM)) {
                    break;
                }
            }

            $this->assertSame($body, $received);
        });
    }

    #[Test]
    public function settingsPingAndClientGoAwayAreHandled(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();
            $settings = new Settings(maxFrameSize: 32768);
            $client->sendFrame($settings->toFrame());

            while (true) {
                $ack = $client->readFrame();

                if ($ack->is(FrameType::SETTINGS) && $ack->hasFlag(Flags::ACK)) {
                    break;
                }
            }

            $this->assertTrue($ack->hasFlag(Flags::ACK));
            $this->assertSame('', $ack->payload);

            $opaque = '12345678';
            $client->sendFrame(Ping::encode($opaque));
            $pong = $this->readUntilType($client, FrameType::PING);
            $this->assertTrue($pong->hasFlag(Flags::ACK));
            $this->assertSame($opaque, $pong->payload);

            $client->sendFrame(GoAway::encode(0, ErrorCode::NO_ERROR));
            $this->assertSame('', $client->getTransport()->readUntilEof());
            $this->waitFor(static fn (): bool => $server->getConnectionCount() === 0);
        });
    }

    #[Test]
    public function protocolErrorSendsGoAway(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();
            $client->sendFrame(Frame::data(0, 'bad'));
            $goAwayFrame = $this->readUntilType($client, FrameType::GOAWAY);
            $decoded = GoAway::decode($goAwayFrame);
            $this->assertSame(ErrorCode::PROTOCOL_ERROR->value, $decoded['errorCode']);
            $this->assertSame('', $client->getTransport()->readUntilEof());
        });
    }

    #[Test]
    public function invalidHeadersAndLimitsAreRejected(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();
            $authority = $server->getHost() . ':' . $server->getPort();

            $stream1 = $client->nextStreamId();
            $client->sendHeaders($stream1, [
                [':method', 'GET'],
                [':scheme', 'http'],
                [':authority', $authority],
                [':path', '/'],
                ['X-Bad', 'value'],
            ]);
            $rst = $this->readUntilType($client, FrameType::RST_STREAM, $stream1);
            $this->assertSame(ErrorCode::PROTOCOL_ERROR->value, RstStream::decode($rst));

            $stream3 = $client->nextStreamId();
            $client->sendHeaders($stream3, [
                [':method', 'GET'],
                [':scheme', 'http'],
                [':authority', $authority],
                [':path', '/'],
                ['connection', 'close'],
            ]);
            $rst = $this->readUntilType($client, FrameType::RST_STREAM, $stream3);
            $this->assertSame(ErrorCode::PROTOCOL_ERROR->value, RstStream::decode($rst));
        });

        $limitServer = $this->createEchoServer(new HttpServerOptions(maxBodyBytes: 5));
        $this->inCoroutine(function () use ($limitServer): void {
            $client = $this->connectClient($limitServer);
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendHeaders($streamId, [
                [':method', 'POST'],
                [':scheme', 'http'],
                [':authority', $limitServer->getHost() . ':' . $limitServer->getPort()],
                [':path', '/big'],
            ], false);
            $client->sendData($streamId, '123456', true);
            $response = $client->readResponse($streamId);
            $this->assertSame(413, $response->status);
        });

        $headerLimitServer = $this->createEchoServer(new HttpServerOptions(maxHeaderCount: 5));
        $this->inCoroutine(function () use ($headerLimitServer): void {
            $client = $this->connectClient($headerLimitServer);
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendRequest($streamId, 'GET', '/', ['x-a' => '1', 'x-b' => '2']);
            $response = $client->readResponse($streamId);
            $this->assertSame(431, $response->status);
        });
    }

    #[Test]
    public function hardHeaderCountLimitAndMalformedHpackCloseConnectionWithExpectedCodes(): void
    {
        $server = $this->createEchoServer();
        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendFrame(new Frame(
                FrameType::HEADERS->value,
                Flags::END_HEADERS | Flags::END_STREAM,
                $streamId,
                \str_repeat("\x82", 1025),
            ));
            $goAway = $this->readUntilType($client, FrameType::GOAWAY);
            $this->assertSame(ErrorCode::ENHANCE_YOUR_CALM->value, GoAway::decode($goAway)['errorCode']);
        });

        $server = $this->createEchoServer();
        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendFrame(new Frame(
                FrameType::HEADERS->value,
                Flags::END_HEADERS | Flags::END_STREAM,
                $streamId,
                "\x40",
            ));
            $goAway = $this->readUntilType($client, FrameType::GOAWAY);
            $this->assertSame(ErrorCode::COMPRESSION_ERROR->value, GoAway::decode($goAway)['errorCode']);
        });

        $limited = $this->createEchoServer(new HttpServerOptions(maxHeaderBytes: 128));
        $this->inCoroutine(function () use ($limited): void {
            $client = $this->connectClient($limited);
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendFrame(new Frame(
                FrameType::HEADERS->value,
                Flags::END_HEADERS | Flags::END_STREAM,
                $streamId,
                "\x82\x86\x84\x41\x01a",
            ));
            $response = $client->readResponse($streamId);
            $this->assertSame(431, $response->status);
        });
    }

    #[Test]
    public function concurrentStreamLimitRefusesExtraStreams(): void
    {
        $server = $this->startHttpServer(new HttpServerOptions(http2MaxConcurrentStreams: 1));
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();
            $first = $client->nextStreamId();
            $second = $client->nextStreamId();
            $client->sendRequest($first, 'GET', '/one');
            $client->sendRequest($second, 'GET', '/two');
            $response = $client->readResponse($first);
            $this->assertSame(200, $response->status);
            $this->assertSame(ErrorCode::REFUSED_STREAM->value, $client->getResetCode($second));
        });
    }

    #[Test]
    public function middlewareAndErrorHandlerRunForHttp2Requests(): void
    {
        $server = $this->startHttpServer();
        $captured = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$captured): ResponseInterface {
            $captured['version'] = $request->getProtocolVersion();

            if ($request->getUri()->getPath() === '/boom') {
                throw new \RuntimeException('handler failed');
            }

            return new Response(200, [], 'ok');
        });
        $server->use(static function (ServerRequestInterface $request, \Psr\Http\Server\RequestHandlerInterface $next): ResponseInterface {
            return $next->handle($request)->withHeader('X-Middleware', 'yes');
        });
        $server->setErrorHandler(static fn (\Throwable $error, ?ServerRequestInterface $request): ResponseInterface => new Response(
            503,
            ['X-Error' => 'yes'],
            'error:' . ($request?->getUri()->getPath() ?? ''),
        ));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();
            $okId = $client->nextStreamId();
            $client->sendRequest($okId, 'GET', '/ok');
            $ok = $client->readResponse($okId);
            $this->assertSame(200, $ok->status);
            $this->assertSame('ok', $ok->body);
            $this->assertSame('yes', $ok->getHeader('x-middleware'));
            $errorId = $client->nextStreamId();
            $client->sendRequest($errorId, 'GET', '/boom');
            $error = $client->readResponse($errorId);
            $this->assertSame(503, $error->status);
            $this->assertSame('error:/boom', $error->body);
            $this->assertSame('yes', $error->getHeader('x-error'));
            $this->assertSame('yes', $error->getHeader('x-middleware'));
            $this->assertFalse($error->hasHeader('x-reneans-error-response'));
        });

        $this->assertSame('2.0', $captured['version']);
    }

    #[Test]
    public function largeHeaderBlockSplitAcrossContinuationFramesIsAccepted(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();
            $streamId = $client->nextStreamId();
            $bigValue = \base64_encode(\random_bytes(15000));
            $client->sendRequest($streamId, 'GET', '/', ['x-big' => $bigValue]);
            $response = $client->readResponse($streamId);
            $this->assertSame(200, $response->status);
            $this->assertSame('ok', $response->body);
        });
    }

    #[Test]
    public function streamingResponseSendsFirstDataFrameBeforeGeneratorCompletes(): void
    {
        $server = $this->startHttpServer();
        $events = [];
        $server->setHandler(static function () use (&$events): ResponseInterface {
            return new Response(200, [], new \Renesans\Http\StreamingBody(static function () use (&$events): \Generator {
                $events[] = 'first';
                yield 'first';
                delay(0.1);
                $events[] = 'second';
                yield 'second';
            }));
        });

        $this->inCoroutine(function () use ($server, &$events): void {
            $client = $this->connectClient($server);
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendRequest($streamId, 'GET', '/stream');
            $headersFrame = $this->readUntilType($client, FrameType::HEADERS, $streamId);
            $this->assertTrue($headersFrame->hasFlag(Flags::END_HEADERS));
            $firstData = $this->readUntilType($client, FrameType::DATA, $streamId);
            $this->assertSame('first', $firstData->payload);
            $this->assertFalse($firstData->hasFlag(Flags::END_STREAM));
            $this->assertSame(['first'], $events);
            $secondData = $this->readUntilType($client, FrameType::DATA, $streamId);
            $this->assertSame('second', $secondData->payload);
            $endData = $this->readUntilType($client, FrameType::DATA, $streamId);
            $this->assertSame('', $endData->payload);
            $this->assertTrue($endData->hasFlag(Flags::END_STREAM));
            $this->assertSame(['first', 'second'], $events);
        });
    }

    #[Test]
    public function streamingResponseUsesMultipleDataFramesAndHandlesErrors(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $path = $request->getUri()->getPath();

            if ($path === '/stream') {
                $chunks = [];

                for ($index = 0; $index < 20; $index++) {
                    $chunks[] = \str_repeat((string) ($index % 10), 1024);
                }

                $generator = static function () use ($chunks): \Generator {
                    yield from $chunks;
                };

                return new Response(200, ['Content-Type' => 'text/plain'], new \Renesans\Http\StreamingBody($generator));
            }

            return new Response(200, [], new \Renesans\Http\StreamingBody(static function (): \Generator {
                yield 'partial';

                throw new \RuntimeException('stream failed');
            }));
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendRequest($streamId, 'GET', '/stream');
            $response = $client->readResponse($streamId);
            $expected = '';

            for ($index = 0; $index < 20; $index++) {
                $expected .= \str_repeat((string) ($index % 10), 1024);
            }

            $this->assertSame(200, $response->status);
            $this->assertSame($expected, $response->body);

            $errorId = $client->nextStreamId();
            $client->sendRequest($errorId, 'GET', '/error');
            $reset = $this->readUntilType($client, FrameType::RST_STREAM, $errorId);
            $this->assertSame(ErrorCode::INTERNAL_ERROR->value, RstStream::decode($reset));
        });
    }

    #[Test]
    public function schemeMismatchWithCleartextConnectionIsRejected(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendHeaders($streamId, [
                [':method', 'GET'],
                [':scheme', 'https'],
                [':authority', $server->getHost() . ':' . $server->getPort()],
                [':path', '/'],
            ], true);
            $rst = $this->readUntilType($client, FrameType::RST_STREAM, $streamId);
            $this->assertSame(ErrorCode::PROTOCOL_ERROR->value, RstStream::decode($rst));

            $validId = $client->nextStreamId();
            $client->sendRequest($validId, 'GET', '/ok');
            $response = $client->readResponse($validId);
            $this->assertSame(200, $response->status);
        });
    }

    #[Test]
    public function tooManyContinuationFramesEndsConnection(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendFrame(new Frame(FrameType::HEADERS->value, 0, $streamId, ''));

            for ($index = 0; $index < 40; $index++) {
                $client->sendFrame(new Frame(FrameType::CONTINUATION->value, 0, $streamId, ''));
            }

            $goAway = $this->readUntilType($client, FrameType::GOAWAY);
            $this->assertSame(ErrorCode::ENHANCE_YOUR_CALM->value, GoAway::decode($goAway)['errorCode']);
        });
    }

    #[Test]
    public function responseContentLengthAndForeignHeadersAreNormalized(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            return match ($request->getUri()->getPath()) {
                '/mismatch' => new Response(200, ['Content-Length' => '999'], 'hello'),
                '/no-content' => new Response(204, ['Content-Length' => '5'], ''),
                '/foreign' => new ForeignResponse(200, [
                    'X-Good' => ['ok'],
                    'X-Bad' => ["bad\r\nInjected: yes"],
                    'Bad Name' => ['drop'],
                ], 'foreign-body'),
                default => new Response(200, [], 'ok'),
            };
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();

            $mismatchId = $client->nextStreamId();
            $client->sendRequest($mismatchId, 'GET', '/mismatch');
            $mismatch = $client->readResponse($mismatchId);
            $this->assertSame(200, $mismatch->status);
            $this->assertFalse($mismatch->hasHeader('content-length'));
            $this->assertSame('hello', $mismatch->body);

            $emptyId = $client->nextStreamId();
            $client->sendRequest($emptyId, 'GET', '/no-content');
            $empty = $client->readResponse($emptyId);
            $this->assertSame(204, $empty->status);
            $this->assertFalse($empty->hasHeader('content-length'));
            $this->assertSame('', $empty->body);

            $foreignId = $client->nextStreamId();
            $client->sendRequest($foreignId, 'GET', '/foreign');
            $foreign = $client->readResponse($foreignId);
            $this->assertSame(200, $foreign->status);
            $this->assertSame('ok', $foreign->getHeader('x-good'));
            $this->assertFalse($foreign->hasHeader('x-bad'));
            $this->assertFalse($foreign->hasHeader('injected'));
            $this->assertSame('foreign-body', $foreign->body);
        });
    }

    #[Test]
    public function trailersAreAcceptedAndValidatedPerStream(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['Content-Type' => 'text/plain'],
            (string) $request->getBody(),
        ));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();
            $authority = $server->getHost() . ':' . $server->getPort();

            $streamId = $client->nextStreamId();
            $client->sendHeaders($streamId, [
                [':method', 'POST'],
                [':scheme', 'http'],
                [':authority', $authority],
                [':path', '/'],
                ['content-type', 'text/plain'],
            ], false);
            $client->sendData($streamId, 'hello', false);
            $client->sendHeaders($streamId, [['x-trailer', 'ok']], true);
            $response = $client->readResponse($streamId);
            $this->assertSame(200, $response->status);
            $this->assertSame('hello', $response->body);

            $invalidId = $client->nextStreamId();
            $client->sendHeaders($invalidId, [
                [':method', 'POST'],
                [':scheme', 'http'],
                [':authority', $authority],
                [':path', '/'],
            ], false);
            $client->sendData($invalidId, 'x', false);
            $client->sendHeaders($invalidId, [['x-trailer', 'ok']], false);
            $reset = $this->readUntilType($client, FrameType::RST_STREAM, $invalidId);
            $this->assertSame(ErrorCode::PROTOCOL_ERROR->value, RstStream::decode($reset));
        });
    }

    #[Test]
    public function stalledRequestBodyTimesOutAndReleasesConcurrentStreamSlot(): void
    {
        $server = $this->startHttpServer(new HttpServerOptions(
            http2MaxConcurrentStreams: 1,
            requestBodyTimeout: 0.08,
        ));
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            if ($request->getMethod() === 'POST') {
                return new Response(200, ['Content-Type' => 'text/plain'], (string) $request->getBody());
            }

            return new Response(200, ['Content-Type' => 'text/plain'], 'ok');
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();
            $authority = $server->getHost() . ':' . $server->getPort();
            $streamId = $client->nextStreamId();
            $client->sendHeaders($streamId, [
                [':method', 'POST'],
                [':scheme', 'http'],
                [':authority', $authority],
                [':path', '/'],
                ['content-length', '10'],
            ], false);
            delay(0.02);
            $client->sendFrame(Ping::encode('keepaliv', false));
            $reset = $this->readUntilType($client, FrameType::RST_STREAM, $streamId);
            $this->assertSame(ErrorCode::CANCEL->value, RstStream::decode($reset));

            $nextId = $client->nextStreamId();
            $client->sendRequest($nextId, 'GET', '/ok');
            $next = $client->readResponse($nextId);
            $this->assertSame(200, $next->status);
            $this->assertSame('ok', $next->body);
        });
    }

    #[Test]
    public function rejectedStreamsRunMiddlewareEventsAndReleaseSlot(): void
    {
        $server = $this->startHttpServer(new HttpServerOptions(
            maxBodyBytes: 4,
            http2MaxConcurrentStreams: 1,
        ));
        $dispatcher = new class () implements EventDispatcherInterface {
            /** @var list<object> */
            public array $events = [];

            public function dispatch(object $event): object
            {
                if ($event instanceof RequestReceived || $event instanceof RequestHandled) {
                    $this->events[] = $event;
                }

                return $event;
            }
        };
        $server->setEventDispatcher($dispatcher);
        $server->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
            return $next->handle($request)->withHeader('X-Middleware', 'yes');
        });
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $this->inCoroutine(function () use ($server, $dispatcher): void {
            $client = $this->connectClient($server);
            $client->open();
            $authority = $server->getHost() . ':' . $server->getPort();
            $streamId = $client->nextStreamId();
            $client->sendHeaders($streamId, [
                [':method', 'POST'],
                [':scheme', 'http'],
                [':authority', $authority],
                [':path', '/'],
                ['content-length', '5'],
            ], false);
            $response = $client->readResponse($streamId);
            $this->assertSame(413, $response->status);
            $this->assertSame('application/problem+json', $response->getHeader('content-type'));
            $this->assertSame('yes', $response->getHeader('x-middleware'));

            $nextId = $client->nextStreamId();
            $client->sendRequest($nextId, 'GET', '/ok');
            $next = $client->readResponse($nextId);
            $this->assertSame(200, $next->status);
            $this->assertGreaterThanOrEqual(2, \count($dispatcher->events));
        });
    }

    #[Test]
    public function builderErrorsUseMiddlewareAndProblemDetails(): void
    {
        $server = $this->startHttpServer();
        $server->setProblemDetails(true);
        $handlerCalls = 0;
        $server->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
            return $next->handle($request)->withHeader('X-Middleware', 'yes');
        });
        $server->setHandler(static function () use (&$handlerCalls): ResponseInterface {
            $handlerCalls++;

            return new Response(200, [], 'ok');
        });

        $this->inCoroutine(function () use ($server, &$handlerCalls): void {
            $client = $this->connectClient($server);
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendRequest($streamId, 'POST', '/upload', [
                'content-type' => 'multipart/form-data; boundary=broken',
            ], "--broken\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\nvalue");
            $response = $client->readResponse($streamId);
            $this->assertSame(400, $response->status);
            $this->assertSame('application/problem+json', $response->getHeader('content-type'));
            $this->assertSame('yes', $response->getHeader('x-middleware'));
            $this->assertSame(0, $handlerCalls);
        });
    }

    #[Test]
    public function incompleteFrameTimesOutAndSendsGoAway(): void
    {
        $server = $this->startHttpServer(new HttpServerOptions(keepAliveTimeout: 0.05));
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();
            $client->getTransport()->write("\x00\x00\x10\x00\x00");
            $goAway = $this->readUntilType($client, FrameType::GOAWAY);
            $this->assertSame(ErrorCode::ENHANCE_YOUR_CALM->value, GoAway::decode($goAway)['errorCode']);
        });
    }

    #[Test]
    public function incompleteContinuationHeaderBlockTimesOutAndSendsGoAway(): void
    {
        $server = $this->startHttpServer(new HttpServerOptions(keepAliveTimeout: 0.05));
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendFrame(new Frame(FrameType::HEADERS->value, 0, $streamId, ''));
            $goAway = $this->readUntilType($client, FrameType::GOAWAY);
            $this->assertSame(ErrorCode::ENHANCE_YOUR_CALM->value, GoAway::decode($goAway)['errorCode']);
        });
    }
}
