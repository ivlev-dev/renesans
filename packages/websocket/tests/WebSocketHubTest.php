<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebSocket\Broadcast\PubSubBroadcastBridgeInterface;
use Renesans\WebSocket\Exception\HubException;
use Renesans\WebSocket\Hub\HubMessage;
use Renesans\WebSocket\Hub\HubOptions;
use Renesans\WebSocket\Hub\WebSocketHub;
use Renesans\WebSocket\Message;
use Renesans\WebSocket\Tests\Support\HubConnectionFixture;
use Renesans\WebSocket\WebSocketConnection;
use RuntimeException;

require_once __DIR__ . '/Support/ScriptedTransport.php';
require_once __DIR__ . '/Support/HubConnectionFixture.php';

final class WebSocketHubTest extends TestCase
{
    #[Test]
    public function encodesAndDecodesHubMessages(): void
    {
        $message = new HubMessage('welcome', ['id' => 1, 'name' => 'Иван']);
        $json = $message->toJson();

        self::assertSame('{"event":"welcome","data":{"id":1,"name":"Иван"}}', $json);

        $decoded = HubMessage::fromJson($json);
        self::assertSame('welcome', $decoded->event);
        self::assertSame(['id' => 1, 'name' => 'Иван'], $decoded->data);
        self::assertSame($json, HubMessage::fromMessage(Message::text($json))->toJson());

        self::assertSame('{"event":"ping","data":null}', (new HubMessage('ping'))->toJson());
        self::assertNull(HubMessage::fromJson('{"event":"ping"}')->data);
        self::assertNull(HubMessage::fromJson('{"event":"ping","data":null}')->data);
    }

    #[Test]
    public function preservesEmptyJsonObjectsAndNestedContainerTypes(): void
    {
        $emptyObject = HubMessage::fromJson('{"event":"x","data":{}}');
        self::assertSame('{"event":"x","data":{}}', $emptyObject->toJson());

        $nestedJson = '{"event":"x","data":{"empty":{},"list":[],"nested":{"child":{}}}}';
        $nested = HubMessage::fromJson($nestedJson);
        self::assertSame($nestedJson, $nested->toJson());
        self::assertSame(
            '{"event":"x","data":{"empty":{},"list":[],"nested":{"child":{}}}}',
            HubMessage::fromMessage(Message::text($nestedJson))->toJson(),
        );
    }

