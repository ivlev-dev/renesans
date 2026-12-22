<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

require_once __DIR__ . '/WebSocketTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\WebSocket\WebSocketClient;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;

final class StressTest extends WebSocketTestCase
{
    #[Test]
    public function twentyClientsSendHundredMessagesEachIncludingLargeBinary(): void
    {
        [$http] = $this->startEchoServer();

        $this->inCoroutine(function () use ($http): void {
            $futures = [];

            for ($clientIndex = 0; $clientIndex < 20; $clientIndex++) {
                $futures[] = async(function () use ($http, $clientIndex): void {
                    $client = WebSocketClient::connect('ws://' . $http->getAddress() . '/ws', [], null, 5.0);

                    try {
                        for ($messageIndex = 0; $messageIndex < 100; $messageIndex++) {
                            $payload = "stress-$clientIndex-$messageIndex";
                            $client->sendText($payload);
                            $reply = $client->receive(5.0);

                            if ($reply === null || $reply->payload !== $payload) {
                                throw new \RuntimeException('Echo mismatch in stress test');
                            }
                        }

                        $large = \str_repeat(\pack('N', $clientIndex), 16_384);
                        $client->sendBinary($large);
                        $reply = $client->receive(5.0);

                        if ($reply === null || !$reply->isBinary() || $reply->payload !== $large) {
                            throw new \RuntimeException('Large binary echo mismatch in stress test');
                        }

                        $client->close(1000, 'done');
                    } finally {
                        if (!$client->isClosed()) {
                            $client->close();
                        }
                    }
                });
            }

            foreach ($futures as $future) {
                await($future);
            }
        }, 20.0);

        $this->waitFor(static fn (): bool => $http->getConnectionCount() === 0, 5.0);
        $http->stop(0.0);
        $this->drainLoop(5.0);
        $this->assertSame(0, $http->getConnectionCount());
        $this->assertTrue($this->loop->isIdle());
    }
}
