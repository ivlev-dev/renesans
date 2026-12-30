<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Hub;

use JsonException;
use Renesans\Coroutine\Coroutine;
use Renesans\WebSocket\Internal\Utf8Validator;
use Renesans\WebSocket\WebSocketConnection;
use Throwable;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;

final class RoomManager
{
    private readonly HubOptions $options;

    private readonly PresenceStoreInterface $presence;

    /**
     * @var (callable(WebSocketConnection, string): bool)|null
     */
    private $authorizer;

    /**
     * @var list<callable(WebSocketConnection, string, string, array<string, mixed>): void>
     */
    private array $enterHooks = [];

    /**
     * @var list<callable(WebSocketConnection, string, string, array<string, mixed>): void>
     */
    private array $leaveHooks = [];

    /**
     * @var list<callable(WebSocketConnection, string, string, array<string, mixed>): void>
     */
    private array $updateHooks = [];

    /**
     * @var list<callable(WebSocketConnection, string, Throwable): void>
     */
    private array $deliveryErrorHooks = [];

    /**
     * @var array<string, array<int, array{connection: WebSocketConnection, participantId: string}>>
     */
    private array $rooms = [];

    /**
     * @var array<string, array<string, int>>
     */
    private array $roomParticipants = [];

    /**
     * @var array<int, array{connection: WebSocketConnection, participantId: string, rooms: array<string, true>}>
     */
    private array $connections = [];

    /**
     * @param (callable(WebSocketConnection, string): bool)|null $authorizer
     */
    public function __construct(
        ?HubOptions $options = null,
        ?PresenceStoreInterface $presence = null,
        ?callable $authorizer = null,
    ) {
        $this->options = $options ?? new HubOptions();
        $this->presence = $presence ?? new InMemoryPresenceStore();
        $this->authorizer = $authorizer;
    }

    public function getOptions(): HubOptions
    {
        return $this->options;
    }

    public function getPresenceStore(): PresenceStoreInterface
    {
        return $this->presence;
    }

    public function setAuthorizer(?callable $authorizer): self
    {
        $this->authorizer = $authorizer;

        return $this;
    }

    /**
     * @param callable(WebSocketConnection, string, string, array<string, mixed>): void $hook
     */
    public function onEnter(callable $hook): self
    {
        $this->enterHooks[] = $hook;

        return $this;
    }

    /**
     * @param callable(WebSocketConnection, string, string, array<string, mixed>): void $hook
     */
    public function onLeave(callable $hook): self
    {
        $this->leaveHooks[] = $hook;

        return $this;
    }

    /**
     * @param callable(WebSocketConnection, string, string, array<string, mixed>): void $hook
     */
    public function onPresenceUpdate(callable $hook): self
    {
        $this->updateHooks[] = $hook;

        return $this;
    }

    /**
     * @param callable(WebSocketConnection, string, Throwable): void $hook
     */
    public function onDeliveryError(callable $hook): self
    {
        $this->deliveryErrorHooks[] = $hook;

        return $this;
    }

