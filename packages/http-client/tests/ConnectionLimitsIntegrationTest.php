<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Future;
use Renesans\Http\Client\Exception\NetworkException;
use Renesans\Http\Client\Exception\TimeoutException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;
use Renesans\Server\Connection;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

final class ConnectionLimitsIntegrationTest extends HttpClientTestCase
{
    #[Test]
    public function maxConnectionsPerOriginQueuesConcurrentRequests(): void
    {
        $accepted = 0;
        $server = $this->startRawServer(function (Connection $connection) use (&$accepted): void {
            $accepted++;

            while (($request = $this->readServerRequest($connection)) !== null) {
                delay(0.05);
                $body = 'ok:' . $request['target'];
                $connection->write(
                    "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\nConnection: keep-alive\r\n\r\n" . $body,
                    2.0,
                );
            }
        });
        $client = $this->createClient(new HttpClientOptions(
            http2: false,
            maxConnectionsPerOrigin: 1,
            maxConnectionsTotal: 2,
            connectTimeout: 2.0,
            requestTimeout: 3.0,
        ));
        $base = $this->serverUrl($server);

        $responses = $this->inCoroutine(static function () use ($client, $base): array {
            $first = async(static fn (): string => (string) $client->sendRequest(
                new Request('GET', $base . '/first'),
            )->getBody());
            $second = async(static fn (): string => (string) $client->sendRequest(
                new Request('GET', $base . '/second'),
            )->getBody());

            /** @var array<int, string> $result */
            $result = await(Future::all([$first, $second]));

            return $result;
        }, 5.0);

        self::assertSame(['ok:/first', 'ok:/second'], $responses);
        self::assertSame(1, $accepted);
    }

    #[Test]
    public function maxConnectionsTotalLimitsConcurrentConnectionsAcrossOrigins(): void
    {
        $active = 0;
        $maxActive = 0;
        $handler = function (Connection $connection) use (&$active, &$maxActive): void {
            while (($request = $this->readServerRequest($connection)) !== null) {
                $active++;
                $maxActive = max($maxActive, $active);
                delay(0.05);
                $body = 'ok:' . $request['target'];
                $connection->write(
                    "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\nConnection: keep-alive\r\n\r\n" . $body,
                    2.0,
                );
                $active--;
            }
        };
        $serverA = $this->startRawServer($handler);
        $serverB = $this->startRawServer($handler);
        $client = $this->createClient(new HttpClientOptions(
            http2: false,
            maxConnectionsPerOrigin: 1,
            maxConnectionsTotal: 1,
            connectTimeout: 2.0,
            requestTimeout: 3.0,
        ));
        $baseA = $this->serverUrl($serverA);
        $baseB = $this->serverUrl($serverB);

        $responses = $this->inCoroutine(static function () use ($client, $baseA, $baseB): array {
            $first = async(static fn (): string => (string) $client->sendRequest(
                new Request('GET', $baseA . '/a'),
            )->getBody());
            $second = async(static fn (): string => (string) $client->sendRequest(
                new Request('GET', $baseB . '/b'),
            )->getBody());

            /** @var array<int, string> $result */
            $result = await(Future::all([$first, $second]));

            return $result;
        }, 5.0);

        self::assertSame(['ok:/a', 'ok:/b'], $responses);
        self::assertSame(1, $maxActive);
    }

    #[Test]
    public function failedConnectReleasesConnectionSlot(): void
    {
        $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if (!is_resource($probe)) {
            self::fail('Unable to allocate a port');
        }

        $name = stream_socket_get_name($probe, false);
        fclose($probe);

        if (!is_string($name)) {
            self::fail('Unable to determine probe port');
        }

        $colon = strrpos($name, ':');

        if ($colon === false) {
            self::fail('Unexpected probe address: ' . $name);
        }

        $closedPort = (int) substr($name, $colon + 1);

        $server = $this->startRawServer(function (Connection $connection): void {
            while (($request = $this->readServerRequest($connection)) !== null) {
                $body = 'after-failure';
                $connection->write(
                    "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body,
                    2.0,
                );
                break;
            }
        });
        $client = $this->createClient(new HttpClientOptions(
            http2: false,
            maxConnectionsPerOrigin: 1,
            maxConnectionsTotal: 1,
            connectTimeout: 0.5,
            requestTimeout: 2.0,
        ));

        try {
            $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $closedPort . '/unreachable'));
            self::fail('Expected connection failure');
        } catch (NetworkException|TimeoutException) {
            $this->addToAssertionCount(1);
        }

        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/after'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('after-failure', (string) $response->getBody());
    }

    #[Test]
    public function idleSweepClosesExpiredPooledConnections(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            while (($request = $this->readServerRequest($connection)) !== null) {
                $body = 'ok';
                $connection->write(
                    "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\nConnection: keep-alive\r\n\r\n" . $body,
                    2.0,
                );
            }
        });
        $client = $this->createClient(new HttpClientOptions(
            http2: false,
            idleTimeout: 0.03,
            idleSweepInterval: 0.01,
            connectTimeout: 2.0,
            requestTimeout: 3.0,
        ));

        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/'));
        self::assertSame('ok', (string) $response->getBody());
        self::assertSame(1, $server->getConnectionCount());

        $this->inCoroutine(static function (): void {
            delay(0.15);
        });

        self::assertSame(0, $server->getConnectionCount());
    }
}
