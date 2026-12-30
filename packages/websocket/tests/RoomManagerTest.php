<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebSocket\Hub\HubOptions;
use Renesans\WebSocket\Hub\InMemoryPresenceStore;
use Renesans\WebSocket\Hub\RoomManager;
use Renesans\WebSocket\Tests\Support\HubConnectionFixture;
use Renesans\WebSocket\WebSocketConnection;
use RuntimeException;

require_once __DIR__ . '/Support/ScriptedTransport.php';
require_once __DIR__ . '/Support/HubConnectionFixture.php';

final class RoomManagerTest extends TestCase
{
    #[Test]
    public function joinsLeavesAndBroadcastsOnlyToRoomMembers(): void
    {
        $manager = new RoomManager(new HubOptions(allowAnonymous: true));
        $a = new HubConnectionFixture();
        $b = new HubConnectionFixture();
        $c = new HubConnectionFixture();

        self::assertTrue($manager->join($a->connection, 'room-1'));
        self::assertTrue($manager->join($b->connection, 'room-1'));
        self::assertTrue($manager->join($c->connection, 'room-2'));

        self::assertSame(['room-1', 'room-2'], $manager->rooms());
        self::assertSame(2, $manager->roomCount());
        self::assertTrue($manager->isMember($a->connection, 'room-1'));
        self::assertFalse($manager->isMember($a->connection, 'room-2'));
        self::assertSame([$a->connection, $b->connection], $manager->members('room-1'));

        self::assertSame(2, $manager->broadcastText('room-1', 'hello'));
        self::assertSame(['hello'], $a->payloads());
        self::assertSame(['hello'], $b->payloads());
        self::assertSame([], $c->payloads());

        self::assertSame(1, $manager->broadcastText('room-1', 'skip', $a->connection));
        self::assertSame(['hello'], $a->payloads());
        self::assertSame(['hello', 'skip'], $b->payloads());

        self::assertTrue($manager->leave($a->connection, 'room-1'));
        self::assertFalse($manager->leave($a->connection, 'room-1'));
        self::assertFalse($manager->isMember($a->connection, 'room-1'));
        self::assertSame(1, $manager->broadcastText('room-1', 'after-leave'));
        self::assertSame(['hello'], $a->payloads());
        self::assertSame(['hello', 'skip', 'after-leave'], $b->payloads());
    }

    #[Test]
    public function broadcastManyAndAllDeduplicateConnections(): void
    {
        $manager = new RoomManager(new HubOptions(allowAnonymous: true));
        $a = new HubConnectionFixture();
        $b = new HubConnectionFixture();
        $c = new HubConnectionFixture();

        self::assertTrue($manager->join($a->connection, 'alpha'));
        self::assertTrue($manager->join($a->connection, 'beta'));
        self::assertTrue($manager->join($b->connection, 'beta'));
        self::assertTrue($manager->join($c->connection, 'gamma'));

        self::assertSame(2, $manager->broadcastTextMany(['alpha', 'beta', 'alpha'], 'many'));
        self::assertSame(['many'], $a->payloads());
        self::assertSame(['many'], $b->payloads());
        self::assertSame([], $c->payloads());

        self::assertSame(3, $manager->broadcastTextAll('all'));
        self::assertSame(['many', 'all'], $a->payloads());
        self::assertSame(['many', 'all'], $b->payloads());
        self::assertSame(['all'], $c->payloads());

        self::assertSame(0, $manager->broadcastTextMany([], 'none'));
    }

    #[Test]
    public function leaveAllAndDisconnectCleanUpMembershipAndPresence(): void
    {
        $manager = new RoomManager(new HubOptions(allowAnonymous: true));
        $fixture = new HubConnectionFixture();
        $other = new HubConnectionFixture();

        self::assertTrue($manager->join($fixture->connection, 'alpha', ['name' => 'Alice'], 'u1'));
        self::assertTrue($manager->join($fixture->connection, 'beta', ['name' => 'Alice'], 'u1'));
        self::assertTrue($manager->join($other->connection, 'alpha', ['name' => 'Bob'], 'u2'));
        self::assertSame(['alpha', 'beta'], $manager->roomsOf($fixture->connection));
        self::assertSame(2, $manager->connectionCount());

        self::assertSame(2, $manager->leaveAll($fixture->connection));
        self::assertSame([], $manager->roomsOf($fixture->connection));
        self::assertSame(['alpha'], $manager->rooms());
        self::assertSame(['u2' => ['name' => 'Bob']], $manager->presence('alpha'));
        self::assertSame([], $manager->presence('beta'));
        self::assertSame(1, $manager->connectionCount());

        self::assertSame(1, $manager->disconnect($other->connection));
        self::assertSame([], $manager->rooms());
        self::assertSame([], $manager->presence('alpha'));
        self::assertSame(0, $manager->connectionCount());
    }

