<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebSocket\Broadcast\InMemoryBroadcastBridge;
use Renesans\WebSocket\Broadcast\InMemoryBroadcastBroker;
use Renesans\WebSocket\Broadcast\RedisBroadcastBridge;
use Renesans\WebSocket\Hub\HubOptions;
use Renesans\WebSocket\Hub\RoomManager;
use Renesans\WebSocket\Hub\WebSocketHub;
use Renesans\WebSocket\Tests\Support\HubConnectionFixture;
use Throwable;

require_once __DIR__ . '/Support/ScriptedTransport.php';
require_once __DIR__ . '/Support/HubConnectionFixture.php';

final class PubSubBridgeTest extends TestCase
{
    #[Test]
    public function inMemoryBridgeDeliversToSubscribersAndStopsAfterClose(): void
    {
        $broker = new InMemoryBroadcastBroker();
        $a = new InMemoryBroadcastBridge($broker);
        $b = new InMemoryBroadcastBridge($broker);
        $seenA = [];
        $seenB = [];

        $a->subscribe('channel', static function (string $channel, string $message) use (&$seenA): void {
            $seenA[] = [$channel, $message];
        });
        $b->subscribe('channel', static function (string $channel, string $message) use (&$seenB): void {
            $seenB[] = [$channel, $message];
        });

        self::assertSame(2, $broker->subscriberCount('channel'));

        $a->publish('channel', 'one');
        self::assertSame([['channel', 'one']], $seenA);
        self::assertSame([['channel', 'one']], $seenB);

        $a->close();
        self::assertSame(1, $broker->subscriberCount('channel'));

        $b->publish('channel', 'two');
        self::assertSame([['channel', 'one']], $seenA);
        self::assertSame([['channel', 'one'], ['channel', 'two']], $seenB);

        $this->expectException(\InvalidArgumentException::class);
        $broker->publish('', 'invalid');
    }

    #[Test]
    public function broadcastsBetweenTwoHubsWithoutLocalDuplicates(): void
    {
        $broker = new InMemoryBroadcastBroker();
        $bridgeA = new InMemoryBroadcastBridge($broker);
        $bridgeB = new InMemoryBroadcastBridge($broker);
        $hubA = WebSocketHub::create(
            options: new HubOptions(broadcastChannel: 'test-broadcast', allowAnonymous: true),
            bridge: $bridgeA,
            nodeId: 'node-a',
        );
        $hubB = WebSocketHub::create(
            options: new HubOptions(broadcastChannel: 'test-broadcast', allowAnonymous: true),
            bridge: $bridgeB,
            nodeId: 'node-b',
        );
        $hubA->listen();
        $hubB->listen();
        $hubA->listen();
        $hubB->listen();
        self::assertTrue($hubA->isListening());
        self::assertTrue($hubB->isListening());
        self::assertSame(2, $broker->subscriberCount('test-broadcast'));

        $connA = new HubConnectionFixture();
        $connB = new HubConnectionFixture();
        self::assertTrue($hubA->join($connA->connection, 'chat'));
        self::assertTrue($hubB->join($connB->connection, 'chat'));

        self::assertSame(1, $hubA->broadcast('chat', 'chat.message', ['text' => 'hello']));

        self::assertSame(
            [['event' => 'chat.message', 'data' => ['text' => 'hello']]],
            $connA->events(),
        );
        $eventsBeforeReply = $connB->events();
        self::assertSame(
            [['event' => 'chat.message', 'data' => ['text' => 'hello']]],
            $eventsBeforeReply,
        );

        self::assertSame(1, $hubB->broadcast('chat', 'chat.message', ['text' => 'reply']));
        self::assertCount(2, $connA->events());
        self::assertCount(2, $connB->events());
        self::assertSame('reply', $connB->events()[1]['data']['text']);
    }

    #[Test]
    public function remoteBroadcastManyIsDeduplicatedPerConnection(): void
    {
        $broker = new InMemoryBroadcastBroker();
        $hubA = WebSocketHub::create(
            options: new HubOptions(allowAnonymous: true),
            bridge: new InMemoryBroadcastBridge($broker),
            nodeId: 'node-a',
        );
        $hubB = WebSocketHub::create(
            options: new HubOptions(allowAnonymous: true),
            bridge: new InMemoryBroadcastBridge($broker),
            nodeId: 'node-b',
        );
        $hubA->listen();
        $hubB->listen();

        $connA = new HubConnectionFixture();
        $connB = new HubConnectionFixture();
        self::assertTrue($hubA->join($connA->connection, 'alpha'));
        self::assertTrue($hubB->join($connB->connection, 'alpha'));
        self::assertTrue($hubB->join($connB->connection, 'beta'));

        self::assertSame(1, $hubA->broadcastMany(['alpha', 'beta'], 'multi', ['x' => 1]));
        self::assertSame(
            [['event' => 'multi', 'data' => ['x' => 1]]],
            $connA->events(),
        );
        self::assertSame(
            [['event' => 'multi', 'data' => ['x' => 1]]],
            $connB->events(),
        );
    }

