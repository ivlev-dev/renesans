<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

require_once __DIR__ . '/WebSocketTestCase.php';
require_once __DIR__ . '/Support/TlsWebSocketServer.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\WebSocket\Exception\HandshakeException;
use Renesans\WebSocket\Tests\Support\TlsWebSocketServer;
use Renesans\WebSocket\WebSocketClient;
use Renesans\WebSocket\WebSocketOptions;

final class TlsClientTest extends WebSocketTestCase
{
    /** @var list<TlsWebSocketServer> */
    private array $tlsServers = [];

    protected function tearDown(): void
    {
        foreach ($this->tlsServers as $server) {
            $server->cleanup();
        }

        $this->tlsServers = [];
        parent::tearDown();
    }

    #[Test]
    public function connectsOverWssWithTrustedCaAndPeerName(): void
    {
        $server = $this->startTlsServer();
        $client = null;

        $this->inCoroutine(function () use ($server, &$client): void {
            $client = WebSocketClient::connect(
                'wss://127.0.0.1:' . $server->port . '/ws',
                options: new WebSocketOptions(
                    tlsCaFile: $server->certPath(),
                    tlsPeerName: 'localhost',
                ),
                timeout: 3.0,
            );
            $this->trackConnection($client);

            $client->sendText('secure hello');
            $this->assertSame('secure hello', $client->receive(2.0)?->payload);
            $client->close(1000, 'done');
        });
    }

    #[Test]
    public function rejectsUntrustedSelfSignedCertificateByDefault(): void
    {
        $server = $this->startTlsServer();

        $error = $this->assertThrows(HandshakeException::class, function () use ($server): void {
            $this->inCoroutine(static fn () => WebSocketClient::connect(
                'wss://127.0.0.1:' . $server->port . '/ws',
                options: new WebSocketOptions(tlsPeerName: 'localhost'),
                timeout: 3.0,
            ));
        });
        $this->assertStringContainsString('TLS', $error->getMessage());
    }

    #[Test]
    public function allowsSelfSignedCertificateOnlyWhenExplicitlyEnabled(): void
    {
        $server = $this->startTlsServer();

        $this->inCoroutine(function () use ($server): void {
            $client = WebSocketClient::connect(
                'wss://127.0.0.1:' . $server->port . '/ws',
                options: new WebSocketOptions(
                    tlsPeerName: 'localhost',
                    tlsAllowSelfSigned: true,
                ),
                timeout: 3.0,
            );
            $this->trackConnection($client);

            $client->sendText('self-signed');
            $this->assertSame('self-signed', $client->receive(2.0)?->payload);
            $client->close(1000, 'done');
        });
    }

    private function startTlsServer(): TlsWebSocketServer
    {
        $server = new TlsWebSocketServer();
        $this->tlsServers[] = $server;

        return $server;
    }

    /**
     * @template T of \Throwable
     * @param class-string<T> $exceptionClass
     * @return T
     */
    private function assertThrows(string $exceptionClass, callable $callback): \Throwable
    {
        try {
            $callback();
        } catch (\Throwable $error) {
            $this->assertInstanceOf($exceptionClass, $error);

            return $error;
        }

        $this->fail('Expected ' . $exceptionClass);
    }
}