    #[Test]
    public function enforcesConnectionRoomSizeAndTotalRoomLimits(): void
    {
        $manager = new RoomManager(new HubOptions(
            maxRoomsPerConnection: 1,
            maxRoomSize: 1,
            maxRooms: 2,
            allowAnonymous: true,
        ));
        $c1 = new HubConnectionFixture();
        $c2 = new HubConnectionFixture();
        $c3 = new HubConnectionFixture();
        $c4 = new HubConnectionFixture();

        self::assertTrue($manager->join($c1->connection, 'room-a'));
        self::assertFalse($manager->join($c1->connection, 'room-b'), 'maxRoomsPerConnection');

        self::assertFalse($manager->join($c2->connection, 'room-a'), 'maxRoomSize');
        self::assertTrue($manager->join($c2->connection, 'room-b'));

        self::assertFalse($manager->join($c3->connection, 'room-c'), 'maxRooms');

        self::assertTrue($manager->leave($c1->connection, 'room-a'));
        self::assertTrue($manager->join($c3->connection, 'room-a'));
        self::assertFalse($manager->join($c4->connection, 'room-c'), 'maxRooms after reuse');
        self::assertSame(2, $manager->roomCount());
    }

    #[Test]
    public function rejectsJoinsWhenAuthorizerDeniesOrThrows(): void
    {
        $manager = new RoomManager(
            authorizer: static fn (WebSocketConnection $connection, string $room): bool => $room !== 'forbidden',
        );
        $fixture = new HubConnectionFixture();

        self::assertFalse($manager->join($fixture->connection, 'forbidden'));
        self::assertFalse($manager->isMember($fixture->connection, 'forbidden'));
        self::assertSame([], $manager->presence('forbidden'));

        self::assertTrue($manager->join($fixture->connection, 'allowed'));
        self::assertSame(['allowed'], $manager->rooms());

        $manager->setAuthorizer(static function (): bool {
            throw new RuntimeException('authorizer failed');
        });
        self::assertFalse($manager->join($fixture->connection, 'another'));
        self::assertSame(['allowed'], $manager->rooms());
    }

    #[Test]
    public function authorizerIsNotCalledForInvalidRoomNames(): void
    {
        $called = false;
        $manager = new RoomManager(
            authorizer: static function () use (&$called): bool {
                $called = true;

                return true;
            },
        );

        $this->expectException(\InvalidArgumentException::class);

        try {
            $manager->join(new HubConnectionFixture()->connection, '');
        } finally {
            self::assertFalse($called);
        }
    }

    #[Test]
    public function presenceDeduplicatesRepeatedJoinsAndFiresHooks(): void
    {
        $manager = new RoomManager(new HubOptions(allowAnonymous: true));
        $log = [];
        $manager->onEnter(static function (
            WebSocketConnection $connection,
            string $room,
            string $participantId,
            array $metadata,
        ) use (&$log): void {
            $log[] = ['enter', $room, $participantId, $metadata];
        });
        $manager->onPresenceUpdate(static function (
            WebSocketConnection $connection,
            string $room,
            string $participantId,
            array $metadata,
        ) use (&$log): void {
            $log[] = ['update', $room, $participantId, $metadata];
        });
        $manager->onLeave(static function (
            WebSocketConnection $connection,
            string $room,
            string $participantId,
            array $metadata,
        ) use (&$log): void {
            $log[] = ['leave', $room, $participantId, $metadata];
        });

        $fixture = new HubConnectionFixture();
        $other = new HubConnectionFixture();

        self::assertTrue($manager->join($fixture->connection, 'chat', ['name' => 'Alice'], 'u1'));
        self::assertTrue($manager->join($fixture->connection, 'chat', ['name' => 'Alice'], 'u1'));
        self::assertSame(
            ['u1' => ['name' => 'Alice']],
            $manager->presence('chat'),
        );
        self::assertCount(1, $log);
        self::assertSame('enter', $log[0][0]);

        self::assertTrue($manager->join($fixture->connection, 'chat', ['name' => 'Alice 2'], 'u1'));
        self::assertSame(['u1' => ['name' => 'Alice 2']], $manager->presence('chat'));
        self::assertCount(2, $log);
        self::assertSame('update', $log[1][0]);

        self::assertTrue($manager->updatePresence($fixture->connection, 'chat', ['name' => 'Alice 3']));
        self::assertTrue($manager->updatePresence($fixture->connection, 'chat', ['name' => 'Alice 3']));
        self::assertCount(3, $log);
        self::assertSame('update', $log[2][0]);

        self::assertFalse($manager->join($other->connection, 'chat', ['name' => 'Duplicate'], 'u1'));
        self::assertFalse($manager->isMember($other->connection, 'chat'));
        self::assertSame(['u1' => ['name' => 'Alice 3']], $manager->presence('chat'));

        self::assertTrue($manager->leave($fixture->connection, 'chat'));
        self::assertSame([], $manager->presence('chat'));
        self::assertCount(4, $log);
        self::assertSame('leave', $log[3][0]);
        self::assertSame(['name' => 'Alice 3'], $log[3][3]);
    }