    #[Test]
    public function remoteBroadcastAllReachesRoomsOnOtherWorker(): void
    {
        $broker = new InMemoryBroadcastBroker();
        $hubA = WebSocketHub::create(
            new HubOptions(broadcastChannel: 'all-channel', allowAnonymous: true),
            bridge: new InMemoryBroadcastBridge($broker),
            nodeId: 'node-a',
        );
        $hubB = WebSocketHub::create(
            new HubOptions(broadcastChannel: 'all-channel', allowAnonymous: true),
            bridge: new InMemoryBroadcastBridge($broker),
            nodeId: 'node-b',
        );
        $hubA->listen();
        $hubB->listen();

        $connB1 = new HubConnectionFixture();
        $connB2 = new HubConnectionFixture();
        self::assertTrue($hubB->join($connB1->connection, 'one'));
        self::assertTrue($hubB->join($connB2->connection, 'two'));

        self::assertSame(0, $hubA->broadcastAll('system.notice', ['down' => false]));
        self::assertSame(
            [['event' => 'system.notice', 'data' => ['down' => false]]],
            $connB1->events(),
        );
        self::assertSame(
            [['event' => 'system.notice', 'data' => ['down' => false]]],
            $connB2->events(),
        );
    }

    #[Test]
    public function malformedBridgeMessagesAreReportedAndIgnored(): void
    {
        $broker = new InMemoryBroadcastBroker();
        $bridgeA = new InMemoryBroadcastBridge($broker);
        $bridgeB = new InMemoryBroadcastBridge($broker);
        $hubA = WebSocketHub::create(options: new HubOptions(allowAnonymous: true), bridge: $bridgeA, nodeId: 'node-a');
        $hubB = WebSocketHub::create(options: new HubOptions(allowAnonymous: true), bridge: $bridgeB, nodeId: 'node-b');
        $errorsB = [];
        $hubB->onBridgeError(static function (Throwable $error, string $channel, string $message) use (&$errorsB): void {
            $errorsB[] = [$error->getMessage(), $channel, $message];
        });
        $hubA->listen();
        $hubB->listen();

        $connB = new HubConnectionFixture();
        self::assertTrue($hubB->join($connB->connection, 'chat'));

        $bridgeA->publish($hubA->getBroadcastChannel(), 'not-json');
        $bridgeA->publish($hubA->getBroadcastChannel(), '{"origin":"node-a","all":"bad"}');
        $bridgeA->publish(
            $hubA->getBroadcastChannel(),
            '{"origin":"node-a","all":false,"rooms":[123],"payload":"x"}',
        );

        self::assertCount(3, $errorsB);
        self::assertSame([], $connB->payloads());
    }

    #[Test]
    public function bridgePublishErrorsDoNotBreakLocalBroadcast(): void
    {
        $broker = new InMemoryBroadcastBroker();
        $bridge = new InMemoryBroadcastBridge($broker);
        $brokenBridge = new class ($bridge) implements \Renesans\WebSocket\Broadcast\PubSubBroadcastBridgeInterface {
            public function __construct(private readonly InMemoryBroadcastBridge $delegate)
            {
            }

            public function publish(string $channel, string $message): void
            {
                throw new \RuntimeException('broker unavailable');
            }

            public function subscribe(string $channel, callable $onMessage): void
            {
                $this->delegate->subscribe($channel, $onMessage);
            }
        };
        $hub = WebSocketHub::create(options: new HubOptions(allowAnonymous: true), bridge: $brokenBridge, nodeId: 'node');
        $errors = [];
        $hub->onBridgeError(static function (Throwable $error) use (&$errors): void {
            $errors[] = $error->getMessage();
        });
        $fixture = new HubConnectionFixture();
        self::assertTrue($hub->join($fixture->connection, 'chat'));

        self::assertSame(1, $hub->broadcast('chat', 'still-works', ['ok' => true]));
        self::assertSame(
            [['event' => 'still-works', 'data' => ['ok' => true]]],
            $fixture->events(),
        );
        self::assertSame(['broker unavailable'], $errors);
    }

    #[Test]
    public function redisBridgeUsesInjectedCallables(): void
    {
        $published = [];
        $subscriptions = [];
        $bridge = new RedisBroadcastBridge(
            static function (string $channel, string $message) use (&$published): void {
                $published[] = [$channel, $message];
            },
            static function (string $channel, callable $onMessage) use (&$subscriptions): void {
                $subscriptions[] = [$channel, $onMessage];
            },
        );

        $bridge->publish('chat', 'payload');
        self::assertSame([['chat', 'payload']], $published);

        $received = [];
        $bridge->subscribe('chat', static function (string $channel, string $message) use (&$received): bool {
            $received[] = [$channel, $message];

            return false;
        });
        self::assertCount(1, $subscriptions);
        self::assertSame('chat', $subscriptions[0][0]);
        $listener = $subscriptions[0][1];
        self::assertFalse($listener('chat', 'remote'));
        self::assertSame([['chat', 'remote']], $received);

        foreach ([
            static fn () => $bridge->publish('', 'x'),
            static fn () => $bridge->subscribe('', static function (): void {
            }),
        ] as $invalidCall) {
            try {
                $invalidCall();
                self::fail('Expected empty channel rejection');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
