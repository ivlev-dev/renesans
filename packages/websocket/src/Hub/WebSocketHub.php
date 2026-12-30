<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Hub;

use JsonException;
use Renesans\WebSocket\Broadcast\ActiveSubscriptionBridgeInterface;
use Renesans\WebSocket\Broadcast\PubSubBroadcastBridgeInterface;
use Renesans\WebSocket\Exception\HubException;
use Renesans\WebSocket\Message;
use Renesans\WebSocket\WebSocketConnection;
use Renesans\WebSocket\WebSocketServer;
use Throwable;

final class WebSocketHub
{
    private const ENVELOPE_FLAGS = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES;

    private readonly RoomManager $rooms;

    private readonly ?PubSubBroadcastBridgeInterface $bridge;

    private readonly string $nodeId;

    private bool $listening = false;

    /**
     * @var list<callable(Throwable, string, string): void>
     */
    private array $bridgeErrorHooks = [];

    public function __construct(
        ?RoomManager $rooms = null,
        ?PubSubBroadcastBridgeInterface $bridge = null,
        ?string $nodeId = null,
    ) {
        $this->rooms = $rooms ?? new RoomManager();
        $this->bridge = $bridge;

        if ($nodeId === null) {
            $this->nodeId = \bin2hex(\random_bytes(8));
        } else {
            if ($nodeId === '' || \trim($nodeId) === '') {
                throw new \InvalidArgumentException('Node id must not be empty');
            }

            if (\strlen($nodeId) > 128) {
                throw new \InvalidArgumentException('Node id must not exceed 128 bytes');
            }

            if (\preg_match('/[\x00-\x1F\x7F]/', $nodeId) === 1) {
                throw new \InvalidArgumentException('Node id must not contain control characters');
            }

            $this->nodeId = $nodeId;
        }

        if ($this->rooms->getOptions()->presenceEvents) {
            $this->registerPresenceHooks();
        }
    }

    /**
     * @param (callable(WebSocketConnection, string): bool)|null $authorizer
     */
    public static function create(
        ?HubOptions $options = null,
        ?PresenceStoreInterface $presence = null,
        ?callable $authorizer = null,
        ?PubSubBroadcastBridgeInterface $bridge = null,
        ?string $nodeId = null,
    ): self {
        return new self(
            new RoomManager($options, $presence, $authorizer),
            $bridge,
            $nodeId,
        );
    }

    public function getRooms(): RoomManager
    {
        return $this->rooms;
    }

    public function getBridge(): ?PubSubBroadcastBridgeInterface
    {
        return $this->bridge;
    }

    public function getNodeId(): string
    {
        return $this->nodeId;
    }

    public function getBroadcastChannel(): string
    {
        return $this->rooms->getOptions()->broadcastChannel;
    }

    /**
     * @param callable(Throwable, string, string): void $hook
     */
    public function onBridgeError(callable $hook): self
    {
        $this->bridgeErrorHooks[] = $hook;

        return $this;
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
        return $this->rooms->join($connection, $room, $metadata, $participantId);
    }

    public function leave(WebSocketConnection $connection, string $room): bool
    {
        return $this->rooms->leave($connection, $room);
    }

    public function leaveAll(WebSocketConnection $connection): int
    {
        return $this->rooms->leaveAll($connection);
    }

    public function disconnect(WebSocketConnection $connection): int
    {
        return $this->rooms->disconnect($connection);
    }

    public function disconnectAll(): int
    {
        return $this->rooms->disconnectAll();
    }

    public function isMember(WebSocketConnection $connection, string $room): bool
    {
        return $this->rooms->isMember($connection, $room);
    }

