<?php

declare(strict_types=1);

namespace Renesans\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Server\Exception\ServerAlreadyRunningException;
use Renesans\Server\UdpDatagram;
use Renesans\Server\UdpSocket;

require_once __DIR__ . '/ServerTestCase.php';

final class UdpSocketTest extends ServerTestCase
{
    #[Test]
    public function receivesAndEchoesDatagramsOverLoopback(): void
    {
        $server = new UdpSocket('127.0.0.1:0', $this->loop);
        $client = new UdpSocket('127.0.0.1:0', $this->loop);
        $received = [];
        $echoed = [];

        $server->onDatagram(static function (UdpDatagram $datagram) use ($server, &$received): void {
            $received[] = $datagram;
            $server->sendTo('echo:' . $datagram->data, $datagram->peer);
        });
        $client->onDatagram(static function (UdpDatagram $datagram) use (&$echoed): void {
            $echoed[] = $datagram->data;
        });

        $server->start();
        $client->start();

        try {
            self::assertTrue($server->isRunning());
            self::assertSame('127.0.0.1', $server->getHost());
            self::assertGreaterThan(0, $server->getPort());
            self::assertStringStartsWith('127.0.0.1:', $server->getAddress());

            self::assertSame(5, $client->sendTo('hello', $server->getAddress()));
            self::assertSame(5, $client->sendTo('world', $server->getAddress()));

            $this->waitFor(static function () use (&$echoed): bool {
                return \count($echoed) === 2;
            });

            self::assertCount(2, $received);
            self::assertSame('hello', $received[0]->data);
            self::assertSame('world', $received[1]->data);
            self::assertSame($client->getAddress(), $received[0]->peer);
            self::assertSame($server->getAddress(), $received[0]->local);
            self::assertSame(['echo:hello', 'echo:world'], $echoed);
        } finally {
            $client->stop();
            $server->stop();
        }

        self::assertFalse($server->isRunning());
        self::assertFalse($client->isRunning());
    }

    #[Test]
    public function lifecycleAndAddressValidation(): void
    {
        foreach (['', '   ', 'http://127.0.0.1:80', '127.0.0.1'] as $address) {
            try {
                new UdpSocket($address, $this->loop);
                self::fail('Expected InvalidArgumentException for ' . $address);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $socket = new UdpSocket('udp://127.0.0.1:0', $this->loop);
        $socket->start();

        try {
            $socket->start();
            self::fail('Expected ServerAlreadyRunningException');
        } catch (ServerAlreadyRunningException) {
            $this->addToAssertionCount(1);
        }

        try {
            $socket->sendTo('x', '127.0.0.1:1');
        } catch (\Throwable) {
            self::fail('Send on running socket should not throw');
        }

        $socket->stop();
        $socket->stop();

        foreach (['getAddress', 'getHost', 'getPort'] as $method) {
            try {
                $socket->{$method}();
                self::fail('Expected LogicException for ' . $method);
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            $socket->sendTo('x', '127.0.0.1:1');
            self::fail('Expected LogicException for sendTo after stop');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }
    }
}
