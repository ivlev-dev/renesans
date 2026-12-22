<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use Renesans\Http\PushRequest;
use Renesans\Http\StreamingBody;
use Renesans\Http\Tests\Support\Http2TestClient;
use Renesans\Http\Tests\Support\TlsTestHelper;
use Renesans\Http2\ConnectionPreface;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameType;
use Renesans\Http2\GoAway;
use Renesans\Http2\Settings;
use Renesans\Server\ServerOptions;
use Renesans\Server\TlsOptions;

use function Renesans\Coroutine\delay;

require_once __DIR__ . '/HttpTestCase.php';
require_once __DIR__ . '/Support/Http2Response.php';
require_once __DIR__ . '/Support/Http2TestClient.php';
require_once __DIR__ . '/Support/TlsTestHelper.php';

final class TlsHttpServerTest extends HttpTestCase
{
    private TlsTestHelper $tls;

    /** @var list<TestHttpClient> */
    private array $tlsClients = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tls = new TlsTestHelper();
    }

    protected function tearDown(): void
    {
        foreach ($this->tlsClients as $client) {
            $client->close();
        }

        $this->tlsClients = [];
        parent::tearDown();
        $this->tls->cleanup();
    }

    /**
     * @param list<string> $alpnProtocols
     */
    private function startTlsServer(array $alpnProtocols = ['h2', 'http/1.1']): HttpServer
    {
        $cert = $this->tls->createCertificate();

        return $this->startHttpServer(
            null,
            '127.0.0.1:0',
            new ServerOptions(tls: new TlsOptions(
                localCert: $cert['cert'],
                localKey: $cert['key'],
                alpnProtocols: $alpnProtocols,
            )),
        );
    }

    private function connectTlsClient(HttpServer $server, string $alpnProtocols): TestHttpClient
    {
        $stream = TlsTestHelper::connectTls($server->getAddress(), $alpnProtocols);
        $client = new TestHttpClient($stream);
        $this->tlsClients[] = $client;

        return $client;
    }

    private function createEchoHandler(): callable
    {
        return static function (ServerRequestInterface $request): ResponseInterface {
            return new Response(
                200,
                ['Content-Type' => 'text/plain'],
                $request->getProtocolVersion() . ':' . $request->getMethod() . ':' . $request->getUri()->getPath()
                    . ':' . (string) $request->getBody(),
            );
        };
    }

    #[Test]
    public function alpnH2ClientReceivesHttp2Response(): void
    {
        $server = $this->startTlsServer();
        $server->setHandler($this->createEchoHandler());

        $this->inCoroutine(function () use ($server): void {
            $transport = $this->connectTlsClient($server, 'h2');
            $client = new Http2TestClient($transport, $server->getHost() . ':' . $server->getPort());
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendRequest($streamId, 'GET', '/tls', [], '', true, 'https');
            $response = $client->readResponse($streamId);

            $this->assertSame(200, $response->status);
            $this->assertSame('2.0:GET:/tls:', $response->body);
        });
    }

    #[Test]
    public function alpnHttp11ClientReceivesHttp11Response(): void
    {
        $server = $this->startTlsServer();
        $server->setHandler($this->createEchoHandler());

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectTlsClient($server, 'http/1.1');
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /plain HTTP/1.1\r\nHost: $host\r\nConnection: close\r\n\r\n");
            $response = $client->readResponse();

            $this->assertSame('HTTP/1.1', $response->protocolVersion);
            $this->assertSame(200, $response->status);
            $this->assertSame('1.1:GET:/plain:', $response->body);
        });
    }

    #[Test]
    public function tlsHttp11RequestUriAndServerParamsUseHttpsScheme(): void
    {
        $server = $this->startTlsServer(['http/1.1']);
        $captured = [];
        $host = '';
        $server->setHandler(static function (ServerRequestInterface $request) use (&$captured): ResponseInterface {
            $captured = [
                'scheme' => $request->getUri()->getScheme(),
                'uri' => (string) $request->getUri(),
                'https' => $request->getServerParams()['HTTPS'] ?? null,
            ];

            return new Response(200, ['Content-Type' => 'text/plain'], 'ok');
        });

        $this->inCoroutine(function () use ($server, &$host): void {
            $client = $this->connectTlsClient($server, 'http/1.1');
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /secure?x=1 HTTP/1.1\r\nHost: $host\r\nConnection: close\r\n\r\n");
            $response = $client->readResponse();
            $this->assertSame(200, $response->status);
        });

        $this->assertSame('https', $captured['scheme']);
        $this->assertStringStartsWith('https://', $captured['uri']);
        $this->assertStringEndsWith('/secure?x=1', $captured['uri']);
        $this->assertStringContainsString($host, $captured['uri']);
        $this->assertSame('on', $captured['https']);
    }

    #[Test]
    public function serverWithoutH2AlpnFallsBackToHttp11(): void
    {
        $server = $this->startTlsServer(['http/1.1']);
        $server->setHandler($this->createEchoHandler());

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectTlsClient($server, 'h2,http/1.1');
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /fallback HTTP/1.1\r\nHost: $host\r\nConnection: close\r\n\r\n");
            $response = $client->readResponse();

            $this->assertSame('HTTP/1.1', $response->protocolVersion);
            $this->assertSame(200, $response->status);
            $this->assertSame('1.1:GET:/fallback:', $response->body);
        });
    }

    #[Test]
    public function tlsWithoutAlpnUsesHttp11AndIgnoresCleartextH2(): void
    {
        $server = $this->startTlsServer([]);
        $server->setHandler($this->createEchoHandler());

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectTlsClient($server, '');
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /noalpn HTTP/1.1\r\nHost: $host\r\nConnection: close\r\n\r\n");
            $response = $client->readResponse();
            $this->assertSame('HTTP/1.1', $response->protocolVersion);
            $this->assertSame('1.1:GET:/noalpn:', $response->body);

            $prefaceClient = $this->connectTlsClient($server, '');
            $prefaceClient->write(ConnectionPreface::BYTES . FrameCodec::encode(Frame::settings('')));
            $prefaceResponse = $prefaceClient->readResponse();
            $this->assertSame(505, $prefaceResponse->status);
        });
    }

    #[Test]
    public function alpnH2WithInvalidPrefaceSendsGoAwayAndCloses(): void
    {
        $server = $this->startTlsServer();
        $server->setHandler($this->createEchoHandler());

        $this->inCoroutine(function () use ($server): void {
            $transport = $this->connectTlsClient($server, 'h2');
            $transport->write("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n");
            $headerBytes = $transport->readBytes(FrameCodec::HEADER_SIZE);
            $header = FrameCodec::decodeHeader($headerBytes);
            $payload = $header['length'] > 0 ? $transport->readBytes($header['length']) : '';
            $frame = new Frame($header['type'], $header['flags'], $header['streamId'], $payload);
            $this->assertTrue($frame->is(FrameType::GOAWAY));
            $goAway = GoAway::decode($frame);
            $this->assertSame(ErrorCode::PROTOCOL_ERROR->value, $goAway['errorCode']);
            $this->assertSame('', $transport->readUntilEof());
            $this->waitFor(static fn (): bool => $server->getConnectionCount() === 0);
        });
    }

    #[Test]
    public function streamingRequestAndResponseWorkOverHttp2Tls(): void
    {
        $server = $this->startTlsServer();
        $log = [];
        $events = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$log, &$events): ResponseInterface {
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

            $stream = new StreamingBody(static function () use ($chunks, &$events): \Generator {
                $events[] = 'response-start';

                foreach ($chunks as $chunk) {
                    $events[] = 'yield:' . $chunk;
                    delay(0.01);
                    yield $chunk;
                }

                $events[] = 'response-end';
            });

            return new Response(200, ['Content-Type' => 'text/plain'], $stream);
        });

        $this->inCoroutine(function () use ($server, &$log, &$events): void {
            $transport = $this->connectTlsClient($server, 'h2');
            $authority = $server->getHost() . ':' . $server->getPort();
            $client = new Http2TestClient($transport, $authority);
            $client->open(true, (new Settings(initialWindowSize: 1048576))->toFrame());
            $streamId = $client->nextStreamId();
            $client->sendHeaders($streamId, [
                [':method', 'POST'],
                [':scheme', 'https'],
                [':authority', $authority],
                [':path', '/stream'],
            ], false);
            $client->sendData($streamId, 'first', false);
            delay(0.08);
            $this->assertSame(['first'], $log);
            $client->sendData($streamId, 'second', true);
            $response = $client->readResponse($streamId);

            $this->assertSame(200, $response->status);
            $this->assertSame('firstsecond', $response->body);
            $this->assertSame(['first', 'second'], $log);
            $this->assertContains('response-start', $events);
            $this->assertContains('yield:first', $events);
            $this->assertContains('yield:second', $events);
        });
    }

    #[Test]
    public function multipleStreamsAreMultiplexedOverTls(): void
    {
        $server = $this->startTlsServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $path = $request->getUri()->getPath();

            if ($path === '/slow') {
                delay(0.03);
            }

            return new Response(200, ['Content-Type' => 'text/plain'], 'body:' . $path);
        });

        $this->inCoroutine(function () use ($server): void {
            $transport = $this->connectTlsClient($server, 'h2');
            $client = new Http2TestClient($transport, $server->getHost() . ':' . $server->getPort());
            $client->open();
            $slowId = $client->nextStreamId();
            $fastId = $client->nextStreamId();
            $client->sendRequest($slowId, 'GET', '/slow', [], '', true, 'https');
            $client->sendRequest($fastId, 'GET', '/fast', [], '', true, 'https');
            $responses = $client->readResponses([$slowId, $fastId]);

            $this->assertSame('body:/slow', $responses[$slowId]->body);
            $this->assertSame('body:/fast', $responses[$fastId]->body);
        });
    }

    #[Test]
    public function pushWorksOverTlsAlpnH2(): void
    {
        $server = $this->startTlsServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            return new Response(200, ['Content-Type' => 'text/plain'], 'body:' . $request->getUri()->getPath());
        });
        $server->setPushHandler(static function (): iterable {
            return [new PushRequest('/pushed')];
        });

        $this->inCoroutine(function () use ($server): void {
            $transport = $this->connectTlsClient($server, 'h2');
            $authority = $server->getHost() . ':' . $server->getPort();
            $client = new Http2TestClient($transport, $authority);
            $client->open(true, (new Settings(enablePush: true))->toFrame());
            $streamId = $client->nextStreamId();
            $client->sendHeaders($streamId, [
                [':method', 'GET'],
                [':scheme', 'https'],
                [':authority', $authority],
                [':path', '/tls'],
            ]);
            $promises = $client->waitForPushPromises(1);
            $this->assertArrayHasKey(2, $promises);
            $this->assertSame($streamId, $promises[2]['parentStreamId']);
            $this->assertSame('https', $promises[2]['pseudo'][':scheme']);
            $this->assertSame($authority, $promises[2]['pseudo'][':authority']);
            $this->assertSame('/pushed', $promises[2]['pseudo'][':path']);

            $responses = $client->readResponses([$streamId, 2]);
            $this->assertSame(200, $responses[$streamId]->status);
            $this->assertSame('body:/tls', $responses[$streamId]->body);
            $this->assertSame(200, $responses[2]->status);
            $this->assertSame('body:/pushed', $responses[2]->body);
        });
    }

    #[Test]
    public function reloadTlsCertificatesKeepsExistingKeepAliveConnection(): void
    {
        $first = $this->tls->createCertificate('one');
        $second = $this->tls->createCertificate('two');
        $server = $this->startHttpServer(
            null,
            '127.0.0.1:0',
            new ServerOptions(tls: new TlsOptions(
                localCert: $first['cert'],
                localKey: $first['key'],
                alpnProtocols: ['http/1.1'],
            )),
        );
        $server->setHandler($this->createEchoHandler());

        $this->inCoroutine(function () use ($server, $second): void {
            $host = $server->getHost() . ':' . $server->getPort();
            $existing = $this->connectTlsClient($server, 'http/1.1');
            $existing->write("GET /before HTTP/1.1\r\nHost: $host\r\n\r\n");
            $before = $existing->readResponse();
            $this->assertSame(200, $before->status);
            $this->assertStringContainsString('/before', $before->body);

            $server->reloadTlsCertificates(new TlsOptions(
                localCert: $second['cert'],
                localKey: $second['key'],
                alpnProtocols: ['http/1.1'],
            ));

            $existing->write("GET /after HTTP/1.1\r\nHost: $host\r\n\r\n");
            $after = $existing->readResponse();
            $this->assertSame(200, $after->status);
            $this->assertStringContainsString('/after', $after->body);

            $newCn = '';
            $freshStream = $this->connectTlsWithCertificate($server->getAddress(), 'http/1.1', $newCn);
            $fresh = new TestHttpClient($freshStream);
            $this->tlsClients[] = $fresh;
            $this->assertSame('two', $newCn);
            $fresh->write("GET /new HTTP/1.1\r\nHost: $host\r\nConnection: close\r\n\r\n");
            $response = $fresh->readResponse();
            $this->assertSame(200, $response->status);
            $this->assertStringContainsString('/new', $response->body);
        });
    }

    /**
     * @return resource
     */
    private function connectTlsWithCertificate(string $address, string $alpnProtocols, string &$commonName): mixed
    {
        $context = \stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
                'capture_peer_cert' => true,
                'alpn_protocols' => $alpnProtocols,
            ],
        ]);
        $errno = 0;
        $errstr = '';
        $stream = @\stream_socket_client(
            'tcp://' . $address,
            $errno,
            $errstr,
            1.0,
            \STREAM_CLIENT_CONNECT,
            $context,
        );

        $this->assertIsResource($stream, \sprintf('TLS connect failed: [%d] %s', $errno, $errstr));
        \stream_set_blocking($stream, false);
        $this->assertTrue(TlsTestHelper::enableClientCrypto($stream));
        $params = \stream_context_get_params($stream);
        $certificate = $params['options']['ssl']['peer_certificate'] ?? null;
        $parsed = $certificate instanceof \OpenSSLCertificate ? \openssl_x509_parse($certificate) : false;
        $subject = \is_array($parsed) && \is_array($parsed['subject'] ?? null) ? $parsed['subject'] : [];
        $commonName = \is_string($subject['CN'] ?? null) ? $subject['CN'] : '';

        return $stream;
    }
}