    /**
     * @return list<string>
     */
    public function roomsOf(WebSocketConnection $connection): array
    {
        return $this->rooms->roomsOf($connection);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function updatePresence(WebSocketConnection $connection, string $room, array $metadata): bool
    {
        return $this->rooms->updatePresence($connection, $room, $metadata);
    }

    /**
     * @return list<string>
     */
    public function rooms(): array
    {
        return $this->rooms->rooms();
    }

    /**
     * @return list<WebSocketConnection>
     */
    public function members(string $room): array
    {
        return $this->rooms->members($room);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function presence(string $room): array
    {
        return $this->rooms->presence($room);
    }

    public function roomCount(): int
    {
        return $this->rooms->roomCount();
    }

    public function connectionCount(): int
    {
        return $this->rooms->connectionCount();
    }

    /**
     * Sends a JSON event to one connection. Returns false if the connection
     * is closed or the write failed; encoding errors throw InvalidArgumentException.
     */
    public function send(WebSocketConnection $connection, string $event, mixed $data = null): bool
    {
        return $this->sendMessage($connection, new HubMessage($event, $data));
    }

    public function sendMessage(WebSocketConnection $connection, HubMessage $message): bool
    {
        return $this->rooms->sendText($connection, $message->toJson());
    }

    public function sendRaw(WebSocketConnection $connection, string $payload): bool
    {
        return $this->rooms->sendText($connection, $payload);
    }

    public function broadcast(
        string $room,
        string $event,
        mixed $data = null,
        ?WebSocketConnection $except = null,
    ): int {
        $this->rooms->validateRoomName($room);
        $payload = (new HubMessage($event, $data))->toJson();
        $delivered = $this->rooms->broadcastText($room, $payload, $except);
        $this->publishEnvelope(false, [$room], $payload);

        return $delivered;
    }

    /**
     * @param list<string> $rooms
     */
    public function broadcastMany(
        array $rooms,
        string $event,
        mixed $data = null,
        ?WebSocketConnection $except = null,
    ): int {
        $roomList = $this->normalizeRoomList($rooms);
        $payload = (new HubMessage($event, $data))->toJson();

        if ($roomList === []) {
            return 0;
        }

        $delivered = $this->rooms->broadcastTextMany($roomList, $payload, $except);
        $this->publishEnvelope(false, $roomList, $payload);

        return $delivered;
    }

    public function broadcastAll(
        string $event,
        mixed $data = null,
        ?WebSocketConnection $except = null,
    ): int {
        $payload = (new HubMessage($event, $data))->toJson();
        $delivered = $this->rooms->broadcastTextAll($payload, $except);
        $this->publishEnvelope(true, [], $payload);

        return $delivered;
    }

    public function broadcastRaw(string $room, string $payload, ?WebSocketConnection $except = null): int
    {
        $this->rooms->validateRoomName($room);
        $this->rooms->validateTextPayload($payload);
        $delivered = $this->rooms->broadcastText($room, $payload, $except);
        $this->publishEnvelope(false, [$room], $payload);

        return $delivered;
    }

    /**
     * @param list<string> $rooms
     */
    public function broadcastRawMany(array $rooms, string $payload, ?WebSocketConnection $except = null): int
    {
        $roomList = $this->normalizeRoomList($rooms);
        $this->rooms->validateTextPayload($payload);

        if ($roomList === []) {
            return 0;
        }

        $delivered = $this->rooms->broadcastTextMany($roomList, $payload, $except);
        $this->publishEnvelope(false, $roomList, $payload);

        return $delivered;
    }

    public function broadcastRawAll(string $payload, ?WebSocketConnection $except = null): int
    {
        $this->rooms->validateTextPayload($payload);
        $delivered = $this->rooms->broadcastTextAll($payload, $except);
        $this->publishEnvelope(true, [], $payload);

        return $delivered;
    }

    public function listen(): void
    {
        if ($this->bridge === null) {
            throw new HubException('Cannot listen without a pub/sub broadcast bridge');
        }

        if (
            $this->listening
            && (
                !$this->bridge instanceof ActiveSubscriptionBridgeInterface
                || $this->bridge->hasActiveSubscription($this->getBroadcastChannel())
            )
        ) {
            return;
        }

        $this->listening = true;
        $channel = $this->getBroadcastChannel();

        try {
            $this->bridge->subscribe(
                $channel,
                function (string $receivedChannel, string $message): void {
                    $this->handleBridgeMessage($receivedChannel, $message);
                },
            );
        } catch (Throwable $error) {
            $this->listening = false;

            throw new HubException('Failed to subscribe to broadcast channel: ' . $error->getMessage(), 0, $error);
        }

        if (
            !$this->bridge instanceof ActiveSubscriptionBridgeInterface
            || !$this->bridge->hasActiveSubscription($channel)
        ) {
            $this->listening = false;
        }
    }

    public function isListening(): bool
    {
        if (!$this->listening || $this->bridge === null) {
            return false;
        }

        if ($this->bridge instanceof ActiveSubscriptionBridgeInterface) {
            return $this->bridge->hasActiveSubscription($this->getBroadcastChannel());
        }

        return true;
    }

    /**
     * Registers a WebSocketServer connection handler that runs the hub
     * lifecycle: onOpen, receive loop with onMessage, cleanup + onClose.
     *
     * @param callable(WebSocketConnection, Message, WebSocketHub): void $onMessage
     * @param (callable(WebSocketConnection, WebSocketHub): void)|null $onOpen
     * @param (callable(WebSocketConnection, WebSocketHub): void)|null $onClose
     */
    public function attach(
        WebSocketServer $server,
        callable $onMessage,
        ?callable $onOpen = null,
        ?callable $onClose = null,
        ?float $receiveTimeout = null,
    ): self {
        $server->onConnection(function (WebSocketConnection $connection) use (
            $onMessage,
            $onOpen,
            $onClose,
            $receiveTimeout,
        ): void {
            $this->serve($connection, $onMessage, $onOpen, $onClose, $receiveTimeout);
        });

        return $this;
    }

    /**
     * @param callable(WebSocketConnection, Message, WebSocketHub): void $onMessage
     * @param (callable(WebSocketConnection, WebSocketHub): void)|null $onOpen
     * @param (callable(WebSocketConnection, WebSocketHub): void)|null $onClose
     */
    public function serve(
        WebSocketConnection $connection,
        callable $onMessage,
        ?callable $onOpen = null,
        ?callable $onClose = null,
        ?float $receiveTimeout = null,
    ): void {
        try {
            if ($onOpen !== null) {
                $onOpen($connection, $this);
            }

            while (($message = $connection->receive($receiveTimeout)) !== null) {
                $onMessage($connection, $message, $this);
            }
        } finally {
            try {
                $this->rooms->disconnect($connection);
            } finally {
                if ($onClose !== null) {
                    $onClose($connection, $this);
                }
            }
        }
    }

    private function registerPresenceHooks(): void
    {
        $this->rooms->onEnter(function (
            WebSocketConnection $connection,
            string $room,
            string $participantId,
            array $metadata,
        ): void {
            unset($connection);
            $this->broadcastPresence('presence.join', $room, $participantId, $metadata);
        });
        $this->rooms->onLeave(function (
            WebSocketConnection $connection,
            string $room,
            string $participantId,
            array $metadata,
        ): void {
            unset($connection);
            $this->broadcastPresence('presence.leave', $room, $participantId, $metadata);
        });
        $this->rooms->onPresenceUpdate(function (
            WebSocketConnection $connection,
            string $room,
            string $participantId,
            array $metadata,
        ): void {
            unset($connection);
            $this->broadcastPresence('presence.update', $room, $participantId, $metadata);
        });
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function broadcastPresence(
        string $event,
        string $room,
        string $participantId,
        array $metadata,
    ): void {
        $this->broadcast($room, $event, [
            'room' => $room,
            'id' => $participantId,
            'metadata' => $metadata,
        ]);
    }

    /**
     * @param list<string> $rooms
     * @return list<string>
     */
    private function normalizeRoomList(array $rooms): array
    {
        $unique = [];

        foreach ($rooms as $room) {
            $this->rooms->validateRoomName($room);
            $unique[$room] = true;
        }

        $result = [];

        foreach (\array_keys($unique) as $room) {
            $result[] = (string) $room;
        }

        return $result;
    }

    /**
     * @param list<string> $rooms
     */
    private function publishEnvelope(bool $all, array $rooms, string $payload): void
    {
        if ($this->bridge === null) {
            return;
        }

        $channel = $this->getBroadcastChannel();

        try {
            $envelope = \json_encode([
                'v' => 1,
                'origin' => $this->nodeId,
                'all' => $all,
                'rooms' => $rooms,
                'payload' => $payload,
            ], self::ENVELOPE_FLAGS);
        } catch (JsonException $error) {
            $this->fireBridgeError($error, $channel, $payload);

            return;
        }

        try {
            $this->bridge->publish($channel, $envelope);
        } catch (Throwable $error) {
            $this->fireBridgeError($error, $channel, $envelope);
        }
    }

    private function handleBridgeMessage(string $channel, string $message): void
    {
        if ($channel !== $this->getBroadcastChannel()) {
            return;
        }

        try {
            $decoded = \json_decode($message, true, 512, \JSON_THROW_ON_ERROR);
        } catch (Throwable $error) {
            $this->fireBridgeError($error, $channel, $message);

            return;
        }

        if (!\is_array($decoded)) {
            $this->fireBridgeError(
                new HubException('Broadcast envelope must be a JSON object'),
                $channel,
                $message,
            );

            return;
        }

        $origin = $decoded['origin'] ?? null;
        $all = $decoded['all'] ?? null;
        $rooms = $decoded['rooms'] ?? null;
        $payload = $decoded['payload'] ?? null;

        if (!\is_string($origin) || !\is_bool($all) || !\is_array($rooms) || !\is_string($payload)) {
            $this->fireBridgeError(
                new HubException('Invalid broadcast envelope structure'),
                $channel,
                $message,
            );

            return;
        }

        if ($origin === $this->nodeId) {
            return;
        }

        $roomList = [];

        foreach ($rooms as $room) {
            if (!\is_string($room)) {
                $this->fireBridgeError(
                    new HubException('Broadcast envelope rooms must be strings'),
                    $channel,
                    $message,
                );

                return;
            }

            $roomList[] = $room;
        }

        try {
            if ($all) {
                $this->rooms->broadcastTextAll($payload);
            } else {
                $this->rooms->broadcastTextMany($roomList, $payload);
            }
        } catch (Throwable $error) {
            $this->fireBridgeError($error, $channel, $message);
        }
    }

    private function fireBridgeError(Throwable $error, string $channel, string $message): void
    {
        foreach ($this->bridgeErrorHooks as $hook) {
            try {
                $hook($error, $channel, $message);
            } catch (Throwable) {
                // WebSocket hook/callback failure must not break event dispatch.
            }
        }
    }
}