    public function validateRoomName(string $room): void
    {
        if ($room === '' || \trim($room) === '') {
            throw new \InvalidArgumentException('Room name must not be empty');
        }

        if (\strlen($room) > $this->options->maxRoomNameBytes) {
            throw new \InvalidArgumentException(
                \sprintf('Room name must not exceed %d bytes', $this->options->maxRoomNameBytes),
            );
        }

        if (\preg_match('/[\x00-\x1F\x7F]/', $room) === 1) {
            throw new \InvalidArgumentException('Room name must not contain control characters');
        }
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function join(
        WebSocketConnection $connection,
        string $room,
        array $metadata = [],
        ?string $participantId = null,
    ): bool {
        $this->validateRoomName($room);
        $metadata = $this->validateMetadata($metadata);

        if ($connection->isClosed()) {
            $this->disconnect($connection);

            return false;
        }

        $this->pruneRoom($room);

        $connectionId = \spl_object_id($connection);
        $resolvedParticipantId = $this->resolveParticipantId($connection, $participantId);

        if ($resolvedParticipantId === null) {
            return false;
        }

        if (!$this->isAuthorized($connection, $room)) {
            return false;
        }

        $existing = $this->rooms[$room][$connectionId] ?? null;

        if ($existing !== null) {
            try {
                $current = $this->presenceMetadata($room, $resolvedParticipantId);
            } catch (Throwable $error) {
                $this->fireDeliveryError($connection, $resolvedParticipantId, $error);

                return false;
            }

            if ($current !== $metadata) {
                try {
                    $this->presence->update($room, $resolvedParticipantId, $metadata);
                } catch (Throwable $error) {
                    $this->fireDeliveryError($connection, $resolvedParticipantId, $error);

                    return false;
                }

                $this->firePresenceHooks(
                    $this->updateHooks,
                    $connection,
                    $room,
                    $resolvedParticipantId,
                    $metadata,
                );
            }

            return true;
        }

        $participantOwner = $this->roomParticipants[$room][$resolvedParticipantId] ?? null;

        if ($participantOwner !== null && $participantOwner !== $connectionId) {
            return false;
        }

        if (\count($this->rooms[$room] ?? []) >= $this->options->maxRoomSize) {
            return false;
        }

        if (!isset($this->rooms[$room]) && \count($this->rooms) >= $this->options->maxRooms) {
            $this->pruneClosed();

            if (\count($this->rooms) >= $this->options->maxRooms) {
                return false;
            }
        }

        if (
            isset($this->connections[$connectionId])
            && \count($this->connections[$connectionId]['rooms']) >= $this->options->maxRoomsPerConnection
        ) {
            return false;
        }

        try {
            if ($this->presenceHas($room, $resolvedParticipantId)) {
                return false;
            }

            $this->presence->join($room, $resolvedParticipantId, $metadata);
        } catch (Throwable $error) {
            $this->fireDeliveryError($connection, $resolvedParticipantId, $error);

            return false;
        }

        $this->rooms[$room][$connectionId] = [
            'connection' => $connection,
            'participantId' => $resolvedParticipantId,
        ];
        $this->roomParticipants[$room][$resolvedParticipantId] = $connectionId;

        if (!isset($this->connections[$connectionId])) {
            $this->connections[$connectionId] = [
                'connection' => $connection,
                'participantId' => $resolvedParticipantId,
                'rooms' => [],
            ];
        }

        $this->connections[$connectionId]['rooms'][$room] = true;

        $this->firePresenceHooks(
            $this->enterHooks,
            $connection,
            $room,
            $resolvedParticipantId,
            $metadata,
        );

        return true;
    }

    public function leave(WebSocketConnection $connection, string $room): bool
    {
        $this->validateRoomName($room);

        $connectionId = \spl_object_id($connection);
        $member = $this->rooms[$room][$connectionId] ?? null;

        if ($member === null) {
            return false;
        }

        $participantId = $member['participantId'];

        try {
            $metadata = $this->presence->snapshot($room)[$participantId] ?? [];
        } catch (Throwable $error) {
            $this->fireDeliveryError($connection, $participantId, $error);
            $metadata = [];
        }

        unset($this->rooms[$room][$connectionId]);

        if ($this->rooms[$room] === []) {
            unset($this->rooms[$room]);
        }

        if (($this->roomParticipants[$room][$participantId] ?? null) === $connectionId) {
            unset($this->roomParticipants[$room][$participantId]);

            if ($this->roomParticipants[$room] === []) {
                unset($this->roomParticipants[$room]);
            }
        }

        if (isset($this->connections[$connectionId])) {
            unset($this->connections[$connectionId]['rooms'][$room]);

            if ($this->connections[$connectionId]['rooms'] === []) {
                unset($this->connections[$connectionId]);
            }
        }

        try {
            $this->presence->leave($room, $participantId);
        } catch (Throwable $error) {
            $this->fireDeliveryError($connection, $participantId, $error);
        }

        $this->firePresenceHooks($this->leaveHooks, $connection, $room, $participantId, $metadata);

        return true;
    }

    public function leaveAll(WebSocketConnection $connection): int
    {
        $connectionId = \spl_object_id($connection);
        $rooms = \array_keys($this->connections[$connectionId]['rooms'] ?? []);
        $left = 0;

        foreach ($rooms as $room) {
            if ($this->leave($connection, $room)) {
                $left++;
            }
        }

        return $left;
    }

    public function disconnect(WebSocketConnection $connection): int
    {
        return $this->leaveAll($connection);
    }

    public function isMember(WebSocketConnection $connection, string $room): bool
    {
        $this->validateRoomName($room);
        $member = $this->rooms[$room][\spl_object_id($connection)] ?? null;

        if ($member === null) {
            return false;
        }

        if ($member['connection']->isClosed()) {
            $this->disconnect($member['connection']);

            return false;
        }

        return true;
    }

    /**
     * @return list<string>
     */
    public function roomsOf(WebSocketConnection $connection): array
    {
        if ($connection->isClosed()) {
            $this->disconnect($connection);

            return [];
        }

        return \array_keys($this->connections[\spl_object_id($connection)]['rooms'] ?? []);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function updatePresence(WebSocketConnection $connection, string $room, array $metadata): bool
    {
        $this->validateRoomName($room);
        $metadata = $this->validateMetadata($metadata);

        if ($connection->isClosed()) {
            $this->disconnect($connection);

            return false;
        }

        $connectionId = \spl_object_id($connection);
        $member = $this->rooms[$room][$connectionId] ?? null;

        if ($member === null) {
            return false;
        }

        $participantId = $member['participantId'];

        try {
            $current = $this->presenceMetadata($room, $participantId);
        } catch (Throwable $error) {
            $this->fireDeliveryError($connection, $participantId, $error);

            return false;
        }

        if ($current === $metadata) {
            return true;
        }

        try {
            $this->presence->update($room, $participantId, $metadata);
        } catch (Throwable $error) {
            $this->fireDeliveryError($connection, $participantId, $error);

            return false;
        }

        $this->firePresenceHooks($this->updateHooks, $connection, $room, $participantId, $metadata);

        return true;
    }

    /**
     * @return list<string>
     */
    public function rooms(): array
    {
        $this->pruneClosed();

        $names = [];

        foreach (\array_keys($this->rooms) as $room) {
            $names[] = (string) $room;
        }

        return $names;
    }

    /**
     * @return list<WebSocketConnection>
     */
    public function members(string $room): array
    {
        $this->validateRoomName($room);
        $this->pruneClosed();

        $members = [];

        foreach ($this->rooms[$room] ?? [] as $member) {
            if ($member['connection']->isClosed()) {
                $this->disconnect($member['connection']);

                continue;
            }

            $members[] = $member['connection'];
        }

        return $members;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function presence(string $room): array
    {
        $this->validateRoomName($room);
        $this->pruneClosed();

        try {
            return $this->presence->snapshot($room);
        } catch (Throwable) {
            return [];
        }
    }

    public function roomCount(): int
    {
        $this->pruneClosed();

        return \count($this->rooms);
    }

    public function connectionCount(): int
    {
        $this->pruneClosed();

        return \count($this->connections);
    }

    public function sendText(WebSocketConnection $connection, string $payload): bool
    {
        $this->assertTextPayload($payload);

        if ($connection->isClosed()) {
            $this->disconnect($connection);

            return false;
        }

        return $this->deliverOne($connection, $payload);
    }

    public function broadcastText(string $room, string $payload, ?WebSocketConnection $except = null): int
    {
        $this->validateRoomName($room);
        $this->assertTextPayload($payload);

        return $this->deliverTo([$room], $payload, $except);
    }

    /**
     * @param list<string> $rooms
     */
    public function broadcastTextMany(array $rooms, string $payload, ?WebSocketConnection $except = null): int
    {
        $unique = [];

        foreach ($rooms as $room) {
            $this->validateRoomName($room);
            $unique[$room] = true;
        }

        $this->assertTextPayload($payload);

        if ($unique === []) {
            return 0;
        }

        $roomList = [];

        foreach (\array_keys($unique) as $room) {
            $roomList[] = (string) $room;
        }

        return $this->deliverTo($roomList, $payload, $except);
    }

    public function broadcastTextAll(string $payload, ?WebSocketConnection $except = null): int
    {
        $this->assertTextPayload($payload);
        $this->pruneClosed();

        $roomList = [];

        foreach (\array_keys($this->rooms) as $room) {
            $roomList[] = (string) $room;
        }

        return $this->deliverTo($roomList, $payload, $except);
    }

    public function disconnectAll(): int
    {
        $connections = [];

        foreach ($this->connections as $state) {
            $connections[] = $state['connection'];
        }

        $removed = 0;

        foreach ($connections as $connection) {
            $removed += $this->disconnect($connection);
        }

        return $removed;
    }

    /**
     * @param list<string> $rooms
     */
    private function deliverTo(array $rooms, string $payload, ?WebSocketConnection $except): int
    {
        $seen = [];
        $connections = [];

        foreach ($rooms as $room) {
            foreach ($this->rooms[$room] ?? [] as $member) {
                $connection = $member['connection'];
                $connectionId = \spl_object_id($connection);

                if (isset($seen[$connectionId])) {
                    continue;
                }

                $seen[$connectionId] = true;

                if ($except !== null && $connection === $except) {
                    continue;
                }

                $connections[] = $connection;
            }
        }

        if ($connections === []) {
            return 0;
        }

        if (\count($connections) === 1 || Coroutine::getCurrent() === null) {
            $delivered = 0;

            foreach ($connections as $connection) {
                if ($this->deliverOne($connection, $payload)) {
                    $delivered++;
                }
            }

            return $delivered;
        }

        $futures = [];

        foreach ($connections as $connection) {
            $futures[] = async(fn (): bool => $this->deliverOne($connection, $payload));
        }

        $delivered = 0;

        foreach ($futures as $future) {
            try {
                if (await($future)) {
                    $delivered++;
                }
            } catch (Throwable $error) {
                \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
            }
        }

        return $delivered;
    }

    private function deliverOne(WebSocketConnection $connection, string $payload): bool
    {
        if ($connection->isClosed()) {
            $this->disconnect($connection);

            return false;
        }

        try {
            $connection->sendPrevalidatedText($payload);

            return true;
        } catch (Throwable $error) {
            $this->fireDeliveryError($connection, $payload, $error);

            if ($connection->isClosed()) {
                $this->disconnect($connection);
            }

            return false;
        }
    }

    private function presenceHas(string $room, string $participantId): bool
    {
        if ($this->presence instanceof PresenceLookupInterface) {
            return $this->presence->has($room, $participantId);
        }

        return \array_key_exists($participantId, $this->presence->snapshot($room));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function presenceMetadata(string $room, string $participantId): ?array
    {
        if ($this->presence instanceof PresenceLookupInterface) {
            return $this->presence->get($room, $participantId);
        }

        return $this->presence->snapshot($room)[$participantId] ?? null;
    }

    private function pruneRoom(string $room): void
    {
        $members = $this->rooms[$room] ?? null;

        if ($members === null) {
            return;
        }

        $closed = [];

        foreach ($members as $member) {
            if ($member['connection']->isClosed()) {
                $closed[] = $member['connection'];
            }
        }

        foreach ($closed as $connection) {
            $this->disconnect($connection);
        }
    }

    private function pruneClosed(): void
    {
        $closed = [];

        foreach ($this->connections as $state) {
            if ($state['connection']->isClosed()) {
                $closed[] = $state['connection'];
            }
        }

        foreach ($closed as $connection) {
            $this->disconnect($connection);
        }
    }

    private function resolveParticipantId(WebSocketConnection $connection, ?string $participantId): ?string
    {
        $connectionId = \spl_object_id($connection);
        $existing = $this->connections[$connectionId]['participantId'] ?? null;

        if ($participantId !== null) {
            $this->validateParticipantId($participantId);

            if ($existing !== null && $existing !== $participantId) {
                return null;
            }

            return $participantId;
        }

        if ($existing !== null) {
            return $existing;
        }

        $default = 'c' . \base_convert((string) $connectionId, 10, 36);
        $max = $this->options->maxParticipantIdBytes;

        if (\strlen($default) > $max) {
            $default = \substr(\hash('sha256', (string) $connectionId), 0, $max);
        }

        $this->validateParticipantId($default);

        return $default;
    }

    private function validateParticipantId(string $participantId): void
    {
        if ($participantId === '' || \trim($participantId) === '') {
            throw new \InvalidArgumentException('Participant id must not be empty');
        }

        if (\strlen($participantId) > $this->options->maxParticipantIdBytes) {
            throw new \InvalidArgumentException(
                \sprintf(
                    'Participant id must not exceed %d bytes',
                    $this->options->maxParticipantIdBytes,
                ),
            );
        }

        if (\preg_match('/[\x00-\x1F\x7F]/', $participantId) === 1) {
            throw new \InvalidArgumentException('Participant id must not contain control characters');
        }
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private function validateMetadata(array $metadata): array
    {
        if ($metadata === []) {
            return [];
        }

        try {
            $encoded = \json_encode(
                $metadata,
                \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES,
            );
        } catch (JsonException $error) {
            throw new \InvalidArgumentException('Presence metadata must be JSON-serializable', 0, $error);
        }

        if (\strlen($encoded) > $this->options->maxMetadataBytes) {
            throw new \InvalidArgumentException(
                \sprintf('Presence metadata must not exceed %d bytes', $this->options->maxMetadataBytes),
            );
        }

        return $metadata;
    }

    public function validateTextPayload(string $payload): void
    {
        if (!Utf8Validator::isValid($payload)) {
            throw new \InvalidArgumentException('Text payload must be valid UTF-8');
        }
    }

    private function assertTextPayload(string $payload): void
    {
        $this->validateTextPayload($payload);
    }

    private function isAuthorized(WebSocketConnection $connection, string $room): bool
    {
        if ($this->authorizer === null) {
            return $this->options->allowAnonymous;
        }

        try {
            return (bool) ($this->authorizer)($connection, $room);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param list<callable(WebSocketConnection, string, string, array<string, mixed>): void> $hooks
     * @param array<string, mixed> $metadata
     */
    private function firePresenceHooks(
        array $hooks,
        WebSocketConnection $connection,
        string $room,
        string $participantId,
        array $metadata,
    ): void {
        foreach ($hooks as $hook) {
            try {
                $hook($connection, $room, $participantId, $metadata);
            } catch (Throwable) {
                // WebSocket hook/callback failure must not break event dispatch.
            }
        }
    }

    private function fireDeliveryError(WebSocketConnection $connection, string $payload, Throwable $error): void
    {
        foreach ($this->deliveryErrorHooks as $hook) {
            try {
                $hook($connection, $payload, $error);
            } catch (Throwable) {
                // WebSocket hook/callback failure must not break event dispatch.
            }
        }
    }
}
