<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use Renesans\Http\UpgradeContext;
use Renesans\Server\Connection;
use RuntimeException;

require_once __DIR__ . '/HttpTestCase.php';

final class UpgradeTest extends HttpTestCase
{
    private function createUpgradeServer(): HttpServer
    {
        $server = $this->startHttpServer();
        $server->setHandler(static fn (): ResponseInterface => new Response(426, ['Upgrade' => 'websocket'], 'upgrade required'));

        return $server;
    }

    private function handshake(string $host, string $upgrade = 'websocket', string $connection = 'Upgrade'): string
    {
        return "GET /ws HTTP/1.1\r\n"
            . "Host: $host\r\n"
            . "Connection: $connection\r\n"
            . "Upgrade: $upgrade\r\n"
            . "Sec-WebSocket-Key: abc\r\n\r\n";
    }

    #[Test]
    public function upgradeHandlerReceivesContextBufferedBytesAndAcceptSends101(): void
    {
        $server = $this->createUpgradeServer();
        $captured = [];
        $doubleAcceptThrew = false;

        $server->onUpgrade('WebSocket', static function (UpgradeContext $context) use (&$captured, &$doubleAcceptThrew): void {
            $captured['before'] = $context->isAccepted();
            $captured['buffered'] = $context->getBufferedData();
            $captured['path'] = $context->getRequest()->getUri()->getPath();
            $captured['connection'] = $context->getConnection();
            $captured['request'] = $context->getRequest();
            $context->accept(new Response(
                101,
                ['Upgrade' => 'websocket', 'Connection' => 'Upgrade', 'Sec-WebSocket-Accept' => 'test'],
            ));
            $captured['after'] = $context->isAccepted();

            try {
                $context->accept(new Response(101));
            } catch (LogicException) {
                $doubleAcceptThrew = true;
            }
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write($this->handshake($host, 'WEBSOCKET', 'keep-alive, Upgrade') . 'FRAME-DATA');
            $response = $client->readResponse();

            $this->assertSame(101, $response->status);
            $this->assertSame('Switching Protocols', $response->reason);
            $this->assertSame('websocket', $response->getHeader('Upgrade'));
            $this->assertSame('Upgrade', $response->getHeader('Connection'));
            $this->assertSame('test', $response->getHeader('Sec-WebSocket-Accept'));
            $this->assertSame('', $response->body);
            $this->assertSame('', $client->readUntilEof());
            $this->assertSame(0, $server->getConnectionCount());
        });

        $this->assertFalse($captured['before']);
        $this->assertTrue($captured['after']);
        $this->assertSame('FRAME-DATA', $captured['buffered']);
        $this->assertSame('/ws', $captured['path']);
        $this->assertInstanceOf(Connection::class, $captured['connection']);
        $this->assertInstanceOf(ServerRequestInterface::class, $captured['request']);
        $this->assertTrue($doubleAcceptThrew);
    }

    #[Test]
    public function bufferedBytesAreEmptyWhenClientSendsOnlyHeaders(): void
    {
        $server = $this->createUpgradeServer();
        $buffered = 'not-called';

        $server->onUpgrade('websocket', static function (UpgradeContext $context) use (&$buffered): void {
            $buffered = $context->getBufferedData();
            $context->accept(new Response(101, ['Upgrade' => 'websocket', 'Connection' => 'Upgrade']));
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write($this->handshake($host));
            $response = $client->readResponse();
            $this->assertSame(101, $response->status);
            $this->assertSame('', $client->readUntilEof());
        });

        $this->assertSame('', $buffered);
    }

    #[Test]
    public function upgradeWithoutRegisteredHandlerFallsBackToNormalHandler(): void
    {
        $server = $this->createUpgradeServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write($this->handshake($host));
            $response = $client->readResponse();
            $this->assertSame(426, $response->status);
            $this->assertSame('upgrade required', $response->body);
        });
    }

    #[Test]
    public function upgradeHeaderWithoutConnectionTokenIsTreatedAsNormalRequest(): void
    {
        $server = $this->createUpgradeServer();
        $called = false;
        $server->onUpgrade('websocket', static function () use (&$called): void {
            $called = true;
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write($this->handshake($host, 'websocket', 'keep-alive'));
            $response = $client->readResponse();
            $this->assertSame(426, $response->status);
        });

        $this->assertFalse($called);
    }

    #[Test]
    public function upgradeHandlerWithoutAcceptClosesConnectionWithoutResponse(): void
    {
        $server = $this->createUpgradeServer();
        $called = false;
        $server->onUpgrade('websocket', static function (UpgradeContext $context) use (&$called): void {
            $called = true;
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write($this->handshake($host));
            $this->assertSame('', $client->readUntilEof());
            $this->assertSame(0, $server->getConnectionCount());
        });

        $this->assertTrue($called);
    }

    #[Test]
    public function upgradeHandlerExceptionIsPassedToErrorHandler(): void
    {
        $server = $this->createUpgradeServer();
        $captured = [];
        $server->onUpgrade('websocket', static function (): void {
            throw new RuntimeException('upgrade-failed');
        });
        $server->setErrorHandler(static function (\Throwable $error, ?ServerRequestInterface $request) use (&$captured): ResponseInterface {
            $captured = [$error->getMessage(), $request?->getUri()->getPath()];

            return new Response(503, ['X-Upgrade-Error' => '1'], 'upgrade error handled');
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write($this->handshake($host));
            $response = $client->readResponse();
            $this->assertSame(503, $response->status);
            $this->assertSame('1', $response->getHeader('X-Upgrade-Error'));
            $this->assertSame('upgrade error handled', $response->body);
            $this->assertSame('', $client->readUntilEof());
        });

        $this->assertSame(['upgrade-failed', '/ws'], $captured);
    }

    #[Test]
    public function onUpgradeRejectsEmptyProtocol(): void
    {
        $server = $this->createHttpServer();

        $this->expectException(InvalidArgumentException::class);
        $server->onUpgrade('  ', static function (): void {
        });
    }
}