    #[Test]
    public function hookExceptionsAreIsolatedFromManagerState(): void
    {
        $manager = new RoomManager(new HubOptions(allowAnonymous: true));
        $received = false;
        $manager->onEnter(static function (): void {
            throw new RuntimeException('hook failed');
        });
        $manager->onEnter(static function () use (&$received): void {
            $received = true;
        });
        $manager->onLeave(static function (): void {
            throw new RuntimeException('hook failed');
        });

        $fixture = new HubConnectionFixture();

        self::assertTrue($manager->join($fixture->connection, 'chat'));
        self::assertTrue($received);
        self::assertTrue($manager->leave($fixture->connection, 'chat'));
        self::assertFalse($manager->isMember($fixture->connection, 'chat'));
    }

    #[Test]
    public function closedConnectionsAreSkippedAndRemovedFromRooms(): void
    {
        $manager = new RoomManager(new HubOptions(allowAnonymous: true));
        $live = new HubConnectionFixture();
        $closed = new HubConnectionFixture();

        self::assertTrue($manager->join($live->connection, 'chat', ['name' => 'Live'], 'live'));
        self::assertTrue($manager->join($closed->connection, 'chat', ['name' => 'Closed'], 'closed'));
        $closed->transport->closed = true;

        self::assertSame(1, $manager->broadcastText('chat', 'hello'));
        self::assertSame(['hello'], $live->payloads());
        self::assertSame([], $closed->payloads());
        self::assertFalse($manager->isMember($closed->connection, 'chat'));
        self::assertSame(['live' => ['name' => 'Live']], $manager->presence('chat'));
        self::assertSame([$live->connection], $manager->members('chat'));
    }

    #[Test]
    public function writeErrorsAreIsolatedAndReportedWithoutBreakingBroadcast(): void
    {
        $manager = new RoomManager(new HubOptions(allowAnonymous: true));
        $a = new HubConnectionFixture();
        $b = new HubConnectionFixture();
        $broken = new HubConnectionFixture();

        $manager->join($a->connection, 'chat');
        $manager->join($b->connection, 'chat');
        $manager->join($broken->connection, 'chat');

        $broken->transport->writeError = new RuntimeException('backpressure');
        $errors = [];
        $manager->onDeliveryError(static function (
            WebSocketConnection $connection,
            string $payload,
            \Throwable $error,
        ) use (&$errors, $broken): void {
            $errors[] = [$connection === $broken->connection, $payload, $error->getMessage()];
        });

        self::assertSame(2, $manager->broadcastText('chat', 'first'));
        self::assertSame(['first'], $a->payloads());
        self::assertSame(['first'], $b->payloads());
        self::assertSame([], $broken->payloads());
        self::assertSame([['1', 'first', 'backpressure']], \array_map(
            static fn (array $entry): array => [(string) $entry[0], $entry[1], $entry[2]],
            $errors,
        ));
        self::assertFalse($manager->isMember($broken->connection, 'chat'));

        self::assertSame(2, $manager->broadcastText('chat', 'second'));
        self::assertCount(1, $errors);
        self::assertFalse($manager->sendText($broken->connection, 'direct'));
        self::assertSame(1, \count($errors));
        self::assertTrue($manager->sendText($a->connection, 'direct'));
        self::assertSame(['first', 'second', 'direct'], $a->payloads());
    }