    #[Test]
    public function rejectsInvalidHubMessages(): void
    {
        $invalidFactories = [
            static fn (): HubMessage => new HubMessage(''),
            static fn (): HubMessage => new HubMessage("bad\nevent"),
            static fn (): HubMessage => new HubMessage(\str_repeat('e', 129)),
            static fn (): HubMessage => HubMessage::fromJson('not-json'),
            static fn (): HubMessage => HubMessage::fromJson('[1,2]'),
            static fn (): HubMessage => HubMessage::fromJson('{"data":1}'),
            static fn (): HubMessage => HubMessage::fromJson('{"event":""}'),
            static fn (): HubMessage => HubMessage::fromJson('{"event":123}'),
            static fn (): HubMessage => HubMessage::fromMessage(Message::binary('x')),
        ];

        foreach ($invalidFactories as $factory) {
            try {
                $factory();
                self::fail('Expected invalid hub message rejection');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            (new HubMessage('data', ['bad' => \NAN]))->toJson();
            self::fail('Expected invalid JSON data rejection');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function sendsAndBroadcastsJsonAndRawPayloads(): void
    {
        $hub = WebSocketHub::create(new HubOptions(allowAnonymous: true));
        $a = new HubConnectionFixture();
        $b = new HubConnectionFixture();
        $c = new HubConnectionFixture();

        self::assertTrue($hub->join($a->connection, 'chat', ['name' => 'A'], 'u1'));
        self::assertTrue($hub->join($b->connection, 'chat', ['name' => 'B'], 'u2'));
        self::assertTrue($hub->join($c->connection, 'other', ['name' => 'C'], 'u3'));

        self::assertTrue($hub->send($a->connection, 'direct', ['x' => 1]));
        self::assertSame(
            [['event' => 'direct', 'data' => ['x' => 1]]],
            $a->events(),
        );

        self::assertSame(2, $hub->broadcast('chat', 'chat.message', ['text' => 'hi']));
        self::assertSame(
            [
                ['event' => 'direct', 'data' => ['x' => 1]],
                ['event' => 'chat.message', 'data' => ['text' => 'hi']],
            ],
            $a->events(),
        );
        self::assertSame(
            [['event' => 'chat.message', 'data' => ['text' => 'hi']]],
            $b->events(),
        );
        self::assertSame([], $c->events());

        self::assertSame(1, $hub->broadcast('chat', 'skip', null, $a->connection));
        self::assertCount(2, $b->events());

        self::assertSame(3, $hub->broadcastMany(['chat', 'other', 'chat'], 'multi', 1));
        self::assertCount(3, $a->events());
        self::assertCount(3, $b->events());
        self::assertCount(1, $c->events());

        self::assertSame(3, $hub->broadcastAll('all', null));
        self::assertCount(4, $a->events());
        self::assertCount(4, $b->events());
        self::assertCount(2, $c->events());

        self::assertSame(2, $hub->broadcastRaw('chat', 'raw-text'));
        self::assertContains('raw-text', $a->payloads());
        self::assertContains('raw-text', $b->payloads());

        self::assertSame(3, $hub->broadcastRawMany(['chat', 'other'], 'raw-many'));
        self::assertContains('raw-many', $c->payloads());

        self::assertSame(3, $hub->broadcastRawAll('raw-all'));
        self::assertContains('raw-all', $c->payloads());

        self::assertTrue($hub->sendRaw($a->connection, 'raw-direct'));
        self::assertContains('raw-direct', $a->payloads());
        self::assertTrue($hub->sendMessage($a->connection, new HubMessage('via-object', [1, 2])));
        $payloads = $a->payloads();
        self::assertSame('{"event":"via-object","data":[1,2]}', $payloads[\count($payloads) - 1]);
    }

    #[Test]
    public function sendAndBroadcastErrorsDoNotBreakTheHub(): void
    {
        $hub = WebSocketHub::create(new HubOptions(allowAnonymous: true));
        $healthy = new HubConnectionFixture();
        $broken = new HubConnectionFixture();
        $closed = new HubConnectionFixture();

        self::assertTrue($hub->join($healthy->connection, 'chat'));
        self::assertTrue($hub->join($broken->connection, 'chat'));
        self::assertTrue($hub->join($closed->connection, 'chat'));

        $broken->transport->writeError = new RuntimeException('write failed');
        $closed->transport->closed = true;

        self::assertFalse($hub->send($broken->connection, 'direct'));
        self::assertFalse($hub->send($closed->connection, 'direct'));
        self::assertTrue($hub->send($healthy->connection, 'direct', 'ok'));

        self::assertSame(1, $hub->broadcast('chat', 'broadcast'));
        self::assertSame(
            [
                ['event' => 'direct', 'data' => 'ok'],
                ['event' => 'broadcast', 'data' => null],
            ],
            $healthy->events(),
        );
        self::assertFalse($hub->isMember($closed->connection, 'chat'));
        self::assertFalse($hub->isMember($broken->connection, 'chat'));
    }

    #[Test]
    public function presenceEventsAreBroadcastWhenEnabled(): void
    {
        $hub = WebSocketHub::create(new HubOptions(presenceEvents: true, allowAnonymous: true));
        $a = new HubConnectionFixture();
        $b = new HubConnectionFixture();

        self::assertTrue($hub->join($a->connection, 'chat', ['name' => 'Alice'], 'u1'));
        self::assertSame(
            [
                [
                    'event' => 'presence.join',
                    'data' => ['room' => 'chat', 'id' => 'u1', 'metadata' => ['name' => 'Alice']],
                ],
            ],
            $a->events(),
        );

        self::assertTrue($hub->join($b->connection, 'chat', ['name' => 'Bob'], 'u2'));
        self::assertCount(2, $a->events());
        self::assertCount(1, $b->events());
        self::assertSame(
            ['room' => 'chat', 'id' => 'u2', 'metadata' => ['name' => 'Bob']],
            $b->events()[0]['data'],
        );

        self::assertTrue($hub->updatePresence($a->connection, 'chat', ['name' => 'Alice 2']));
        $updatesA = $a->eventsNamed('presence.update');
        $updatesB = $b->eventsNamed('presence.update');
        self::assertCount(1, $updatesA);
        self::assertCount(1, $updatesB);
        self::assertSame(
            ['room' => 'chat', 'id' => 'u1', 'metadata' => ['name' => 'Alice 2']],
            $updatesA[0]['data'],
        );

        $bBeforeLeave = \count($b->events());
        self::assertTrue($hub->leave($b->connection, 'chat'));
        self::assertCount($bBeforeLeave, $b->events());
        $leaves = $a->eventsNamed('presence.leave');
        self::assertCount(1, $leaves);
        self::assertSame('u2', $leaves[0]['data']['id']);
    }

    #[Test]
    public function presenceEventsAreDisabledByDefault(): void
    {
        $hub = WebSocketHub::create(new HubOptions(allowAnonymous: true));
        $fixture = new HubConnectionFixture();

        self::assertTrue($hub->join($fixture->connection, 'chat', ['name' => 'Alice'], 'u1'));
        self::assertSame([], $fixture->payloads());
        self::assertSame(['u1' => ['name' => 'Alice']], $hub->presence('chat'));
    }

    #[Test]
    public function createPassesAuthorizerAndDelegatesRoomOperations(): void
    {
        $hub = WebSocketHub::create(
            options: new HubOptions(maxRoomSize: 2),
            authorizer: static fn (WebSocketConnection $connection, string $room): bool => $room !== 'locked',
        );
        $a = new HubConnectionFixture();
        $b = new HubConnectionFixture();

        self::assertFalse($hub->join($a->connection, 'locked'));
        self::assertTrue($hub->join($a->connection, 'chat', [], 'u1'));
        self::assertTrue($hub->join($b->connection, 'chat', [], 'u2'));
        self::assertTrue($hub->isMember($a->connection, 'chat'));
        self::assertSame(['chat'], $hub->roomsOf($a->connection));
        self::assertSame(['chat'], $hub->rooms());
        self::assertSame([$a->connection, $b->connection], $hub->members('chat'));
        self::assertSame(1, $hub->roomCount());
        self::assertSame(2, $hub->connectionCount());
        self::assertSame(['u1' => [], 'u2' => []], $hub->presence('chat'));
        self::assertSame(2, $hub->disconnectAll());
        self::assertSame(0, $hub->connectionCount());
        self::assertSame([], $hub->rooms());
        self::assertNotSame('', $hub->getNodeId());
        self::assertNull($hub->getBridge());
        self::assertInstanceOf(HubOptions::class, $hub->getRooms()->getOptions());
    }

    #[Test]
    public function listenRequiresBridgeAndRecoversAfterSubscribeFailure(): void
    {
        $hub = WebSocketHub::create(new HubOptions(allowAnonymous: true));

        try {
            $hub->listen();
            self::fail('Expected missing bridge error');
        } catch (HubException $error) {
            self::assertStringContainsString('bridge', $error->getMessage());
        }

        $attempts = 0;
        $bridge = new class ($attempts) implements PubSubBroadcastBridgeInterface {
            public function __construct(private int &$attempts)
            {
            }

            public function publish(string $channel, string $message): void
            {
            }

            public function subscribe(string $channel, callable $onMessage): void
            {
                $this->attempts++;

                throw new RuntimeException('subscribe failed');
            }
        };
        $hubWithBridge = WebSocketHub::create(bridge: $bridge);
        self::assertFalse($hubWithBridge->isListening());

        try {
            $hubWithBridge->listen();
            self::fail('Expected subscribe failure');
        } catch (HubException $error) {
            self::assertStringContainsString('subscribe failed', $error->getMessage());
        }

        self::assertSame(1, $attempts);
        self::assertFalse($hubWithBridge->isListening());

        $blockingAttempts = 0;
        $blockingBridge = new class ($blockingAttempts) implements PubSubBroadcastBridgeInterface {
            public function __construct(private int &$attempts)
            {
            }

            public function publish(string $channel, string $message): void
            {
            }

            public function subscribe(string $channel, callable $onMessage): void
            {
                $this->attempts++;
            }
        };
        $blockingHub = WebSocketHub::create(bridge: $blockingBridge);
        $blockingHub->listen();
        self::assertSame(1, $blockingAttempts);
        self::assertFalse($blockingHub->isListening());
        $blockingHub->listen();
        self::assertSame(2, $blockingAttempts);
    }

    #[Test]
    public function serveRunsLifecycleAndDisconnectsOnEnd(): void
    {
        $hub = WebSocketHub::create(new HubOptions(allowAnonymous: true));
        $fixture = new HubConnectionFixture();
        $events = [];

        $hub->serve(
            $fixture->connection,
            onMessage: static function (WebSocketConnection $connection, Message $message, WebSocketHub $hub) use (
                &$events,
            ): void {
                $events[] = ['message', $message->payload];
            },
            onOpen: static function (WebSocketConnection $connection, WebSocketHub $hub) use (&$events): void {
                $events[] = ['open', $hub->join($connection, 'chat', [], 'u1')];
            },
            onClose: static function (WebSocketConnection $connection, WebSocketHub $hub) use (&$events): void {
                $events[] = ['close', $hub->isMember($connection, 'chat')];
            },
        );

        self::assertSame([['open', true], ['close', false]], $events);
        self::assertSame([], $hub->rooms());
        self::assertSame([], $hub->presence('chat'));
        self::assertTrue($fixture->connection->isClosed());
    }

    #[Test]
    public function validatesNodeIdAndEmptyRoomLists(): void
    {
        foreach (['', ' ', "bad\nnode", \str_repeat('n', 129)] as $nodeId) {
            try {
                new WebSocketHub(nodeId: $nodeId);
                self::fail('Expected invalid node id rejection');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $hub = WebSocketHub::create(new HubOptions(allowAnonymous: true));
        self::assertSame(0, $hub->broadcastMany([], 'event', null));
        self::assertSame(0, $hub->broadcastRawMany([], 'raw'));

        try {
            $hub->broadcastMany([], 'bad', ['x' => \NAN]);
            self::fail('Expected invalid data rejection');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }
}
