<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\Response;
use Renesans\Server\ServerOptions;

use function Renesans\Coroutine\delay;

require_once __DIR__ . '/HttpTestCase.php';

final class StressTest extends HttpTestCase
{
    #[Test]
    public function fortyKeepAliveConnectionsWithMultipleRequestsDoNotHangOrLeak(): void
    {
        $errors = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error;
        });

        $server = $this->startHttpServer(
            options: null,
            serverOptions: new ServerOptions(maxConnections: 200),
        );
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            return new Response(200, ['X-Path' => $request->getUri()->getPath()], 'ok:' . $request->getUri()->getPath());
        });

        $connectionCount = 40;
        $rounds = 3;

        $matched = $this->inCoroutine(function () use ($server, $connectionCount, $rounds): int {
            $clients = [];
            $host = $server->getHost() . ':' . $server->getPort();

            for ($index = 0; $index < $connectionCount; $index++) {
                $clients[$index] = $this->connect($server->getAddress());
            }

            $matchedCount = 0;

            for ($round = 0; $round < $rounds; $round++) {
                for ($index = 0; $index < $connectionCount; $index++) {
                    $clients[$index]->write(
                        "GET /c$index/r$round HTTP/1.1\r\nHost: $host\r\n\r\n",
                    );
                }

                for ($index = 0; $index < $connectionCount; $index++) {
                    $expected = "/c$index/r$round";
                    $response = $clients[$index]->readResponse();

                    if ($response->status === 200 && $response->body === 'ok:' . $expected) {
                        $matchedCount++;
                    }
                }
            }

            $this->assertSame($connectionCount, $server->getConnectionCount());

            foreach ($clients as $client) {
                $client->close();
            }

            delay(0.02);
            $server->stop(2.0);

            return $matchedCount;
        }, 8.0);

        $this->assertSame($connectionCount * $rounds, $matched);
        $this->assertSame([], $errors);
        $this->assertFalse($server->isRunning());
        $this->assertSame(0, $server->getConnectionCount());
        $this->assertTrue($this->loop->isIdle());
    }
}