    #[Test]
    public function validatesRoomNamesParticipantIdsMetadataAndPayloads(): void
    {
        $manager = new RoomManager(new HubOptions(
            maxRoomNameBytes: 8,
            maxParticipantIdBytes: 8,
            maxMetadataBytes: 32,
        ));
        $fixture = new HubConnectionFixture();

        foreach (['', '   ', "bad\nroom", 'too-long-room'] as $room) {
            try {
                $manager->join($fixture->connection, $room);
                self::fail('Expected room validation failure for: ' . \var_export($room, true));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['', ' ', "bad\nid", 'too-long-id'] as $participantId) {
            try {
                $manager->join($fixture->connection, 'chat', [], $participantId);
                self::fail('Expected participant validation failure for: ' . \var_export($participantId, true));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            $manager->join($fixture->connection, 'chat', ['n' => \INF]);
            self::fail('Expected non-serializable metadata rejection');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $manager->join($fixture->connection, 'chat', ['large' => \str_repeat('x', 64)]);
            self::fail('Expected metadata size rejection');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame([], $manager->rooms());

        try {
            $manager->broadcastText('chat', "\xFF");
            self::fail('Expected invalid UTF-8 rejection');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $manager->sendText($fixture->connection, "\xFF");
            self::fail('Expected invalid UTF-8 rejection');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $manager->leave($fixture->connection, '');
            self::fail('Expected invalid room name rejection');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $manager->presence('');
            self::fail('Expected invalid room name rejection');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function rejectsChangingParticipantIdForSameConnection(): void
    {
        $manager = new RoomManager(new HubOptions(allowAnonymous: true));
        $fixture = new HubConnectionFixture();

        self::assertTrue($manager->join($fixture->connection, 'alpha', [], 'u1'));
        self::assertFalse($manager->join($fixture->connection, 'beta', [], 'u2'));
        self::assertTrue($manager->join($fixture->connection, 'beta', [], 'u1'));
        self::assertSame(['alpha', 'beta'], $manager->roomsOf($fixture->connection));
    }

    #[Test]
    public function validatesHubOptions(): void
    {
        $invalid = [
            static fn (): HubOptions => new HubOptions(maxRoomsPerConnection: 0),
            static fn (): HubOptions => new HubOptions(maxRoomSize: 0),
            static fn (): HubOptions => new HubOptions(maxRooms: 0),
            static fn (): HubOptions => new HubOptions(maxRoomNameBytes: 0),
            static fn (): HubOptions => new HubOptions(maxParticipantIdBytes: 0),
            static fn (): HubOptions => new HubOptions(maxMetadataBytes: 0),
            static fn (): HubOptions => new HubOptions(broadcastChannel: ''),
            static fn (): HubOptions => new HubOptions(broadcastChannel: \str_repeat('x', 257)),
            static fn (): HubOptions => new HubOptions(broadcastChannel: "bad\nchannel"),
        ];

        foreach ($invalid as $factory) {
            try {
                $factory();
                self::fail('Expected invalid HubOptions rejection');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $options = new HubOptions();
        self::assertSame(32, $options->maxRoomsPerConnection);
        self::assertFalse($options->presenceEvents);
        self::assertFalse($options->allowAnonymous);
    }

    #[Test]
    public function rejectsJoinsWithoutAuthorizerByDefaultAndAllowsExplicitAnonymousMode(): void
    {
        $fixture = new HubConnectionFixture();
        $closed = new RoomManager(new HubOptions());
        self::assertFalse($closed->join($fixture->connection, 'chat'));
        self::assertFalse($closed->isMember($fixture->connection, 'chat'));
        self::assertSame([], $closed->rooms());

        $anonymous = new RoomManager(new HubOptions(allowAnonymous: true));
        self::assertTrue($anonymous->join($fixture->connection, 'chat'));
        self::assertTrue($anonymous->isMember($fixture->connection, 'chat'));

        $withAuthorizer = new RoomManager(
            new HubOptions(allowAnonymous: true),
            authorizer: static fn (WebSocketConnection $connection, string $room): bool => $room === 'allowed',
        );
        $other = new HubConnectionFixture();
        self::assertFalse($withAuthorizer->join($other->connection, 'denied'));
        self::assertTrue($withAuthorizer->join($other->connection, 'allowed'));
    }

    #[Test]
    public function sharedPresenceStoreRejectsDuplicateParticipantAcrossManagers(): void
    {
        $store = new InMemoryPresenceStore();
        $first = new RoomManager(new HubOptions(allowAnonymous: true), $store);
        $second = new RoomManager(new HubOptions(allowAnonymous: true), $store);
        $a = new HubConnectionFixture();
        $b = new HubConnectionFixture();

        self::assertTrue($first->join($a->connection, 'chat', ['name' => 'Alice'], 'u1'));
        self::assertFalse($second->join($b->connection, 'chat', ['name' => 'Mallory'], 'u1'));
        self::assertFalse($second->isMember($b->connection, 'chat'));
        self::assertSame(['u1' => ['name' => 'Alice']], $store->snapshot('chat'));

        self::assertTrue($first->leave($a->connection, 'chat'));
        self::assertTrue($second->join($b->connection, 'chat', ['name' => 'Bob'], 'u1'));
        self::assertSame(['u1' => ['name' => 'Bob']], $store->snapshot('chat'));
    }

    #[Test]
    public function presenceStoreFailuresAreIsolatedAndLeaveHookStillRuns(): void
    {
        $store = new class () implements \Renesans\WebSocket\Hub\PresenceStoreInterface {
            public bool $failJoin = true;
            public bool $failLeave = false;
            public bool $failUpdate = false;
            /** @var array<string, array<string, array<string, mixed>>> */
            private array $rooms = [];

            public function join(string $room, string $participantId, array $metadata = []): void
            {
                if ($this->failJoin) {
                    throw new RuntimeException('store join failed');
                }
                $this->rooms[$room][$participantId] = $metadata;
            }

            public function update(string $room, string $participantId, array $metadata): void
            {
                if ($this->failUpdate) {
                    throw new RuntimeException('store update failed');
                }
                $this->rooms[$room][$participantId] = $metadata;
            }

            public function leave(string $room, string $participantId): void
            {
                if ($this->failLeave) {
                    throw new RuntimeException('store leave failed');
                }
                unset($this->rooms[$room][$participantId]);
            }

            public function snapshot(string $room): array
            {
                return $this->rooms[$room] ?? [];
            }
        };
        $manager = new RoomManager(new HubOptions(allowAnonymous: true), $store);
        $fixture = new HubConnectionFixture();
        $errors = [];
        $leftHooks = [];
        $manager->onDeliveryError(static function ($connection, string $payload, \Throwable $error) use (&$errors): void {
            $errors[] = $error->getMessage();
        });
        $manager->onLeave(static function ($connection, string $room, string $participantId) use (&$leftHooks): void {
            $leftHooks[] = [$room, $participantId];
        });

        self::assertFalse($manager->join($fixture->connection, 'chat', [], 'u1'));
        self::assertFalse($manager->isMember($fixture->connection, 'chat'));
        self::assertSame(['store join failed'], $errors);

        $store->failJoin = false;
        self::assertTrue($manager->join($fixture->connection, 'chat', ['name' => 'Alice'], 'u1'));
        $store->failUpdate = true;
        self::assertFalse($manager->updatePresence($fixture->connection, 'chat', ['name' => 'Bob']));
        self::assertSame(['u1' => ['name' => 'Alice']], $manager->presence('chat'));
        self::assertTrue($manager->isMember($fixture->connection, 'chat'));

        $store->failLeave = true;
        self::assertTrue($manager->leave($fixture->connection, 'chat'));
        self::assertFalse($manager->isMember($fixture->connection, 'chat'));
        self::assertSame([['chat', 'u1']], $leftHooks);
        self::assertContains('store leave failed', $errors);
    }

    #[Test]
    public function customPresenceStoreIsUsed(): void
    {
        $store = new InMemoryPresenceStore();
        $manager = new RoomManager(new HubOptions(allowAnonymous: true), $store);
        $fixture = new HubConnectionFixture();

        self::assertTrue($manager->join($fixture->connection, 'chat', ['role' => 'admin'], 'u1'));
        self::assertSame(['u1' => ['role' => 'admin']], $store->snapshot('chat'));
        self::assertSame(['u1' => ['role' => 'admin']], $manager->presence('chat'));

        self::assertTrue($manager->updatePresence($fixture->connection, 'chat', ['role' => 'guest']));
        self::assertSame(['u1' => ['role' => 'guest']], $store->snapshot('chat'));

        self::assertTrue($manager->leave($fixture->connection, 'chat'));
        self::assertSame([], $store->snapshot('chat'));
    }
}
