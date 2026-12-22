<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;
use Renesans\Http2\Settings;
use Renesans\Quic\WebTransport\Http2\Http2Connection;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportAdapter;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportServer;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportSession;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportStream;
use Renesans\Quic\WebTransport\Http2\StreamByteTransport;
use Renesans\Quic\WebTransport\Http2\WebTransportHttp2Settings;
use Renesans\Server\Connection;
use Renesans\Server\ServerOptions;
use Renesans\Server\TlsOptions;
use Time\Duration;

final class WebTransportHttp2HttpServerTest extends TestCase
{
    private EventLoop $loop;

    private ?HttpServer $httpServer = null;

    private ?Http2WebTransportServer $wtServer = null;

    /** @var list<resource> */
    private array $clients = [];

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            if (\is_resource($client)) {
                @\fclose($client);
            }
        }

        $this->clients = [];

        foreach ($this->temporaryFiles as $file) {
            if (\is_file($file)) {
                @\unlink($file);
            }
        }

        $this->temporaryFiles = [];

        try {
            $this->wtServer?->close();
        } catch (\Throwable) {
        }

        try {
            if ($this->httpServer !== null && $this->httpServer->isRunning()) {
                $this->httpServer->stop(0.0);
            }
        } catch (\Throwable) {
        }

        $this->loop->runOnce(Duration::fromMilliseconds(1));

        $this->wtServer = null;
        $this->httpServer = null;
        Loop::reset();
    }

    #[Test]
    public function httpServerRoutesHttp2ConnectionsToWebTransportAndKeepsHttp11Working(): void
    {
        $serverSettings = new Settings(
            headerTableSize: 4096,
            enablePush: false,
            maxConcurrentStreams: 32,
            initialWindowSize: 65535,
            maxFrameSize: 16384,
            maxHeaderListSize: 65536,
        );
        $clientSettings = new Settings(
            headerTableSize: 2048,
            enablePush: false,
            maxConcurrentStreams: 16,
            initialWindowSize: 65535,
            maxFrameSize: 16384,
            maxHeaderListSize: 65536,
        );

        // Small chunks make the initial SETTINGS frame straddle the HTTP/2
        // preface detection boundary and split the handed-off initial data.
        $wtServer = new Http2WebTransportServer($serverSettings, 8, 5);
        $this->wtServer = $wtServer;

        /** @var array<int, Http2WebTransportSession> $serverSessions */
        $serverSessions = [];
        /** @var array<int, Http2WebTransportStream> $serverStreams */
        $serverStreams = [];
        /** @var array<int, list<array{0: string, 1: bool}>> $serverStreamData */
        $serverStreamData = [];
        /** @var list<string> $serverDatagrams */
        $serverDatagrams = [];
        $connectHeaders = null;
        $listenerAdapter = null;

        $wtServer->onConnectRequest(
            static function (int $streamId, array $headers, Http2WebTransportAdapter $adapter) use (
                &$connectHeaders,
                &$listenerAdapter,
                &$serverSessions,
                &$serverStreams,
                &$serverStreamData,
                &$serverDatagrams,
            ): void {
                $connectHeaders = $headers;
                $listenerAdapter = $adapter;
                $session = $adapter->acceptSession(
                    $streamId,
                    [
                        'x-accepted' => 'yes',
                        'webtransport-init' => 'u=1048576, bl=1048576, br=1048576',
                    ],
                    200,
                    1_048_576,
                    16,
                    16,
                );
                $serverSessions[$streamId] = $session;
                $session->onDatagram(static function (string $payload) use ($session, &$serverDatagrams): void {
                    $serverDatagrams[] = $payload;
                    $session->sendDatagram('echo:' . $payload);
                });
                $session->onStream(
                    static function (Http2WebTransportStream $stream) use (&$serverStreams, &$serverStreamData): void {
                        $serverStreams[$stream->id()] = $stream;
                        $stream->onData(
                            static function (string $data, bool $fin) use ($stream, &$serverStreamData): void {
                                $serverStreamData[$stream->id()][] = [$data, $fin];

                                if (!$stream->canWrite()) {
                                    return;
                                }

                                if ($data !== '') {
                                    $stream->write('echo:' . $data);
                                }

                                if ($fin) {
                                    $stream->finish();
                                }
                            },
                        );
                    },
                );
            },
        );

        $httpServer = new HttpServer(
            '127.0.0.1:0',
            null,
            $this->loop,
            new HttpServerOptions(readChunkSize: 16),
        );
        $httpServer->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            return new Response(
                200,
                ['Content-Type' => 'text/plain'],
                'http1:' . $request->getUri()->getPath(),
            );
        });

        $webTransportCalls = 0;
        $initialDataHandedOff = '';
        $webTransportConnection = null;
        $httpServer->onWebTransport(
            static function (Connection $connection, string $initialData) use (
                $wtServer,
                &$webTransportCalls,
                &$initialDataHandedOff,
                &$webTransportConnection,
            ): void {
                $webTransportCalls++;
                $initialDataHandedOff = $initialData;
                $webTransportConnection = $connection;
                $wtServer->serve($connection, $initialData);
            },
        );
        $httpServer->start();
        $this->httpServer = $httpServer;

        $client = $this->connectClient($clientSettings);
        $clientAdapter = $client['adapter'];
        $this->driveUntilSettings([$clientAdapter]);

        self::assertSame(1, $webTransportCalls);
        self::assertNotSame('', $initialDataHandedOff);
        self::assertInstanceOf(Connection::class, $webTransportConnection);
        $connectionCountAfterOpen = $wtServer->connectionCount();
        self::assertSame(1, $connectionCountAfterOpen);

        $clientSession = $clientAdapter->openSession(
            'example.test',
            '/wt/session',
            [
                'x-client' => 'one',
                'webtransport-init' => 'u=1048576, bl=1048576, br=1048576',
            ],
            1_048_576,
            16,
            16,
        );

        $clientDatagrams = [];
        $clientSession->onDatagram(static function (string $payload) use (&$clientDatagrams): void {
            $clientDatagrams[] = $payload;
        });

        $this->driveUntil(
            [$clientAdapter],
            static function () use ($clientSession, &$serverSessions): bool {
                if (!$clientSession->isEstablished() || \count($serverSessions) !== 1) {
                    return false;
                }

                foreach ($serverSessions as $session) {
                    if (!$session->isEstablished()) {
                        return false;
                    }
                }

                return true;
            },
        );

        self::assertNotNull($connectHeaders);
        self::assertNotNull($listenerAdapter);
        self::assertTrue(Http2WebTransportSession::isWebTransportConnect($connectHeaders));
        self::assertSame('one', $this->headerValue($connectHeaders, 'x-client'));
        self::assertSame('webtransport', $this->headerValue($connectHeaders, ':protocol'));
        self::assertSame('/wt/session', $this->headerValue($connectHeaders, ':path'));
        self::assertSame($listenerAdapter, $wtServer->adapterFor($webTransportConnection));
        self::assertSame(16, $listenerAdapter->connection()->peerSettings()->maxConcurrentStreams);
        self::assertSame(32, $clientAdapter->connection()->peerSettings()->maxConcurrentStreams);

        $clientSession->sendDatagram('ping');
        $this->driveUntil(
            [$clientAdapter],
            static function () use (&$clientDatagrams): bool {
                return $clientDatagrams !== [];
            },
        );
        self::assertSame(['ping'], $serverDatagrams);
        self::assertSame(['echo:ping'], $clientDatagrams);

        $clientStream = $clientSession->openBidirectionalStream();
        $clientStreamId = $clientStream->id();
        $clientStreamData = '';
        $clientStreamFin = false;
        $clientStream->onData(static function (string $data, bool $fin) use (&$clientStreamData, &$clientStreamFin): void {
            $clientStreamData .= $data;
            $clientStreamFin = $clientStreamFin || $fin;
        });
        $clientStream->write('capsule-hello');
        $clientStream->finish();

        $this->driveUntil(
            [$clientAdapter],
            static function () use ($clientStreamId, &$clientStreamData, &$clientStreamFin, &$serverStreamData): bool {
                return $clientStreamFin
                    && $clientStreamData === 'echo:capsule-hello'
                    && isset($serverStreamData[$clientStreamId])
                    && \count($serverStreamData[$clientStreamId]) >= 2
                    && $serverStreamData[$clientStreamId][0] === ['capsule-hello', false]
                    && $serverStreamData[$clientStreamId][1] === ['', true];
            },
        );

        self::assertSame('echo:capsule-hello', $clientStreamData);
        self::assertTrue($clientStreamFin);
        self::assertArrayHasKey($clientStreamId, $serverStreams);
        self::assertTrue($serverStreams[$clientStreamId]->isRemoteFinished());

        self::assertNotEmpty($serverSessions);
        $serverSession = $serverSessions[\array_key_first($serverSessions)];
        $serverSession->close(3, 'server-bye');
        $this->driveUntil([$clientAdapter], static fn (): bool => $clientSession->isClosed());

        self::assertTrue($clientSession->isClosed());
        self::assertTrue($clientSession->isClosedByPeer());
        self::assertSame(3, $clientSession->closeErrorCode());
        self::assertSame('server-bye', $clientSession->closeReason());

        $clientAdapter->connection()->close();
        $this->driveUntil(
            [$clientAdapter],
            static function () use ($wtServer, $webTransportConnection): bool {
                return $wtServer->connectionCount() === 0
                    && $webTransportConnection->isClosed();
            },
        );

        self::assertTrue($webTransportConnection->isClosed());
        self::assertTrue($httpServer->isRunning());

        // HTTP/1.1 on the same HttpServer keeps using the normal request route.
        $rawResponse = $this->http11Get($httpServer->getAddress(), '/plain');
        self::assertStringStartsWith('HTTP/1.1 200', $rawResponse);
        self::assertStringContainsString("\r\n\r\nhttp1:/plain", $rawResponse);
        self::assertSame(1, $webTransportCalls);
    }

    #[Test]
    public function tlsAlpnH2ConnectionRoutesToWebTransportHandler(): void
    {
        $certificate = $this->createSelfSignedCertificate();
        $serverSettings = new Settings(
            headerTableSize: 4096,
            enablePush: false,
            maxConcurrentStreams: 32,
            initialWindowSize: 65535,
            maxFrameSize: 16384,
            maxHeaderListSize: 65536,
        );
        $clientSettings = new Settings(
            headerTableSize: 2048,
            enablePush: false,
            maxConcurrentStreams: 16,
            initialWindowSize: 65535,
            maxFrameSize: 16384,
            maxHeaderListSize: 65536,
        );

        $wtServer = new Http2WebTransportServer($serverSettings);
        $this->wtServer = $wtServer;

        /** @var array<int, Http2WebTransportSession> $serverSessions */
        $serverSessions = [];

        $wtServer->onConnectRequest(
            static function (int $streamId, array $headers, Http2WebTransportAdapter $adapter) use (
                &$serverSessions,
            ): void {
                $session = $adapter->acceptSession(
                    $streamId,
                    [
                        'webtransport-init' => 'u=1048576, bl=1048576, br=1048576',
                    ],
                    200,
                    1_048_576,
                    16,
                    16,
                );
                $serverSessions[$streamId] = $session;
                $session->onDatagram(static function (string $payload) use ($session): void {
                    $session->sendDatagram('tls-echo:' . $payload);
                });
            },
        );

        $httpServer = new HttpServer(
            '127.0.0.1:0',
            new ServerOptions(tls: new TlsOptions(
                localCert: $certificate['cert'],
                localKey: $certificate['key'],
                alpnProtocols: ['h2', 'http/1.1'],
            )),
            $this->loop,
        );

        $webTransportCalls = 0;
        $tlsAlpn = null;
        $httpServer->onWebTransport(
            static function (Connection $connection, string $initialData) use (
                $wtServer,
                &$webTransportCalls,
                &$tlsAlpn,
            ): void {
                $webTransportCalls++;
                $tlsAlpn = $connection->getTlsAlpnProtocol();
                $wtServer->serve($connection, $initialData);
            },
        );
        $httpServer->start();
        $this->httpServer = $httpServer;

        $stream = $this->connectTlsClient($httpServer->getAddress(), 'h2');
        $connection = new Http2Connection(
            new StreamByteTransport($stream),
            false,
            $clientSettings,
            extraSettings: WebTransportHttp2Settings::webTransportClientExtras(),
        );
        $clientAdapter = new Http2WebTransportAdapter($connection);
        $this->driveUntilSettings([$clientAdapter]);

        self::assertSame(1, $webTransportCalls);
        self::assertSame('h2', $tlsAlpn);

        $clientSession = $clientAdapter->openSession(
            'example.test',
            '/wt/tls',
            [
                'webtransport-init' => 'u=1048576, bl=1048576, br=1048576',
            ],
            1_048_576,
            16,
            16,
        );
        $clientDatagrams = [];
        $clientSession->onDatagram(static function (string $payload) use (&$clientDatagrams): void {
            $clientDatagrams[] = $payload;
        });

        $this->driveUntil(
            [$clientAdapter],
            static function () use ($clientSession, &$serverSessions): bool {
                if (!$clientSession->isEstablished() || \count($serverSessions) !== 1) {
                    return false;
                }

                foreach ($serverSessions as $session) {
                    if (!$session->isEstablished()) {
                        return false;
                    }
                }

                return true;
            },
        );

        $clientSession->sendDatagram('secure');
        $this->driveUntil(
            [$clientAdapter],
            static function () use (&$clientDatagrams): bool {
                return $clientDatagrams !== [];
            },
        );
        self::assertSame(['tls-echo:secure'], $clientDatagrams);

        self::assertNotEmpty($serverSessions);
        $serverSession = $serverSessions[\array_key_first($serverSessions)];
        $serverSession->close(0, 'done');
        $this->driveUntil([$clientAdapter], static fn (): bool => $clientSession->isClosed());
        self::assertTrue($clientSession->isClosedByPeer());
        self::assertSame('done', $clientSession->closeReason());

        $clientAdapter->connection()->close();
        $this->driveUntil(
            [$clientAdapter],
            static fn (): bool => $wtServer->connectionCount() === 0,
        );
    }

    /**
     * @return array{stream: resource, adapter: Http2WebTransportAdapter}
     */
    private function connectClient(Settings $clientSettings): array
    {
        self::assertNotNull($this->httpServer);
        $errno = 0;
        $errstr = '';
        $stream = @\stream_socket_client(
            'tcp://' . $this->httpServer->getAddress(),
            $errno,
            $errstr,
            1.0,
            \STREAM_CLIENT_CONNECT,
        );

        if (!\is_resource($stream)) {
            self::fail(\sprintf('Unable to connect to HttpServer: [%d] %s', $errno, $errstr));
        }

        \stream_set_blocking($stream, false);
        $this->clients[] = $stream;

        $connection = new Http2Connection(
            new StreamByteTransport($stream),
            false,
            $clientSettings,
            extraSettings: WebTransportHttp2Settings::webTransportClientExtras(),
        );

        return [
            'stream' => $stream,
            'adapter' => new Http2WebTransportAdapter($connection),
        ];
    }

    /**
     * @return resource
     */
    private function connectTlsClient(string $address, string $alpnProtocols, float $timeout = 3.0): mixed
    {
        $context = \stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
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

        if (!\is_resource($stream)) {
            self::fail(\sprintf('Unable to connect TLS client: [%d] %s', $errno, $errstr));
        }

        \stream_set_blocking($stream, false);
        $this->clients[] = $stream;

        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (true) {
            $result = @\stream_socket_enable_crypto($stream, true, \STREAM_CRYPTO_METHOD_TLS_CLIENT);

            if ($result === true) {
                break;
            }

            if ($result === false) {
                self::fail('TLS client handshake failed');
            }

            $now = \hrtime(true);

            if ($now >= $deadline) {
                self::fail('TLS client handshake timed out');
            }

            $remaining = \min(10_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
        }

        $meta = \stream_get_meta_data($stream);
        $crypto = $meta['crypto'] ?? null;
        self::assertIsArray($crypto);
        self::assertSame($alpnProtocols, $crypto['alpn_protocol'] ?? null);

        return $stream;
    }

    /**
     * @return array{cert: string, key: string}
     */
    private function createSelfSignedCertificate(): array
    {
        $key = \openssl_pkey_new([
            'private_key_type' => \OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        self::assertNotFalse($key, 'Unable to generate TLS test key');

        $csr = \openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr, 'Unable to generate TLS test CSR');

        $certificate = \openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
        self::assertNotFalse($certificate, 'Unable to sign TLS test certificate');

        $certPem = '';
        $keyPem = '';
        self::assertTrue(\openssl_x509_export($certificate, $certPem));
        self::assertTrue(\openssl_pkey_export($key, $keyPem));

        $base = \sys_get_temp_dir() . '/renesans-wt-h2-http-' . \bin2hex(\random_bytes(8));
        $certPath = $base . '.crt';
        $keyPath = $base . '.key';
        self::assertNotFalse(\file_put_contents($certPath, $certPem));
        self::assertNotFalse(\file_put_contents($keyPath, $keyPem));
        \chmod($keyPath, 0600);
        $this->temporaryFiles[] = $certPath;
        $this->temporaryFiles[] = $keyPath;

        return [
            'cert' => $certPath,
            'key' => $keyPath,
        ];
    }

    /**
     * @param list<Http2WebTransportAdapter> $clients
     */
    private function driveUntilSettings(array $clients, float $timeout = 3.0): void
    {
        $this->driveUntil(
            $clients,
            static function () use ($clients): bool {
                foreach ($clients as $client) {
                    $connection = $client->connection();

                    if (
                        $connection->peerSetting(WebTransportHttp2Settings::WT_ENABLED) !== 1
                        || $connection->peerSetting(WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL) !== 1
                    ) {
                        return false;
                    }
                }

                return true;
            },
            $timeout,
        );
    }

    /**
     * @param list<Http2WebTransportAdapter> $clients
     */
    private function driveUntil(array $clients, callable $condition, float $timeout = 3.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        $satisfied = self::evaluateCondition($condition);

        while (!$satisfied) {
            foreach ($clients as $client) {
                $client->pump();
            }

            $satisfied = self::evaluateCondition($condition);

            if ($satisfied) {
                return;
            }

            $now = \hrtime(true);

            if ($now >= $deadline) {
                self::fail('Condition was not satisfied in time');
            }

            $remaining = \min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
            $satisfied = self::evaluateCondition($condition);
        }
    }

    /**
     * @param callable(): bool $condition
     */
    private static function evaluateCondition(callable $condition): bool
    {
        return (bool) $condition();
    }

    private function http11Get(string $address, string $path, float $timeout = 3.0): string
    {
        $errno = 0;
        $errstr = '';
        $stream = @\stream_socket_client(
            'tcp://' . $address,
            $errno,
            $errstr,
            1.0,
            \STREAM_CLIENT_CONNECT,
        );

        if (!\is_resource($stream)) {
            self::fail(\sprintf('Unable to connect HTTP/1.1 client: [%d] %s', $errno, $errstr));
        }

        \stream_set_blocking($stream, false);
        $this->clients[] = $stream;

        $request = "GET $path HTTP/1.1\r\nHost: $address\r\nConnection: close\r\n\r\n";
        $offset = 0;
        $length = \strlen($request);

        while ($offset < $length) {
            $written = @\fwrite($stream, \substr($request, $offset));

            if ($written === false) {
                self::fail('Unable to write HTTP/1.1 request');
            }

            if ($written > 0) {
                $offset += $written;
            } else {
                $this->loop->runOnce(Duration::fromMilliseconds(1));
            }
        }

        $response = '';
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!\str_contains($response, "\r\n\r\n" . 'http1:' . $path)) {
            $chunk = @\fread($stream, 65536);

            if (\is_string($chunk) && $chunk !== '') {
                $response .= $chunk;
                continue;
            }

            $now = \hrtime(true);

            if ($now >= $deadline) {
                self::fail('HTTP/1.1 response was not received in time');
            }

            $remaining = \min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
        }

        return $response;
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as [$key, $value]) {
            if ($key === $name) {
                return $value;
            }
        }

        return null;
    }
}
