<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

require_once __DIR__ . '/WebSocketTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\WebSocket\Hub\HubMessage;
use Renesans\WebSocket\Hub\HubOptions;
use Renesans\WebSocket\Hub\WebSocketHub;
use Renesans\WebSocket\Message;
use Renesans\WebSocket\WebSocketConnection;
use Renesans\WebSocket\WebSocketOptions;

final class HubIntegrationTest extends WebSocketTestCase
{
    #[Test]
    public function hubAttachHandlesLifecycleBroadcastAndPresenceCleanup(): void
    {
        [$http, $ws] = $this->createServer();
        $hub = WebSocketHub::create(new HubOptions(presenceEvents: false, allowAnonymous: true));
        $closed = [];

        $hub->attach(
            $ws,
            onMessage: static function (
                WebSocketConnection $connection,
                Message $message,
                WebSocketHub $hub,
            ): void {
                $event = HubMessage::fromMessage($message);

                if ($event->event === 'chat.send') {
                    $hub->broadcast('lobby', 'chat.message', $event->data);
                }
            },
            onOpen: static function (WebSocketConnection $connection, WebSocketHub $hub): void {
                $path = $connection->getRequest()?->getUri()->getPath() ?? '';
                $name = \trim($path, '/');

                $hub->join(
                    $connection,
                    'lobby',
                    ['name' => $name === '' ? 'guest' : $name],
                    $name === '' ? null : $name,
                );
            },
            onClose: static function (WebSocketConnection $connection, WebSocketHub $hub) use (&$closed): void {
                $closed[] = $hub->isMember($connection, 'lobby');
            },
        );
        $http->start();

        $this->inCoroutine(function () use ($http, $hub, &$closed): void {
            $alice = $this->connectWebSocket($http, path: '/alice');
            $bob = $this->connectWebSocket($http, path: '/bob');

            $this->waitFor(static fn (): bool => \count($hub->presence('lobby')) === 2);
            $presence = $hub->presence('lobby');
            self::assertSame(
                ['alice' => ['name' => 'alice'], 'bob' => ['name' => 'bob']],
                $presence,
            );
            $initialCount = $hub->connectionCount();
            self::assertSame(2, $initialCount);

            $alice->sendText((new HubMessage('chat.send', ['text' => 'hello']))->toJson());

            $replyAlice = $alice->receive(2.0);
            $replyBob = $bob->receive(2.0);
            self::assertNotNull($replyAlice);
            self::assertNotNull($replyBob);
            $decoded = HubMessage::fromMessage($replyAlice);
            self::assertSame('chat.message', $decoded->event);
            self::assertSame(['text' => 'hello'], $decoded->data);
            self::assertSame($replyAlice->payload, $replyBob->payload);

            $bob->close(1000, 'bye');
            $this->waitFor(static function () use ($hub): bool {
                return \count($hub->presence('lobby')) === 1;
            });
            self::assertSame(['alice' => ['name' => 'alice']], $hub->presence('lobby'));
            $remainingCount = $hub->connectionCount();
            self::assertSame(1, $remainingCount);
            self::assertSame([false], $closed);

            self::assertSame(1, $hub->broadcast('lobby', 'system.notice', ['text' => 'only alice']));
            $notice = $alice->receive(2.0);
            self::assertNotNull($notice);
            self::assertSame('system.notice', HubMessage::fromMessage($notice)->event);

            $alice->close(1000, 'done');
            $this->waitFor(static function () use ($hub): bool {
                return $hub->connectionCount() === 0;
            });
            self::assertSame([], $hub->presence('lobby'));
            self::assertSame([], $hub->rooms());
            self::assertSame([false, false], $closed);
        });

        $this->waitFor(static fn (): bool => $http->getConnectionCount() === 0);
    }

    #[Test]
    public function hubAttachBroadcastsPresenceEventsToOtherClients(): void
    {
        [$http, $ws] = $this->createServer(new WebSocketOptions());
        $hub = WebSocketHub::create(new HubOptions(presenceEvents: true, allowAnonymous: true));
        $hub->attach(
            $ws,
            onMessage: static function (): void {
            },
            onOpen: static function (WebSocketConnection $connection, WebSocketHub $hub): void {
                $path = $connection->getRequest()?->getUri()->getPath() ?? '';
                $id = \trim($path, '/');

                $hub->join($connection, 'lobby', ['id' => $id], $id);
            },
        );
        $http->start();

        $this->inCoroutine(function () use ($http, $hub): void {
            $alice = $this->connectWebSocket($http, path: '/alice');
            $joinAlice = $alice->receive(2.0);
            self::assertNotNull($joinAlice);
            self::assertSame('presence.join', HubMessage::fromMessage($joinAlice)->event);

            $bob = $this->connectWebSocket($http, path: '/bob');

            $bobJoin = $bob->receive(2.0);
            self::assertNotNull($bobJoin);
            $decodedBob = HubMessage::fromMessage($bobJoin);
            self::assertSame('presence.join', $decodedBob->event);
            self::assertSame(['room' => 'lobby', 'id' => 'bob', 'metadata' => ['id' => 'bob']], $decodedBob->data);

            $aliceJoin = $alice->receive(2.0);
            self::assertNotNull($aliceJoin);
            self::assertSame('bob', HubMessage::fromMessage($aliceJoin)->data['id']);

            $bob->close(1000, 'done');
            $this->waitFor(static function () use ($hub): bool {
                return \count($hub->presence('lobby')) === 1;
            });

            $leave = $alice->receive(2.0);
            self::assertNotNull($leave);
            $decodedLeave = HubMessage::fromMessage($leave);
            self::assertSame('presence.leave', $decodedLeave->event);
            self::assertSame('bob', $decodedLeave->data['id']);

            $alice->close(1000, 'done');
            $this->waitFor(static function () use ($hub): bool {
                return $hub->connectionCount() === 0;
            });
        });

        $this->waitFor(static fn (): bool => $http->getConnectionCount() === 0);
    }
}
