# Пакет `renesans/websocket`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\WebSocket`, `Renesans\WebSocket\Broadcast`, `Renesans\WebSocket\Exception`, `Renesans\WebSocket\Hub`. Публичных типов: 27.

## `Renesans\WebSocket\Broadcast\ActiveSubscriptionBridgeInterface`

**interface** · namespace `Renesans\WebSocket\Broadcast`

**Methods**

- `public function hasActiveSubscription(string $channel): bool`

## `Renesans\WebSocket\Broadcast\InMemoryBroadcastBridge`

**final class** · namespace `Renesans\WebSocket\Broadcast`

- Реализует: `Renesans\WebSocket\Broadcast\ActiveSubscriptionBridgeInterface`, `Renesans\WebSocket\Broadcast\PubSubBroadcastBridgeInterface`

**Methods**

- `public function __construct(Renesans\WebSocket\Broadcast\InMemoryBroadcastBroker $broker = new \Renesans\WebSocket\Broadcast\InMemoryBroadcastBroker(...))`
- `public function close(): void`
- `public function getBroker(): Renesans\WebSocket\Broadcast\InMemoryBroadcastBroker`
- `public function hasActiveSubscription(string $channel): bool`
- `public function publish(string $channel, string $message): void`
- `public function subscribe(string $channel, callable $onMessage): void`

## `Renesans\WebSocket\Broadcast\InMemoryBroadcastBroker`

**final class** · namespace `Renesans\WebSocket\Broadcast`

In-process pub/sub fan-out shared by InMemoryBroadcastBridge instances. Messages are delivered synchronously to every listener (including the publisher's listeners), which mirrors Redis PUBLISH/SUBSCRIBE behavior; WebSocketHub filters its own origin to avoid duplicate delivery.

**Methods**

- `public function publish(string $channel, string $message): void`
- `public function subscribe(string $channel, callable $onMessage): int`
- `public function subscriberCount(string $channel): int`
- `public function unsubscribe(string $channel, int $subscriptionId): void`

## `Renesans\WebSocket\Broadcast\PubSubBroadcastBridgeInterface`

**interface** · namespace `Renesans\WebSocket\Broadcast`

Minimal pub/sub abstraction for multi-worker WebSocket broadcasts. The interface intentionally does not depend on Redis: callers can wrap RedisClient, another broker or an in-memory loopback implementation.

**Methods**

- `public function publish(string $channel, string $message): void`
- `public function subscribe(string $channel, callable $onMessage): void` — Subscribes to a channel. Implementations may block while listening (for example Redis SUBSCRIBE) or return immediately after registering a listener (in-memory loopback). Returning false from the listener should stop a blocking subscription when supported by the backend.

## `Renesans\WebSocket\Broadcast\RedisBroadcastBridge`

**final class** · namespace `Renesans\WebSocket\Broadcast`

Adapter for Redis (or any other) pub/sub using callables, so this package does not require renesans/redis. Typical wiring: new RedisBroadcastBridge( static fn (string $channel, string $message) =&gt; $client-&gt;publish($channel, $message), static fn (string $channel, callable $onMessage) =&gt; $client-&gt;subscribe( \[$channel\], static fn (string $channel, string $message): mixed =&gt; $onMessage($channel, $message), ), ) Required optional dependency for that wiring: renesans/redis.

- Реализует: `Renesans\WebSocket\Broadcast\PubSubBroadcastBridgeInterface`

**Methods**

- `public function __construct(callable $publisher, callable $subscriber)`
- `public function publish(string $channel, string $message): void`
- `public function subscribe(string $channel, callable $onMessage): void`

## `Renesans\WebSocket\CloseCode`

**final enum** · namespace `Renesans\WebSocket`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly int $value`
- `public readonly string $name`

**Methods**

- `public static function assertValid(int $code): void`
- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function isValid(int $code): bool`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\WebSocket\Exception\ConnectionClosedException`

**final class** · namespace `Renesans\WebSocket\Exception`

- Наследует: `Renesans\WebSocket\Exception\WebSocketException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebSocket\Exception\HandshakeException`

**final class** · namespace `Renesans\WebSocket\Exception`

- Наследует: `Renesans\WebSocket\Exception\WebSocketException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebSocket\Exception\HubException`

**class** · namespace `Renesans\WebSocket\Exception`

- Наследует: `Renesans\WebSocket\Exception\WebSocketException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebSocket\Exception\MessageTooBigException`

**final class** · namespace `Renesans\WebSocket\Exception`

- Наследует: `Renesans\WebSocket\Exception\ProtocolException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Message too big', ?Throwable $previous = null)`

## `Renesans\WebSocket\Exception\ProtocolException`

**class** · namespace `Renesans\WebSocket\Exception`

- Наследует: `Renesans\WebSocket\Exception\WebSocketException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = '', int $closeCode = 1002, ?Throwable $previous = null)`
- `public function getCloseCode(): int`

## `Renesans\WebSocket\Exception\TimeoutException`

**final class** · namespace `Renesans\WebSocket\Exception`

- Наследует: `Renesans\WebSocket\Exception\WebSocketException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebSocket\Exception\WebSocketException`

**class** · namespace `Renesans\WebSocket\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebSocket\Hub\HubMessage`

**final class** · namespace `Renesans\WebSocket\Hub`

**Properties**

- `public readonly mixed $data`
- `public readonly string $event`

**Methods**

- `public function __construct(string $event, mixed $data = null)`
- `public static function fromJson(string $json): Renesans\WebSocket\Hub\HubMessage`
- `public static function fromMessage(Renesans\WebSocket\Message $message): Renesans\WebSocket\Hub\HubMessage`
- `public function toJson(): string`

## `Renesans\WebSocket\Hub\HubOptions`

**final class** · namespace `Renesans\WebSocket\Hub`

**Properties**

- `public readonly bool $allowAnonymous`
- `public readonly bool $presenceEvents`
- `public readonly int $maxMetadataBytes`
- `public readonly int $maxParticipantIdBytes`
- `public readonly int $maxRoomNameBytes`
- `public readonly int $maxRoomSize`
- `public readonly int $maxRooms`
- `public readonly int $maxRoomsPerConnection`
- `public readonly string $broadcastChannel`

**Methods**

- `public function __construct(int $maxRoomsPerConnection = 32, int $maxRoomSize = 1000, int $maxRooms = 10000, int $maxRoomNameBytes = 128, int $maxParticipantIdBytes = 128, int $maxMetadataBytes = 8192, bool $presenceEvents = false, string $broadcastChannel = 'renesans:websocket:broadcast', bool $allowAnonymous = false)`

## `Renesans\WebSocket\Hub\InMemoryPresenceStore`

**final class** · namespace `Renesans\WebSocket\Hub`

- Реализует: `Renesans\WebSocket\Hub\PresenceLookupInterface`, `Renesans\WebSocket\Hub\PresenceStoreInterface`

**Methods**

- `public function get(string $room, string $participantId): ?array`
- `public function has(string $room, string $participantId): bool`
- `public function join(string $room, string $participantId, array $metadata = []): void`
- `public function leave(string $room, string $participantId): void`
- `public function snapshot(string $room): array`
- `public function update(string $room, string $participantId, array $metadata): void`

## `Renesans\WebSocket\Hub\PresenceLookupInterface`

**interface** · namespace `Renesans\WebSocket\Hub`

**Methods**

- `public function get(string $room, string $participantId): ?array`
- `public function has(string $room, string $participantId): bool`

## `Renesans\WebSocket\Hub\PresenceStoreInterface`

**interface** · namespace `Renesans\WebSocket\Hub`

Room presence storage. Implementations may be backed by shared storage (for example Redis) to expose presence across multiple workers.

**Methods**

- `public function join(string $room, string $participantId, array $metadata = []): void` — Adds or replaces a participant in a room. Duplicate participant ids must collapse into a single entry.
- `public function leave(string $room, string $participantId): void`
- `public function snapshot(string $room): array` — Returns an immutable snapshot of the room: participant id =&gt; metadata.
- `public function update(string $room, string $participantId, array $metadata): void` — Updates metadata of an existing participant. Implementations should behave like join() if the participant is not present yet.

## `Renesans\WebSocket\Hub\RoomManager`

**final class** · namespace `Renesans\WebSocket\Hub`

**Methods**

- `public function __construct(?Renesans\WebSocket\Hub\HubOptions $options = null, ?Renesans\WebSocket\Hub\PresenceStoreInterface $presence = null, ?callable $authorizer = null)`
- `public function broadcastText(string $room, string $payload, ?Renesans\WebSocket\WebSocketConnection $except = null): int`
- `public function broadcastTextAll(string $payload, ?Renesans\WebSocket\WebSocketConnection $except = null): int`
- `public function broadcastTextMany(array $rooms, string $payload, ?Renesans\WebSocket\WebSocketConnection $except = null): int`
- `public function connectionCount(): int`
- `public function disconnect(Renesans\WebSocket\WebSocketConnection $connection): int`
- `public function disconnectAll(): int`
- `public function getOptions(): Renesans\WebSocket\Hub\HubOptions`
- `public function getPresenceStore(): Renesans\WebSocket\Hub\PresenceStoreInterface`
- `public function isMember(Renesans\WebSocket\WebSocketConnection $connection, string $room): bool`
- `public function join(Renesans\WebSocket\WebSocketConnection $connection, string $room, array $metadata = [], ?string $participantId = null): bool`
- `public function leave(Renesans\WebSocket\WebSocketConnection $connection, string $room): bool`
- `public function leaveAll(Renesans\WebSocket\WebSocketConnection $connection): int`
- `public function members(string $room): array`
- `public function onDeliveryError(callable $hook): Renesans\WebSocket\Hub\RoomManager`
- `public function onEnter(callable $hook): Renesans\WebSocket\Hub\RoomManager`
- `public function onLeave(callable $hook): Renesans\WebSocket\Hub\RoomManager`
- `public function onPresenceUpdate(callable $hook): Renesans\WebSocket\Hub\RoomManager`
- `public function presence(string $room): array`
- `public function roomCount(): int`
- `public function rooms(): array`
- `public function roomsOf(Renesans\WebSocket\WebSocketConnection $connection): array`
- `public function sendText(Renesans\WebSocket\WebSocketConnection $connection, string $payload): bool`
- `public function setAuthorizer(?callable $authorizer): Renesans\WebSocket\Hub\RoomManager`
- `public function updatePresence(Renesans\WebSocket\WebSocketConnection $connection, string $room, array $metadata): bool`
- `public function validateRoomName(string $room): void`
- `public function validateTextPayload(string $payload): void`

## `Renesans\WebSocket\Hub\WebSocketHub`

**final class** · namespace `Renesans\WebSocket\Hub`

**Methods**

- `public function __construct(?Renesans\WebSocket\Hub\RoomManager $rooms = null, ?Renesans\WebSocket\Broadcast\PubSubBroadcastBridgeInterface $bridge = null, ?string $nodeId = null)`
- `public function attach(Renesans\WebSocket\WebSocketServer $server, callable $onMessage, ?callable $onOpen = null, ?callable $onClose = null, ?float $receiveTimeout = null): Renesans\WebSocket\Hub\WebSocketHub` — Registers a WebSocketServer connection handler that runs the hub lifecycle: onOpen, receive loop with onMessage, cleanup + onClose.
- `public function broadcast(string $room, string $event, mixed $data = null, ?Renesans\WebSocket\WebSocketConnection $except = null): int`
- `public function broadcastAll(string $event, mixed $data = null, ?Renesans\WebSocket\WebSocketConnection $except = null): int`
- `public function broadcastMany(array $rooms, string $event, mixed $data = null, ?Renesans\WebSocket\WebSocketConnection $except = null): int`
- `public function broadcastRaw(string $room, string $payload, ?Renesans\WebSocket\WebSocketConnection $except = null): int`
- `public function broadcastRawAll(string $payload, ?Renesans\WebSocket\WebSocketConnection $except = null): int`
- `public function broadcastRawMany(array $rooms, string $payload, ?Renesans\WebSocket\WebSocketConnection $except = null): int`
- `public function connectionCount(): int`
- `public static function create(?Renesans\WebSocket\Hub\HubOptions $options = null, ?Renesans\WebSocket\Hub\PresenceStoreInterface $presence = null, ?callable $authorizer = null, ?Renesans\WebSocket\Broadcast\PubSubBroadcastBridgeInterface $bridge = null, ?string $nodeId = null): Renesans\WebSocket\Hub\WebSocketHub`
- `public function disconnect(Renesans\WebSocket\WebSocketConnection $connection): int`
- `public function disconnectAll(): int`
- `public function getBridge(): ?Renesans\WebSocket\Broadcast\PubSubBroadcastBridgeInterface`
- `public function getBroadcastChannel(): string`
- `public function getNodeId(): string`
- `public function getRooms(): Renesans\WebSocket\Hub\RoomManager`
- `public function isListening(): bool`
- `public function isMember(Renesans\WebSocket\WebSocketConnection $connection, string $room): bool`
- `public function join(Renesans\WebSocket\WebSocketConnection $connection, string $room, array $metadata = [], ?string $participantId = null): bool`
- `public function leave(Renesans\WebSocket\WebSocketConnection $connection, string $room): bool`
- `public function leaveAll(Renesans\WebSocket\WebSocketConnection $connection): int`
- `public function listen(): void`
- `public function members(string $room): array`
- `public function onBridgeError(callable $hook): Renesans\WebSocket\Hub\WebSocketHub`
- `public function presence(string $room): array`
- `public function roomCount(): int`
- `public function rooms(): array`
- `public function roomsOf(Renesans\WebSocket\WebSocketConnection $connection): array`
- `public function send(Renesans\WebSocket\WebSocketConnection $connection, string $event, mixed $data = null): bool` — Sends a JSON event to one connection. Returns false if the connection is closed or the write failed; encoding errors throw InvalidArgumentException.
- `public function sendMessage(Renesans\WebSocket\WebSocketConnection $connection, Renesans\WebSocket\Hub\HubMessage $message): bool`
- `public function sendRaw(Renesans\WebSocket\WebSocketConnection $connection, string $payload): bool`
- `public function serve(Renesans\WebSocket\WebSocketConnection $connection, callable $onMessage, ?callable $onOpen = null, ?callable $onClose = null, ?float $receiveTimeout = null): void`
- `public function updatePresence(Renesans\WebSocket\WebSocketConnection $connection, string $room, array $metadata): bool`

## `Renesans\WebSocket\Message`

**final class** · namespace `Renesans\WebSocket`

**Properties**

- `public readonly Renesans\WebSocket\Opcode $opcode`
- `public readonly string $payload`

**Methods**

- `public function __construct(Renesans\WebSocket\Opcode $opcode, string $payload)`
- `public static function binary(string $data): Renesans\WebSocket\Message`
- `public function isBinary(): bool`
- `public function isText(): bool`
- `public static function text(string $text): Renesans\WebSocket\Message`

## `Renesans\WebSocket\Opcode`

**final enum** · namespace `Renesans\WebSocket`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly int $value`
- `public readonly string $name`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public function isControl(): bool`
- `public function isData(): bool`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\WebSocket\WebSocketClient`

**final class** · namespace `Renesans\WebSocket`

**Methods**

- `public static function connect(string $url, array $headers = [], ?Renesans\WebSocket\WebSocketOptions $options = null, ?float $timeout = null): Renesans\WebSocket\WebSocketConnection`

## `Renesans\WebSocket\WebSocketClientFactory`

**final class** · namespace `Renesans\WebSocket`

**Methods**

- `public function __construct(?Renesans\WebSocket\WebSocketOptions $options = null, ?float $timeout = null)`
- `public function connect(string $url, array $headers = [], ?Renesans\WebSocket\WebSocketOptions $options = null, ?float $timeout = null): Renesans\WebSocket\WebSocketConnection`
- `public function getOptions(): ?Renesans\WebSocket\WebSocketOptions`
- `public function getTimeout(): ?float`

## `Renesans\WebSocket\WebSocketConnection`

**final class** · namespace `Renesans\WebSocket`

**Methods**

- `public function close(int $code = 1000, string $reason = ''): void`
- `public function getRemoteAddress(): ?string`
- `public function getRequest(): ?Psr\Http\Message\ServerRequestInterface`
- `public function getSubprotocol(): ?string`
- `public function isClosed(): bool`
- `public function ping(string $payload = ''): void`
- `public function pong(string $payload = ''): void`
- `public function receive(?float $timeout = null): ?Renesans\WebSocket\Message`
- `public function send(Renesans\WebSocket\Message $message): void`
- `public function sendBinary(string $data): void`
- `public function sendPrevalidatedText(string $text): void`
- `public function sendText(string $text): void`

## `Renesans\WebSocket\WebSocketOptions`

**final class** · namespace `Renesans\WebSocket`

**Properties**

- `public readonly ?array $allowedOrigins`
- `public readonly ?float $writeTimeout`
- `public readonly ?string $tlsCaFile`
- `public readonly ?string $tlsPeerName`
- `public readonly array $subprotocols`
- `public readonly bool $autoPong`
- `public readonly bool $tlsAllowSelfSigned`
- `public readonly bool $tlsVerifyPeer`
- `public readonly bool $tlsVerifyPeerName`
- `public readonly int $maxFrameBytes`
- `public readonly int $maxMessageBytes`

**Methods**

- `public function __construct(int $maxFrameBytes = 1048576, int $maxMessageBytes = 16777216, array $subprotocols = [], bool $autoPong = true, ?array $allowedOrigins = null, bool $tlsVerifyPeer = true, bool $tlsVerifyPeerName = true, ?string $tlsCaFile = null, ?string $tlsPeerName = null, bool $tlsAllowSelfSigned = false, ?float $writeTimeout = 1.0)`

## `Renesans\WebSocket\WebSocketServer`

**final class** · namespace `Renesans\WebSocket`

- Реализует: `Renesans\Http\UpgradeHandlerInterface`

**Methods**

- `public function __construct(Renesans\WebSocket\WebSocketOptions $options = new \Renesans\WebSocket\WebSocketOptions(...))`
- `public function attach(Renesans\Http\HttpServer $http): Renesans\WebSocket\WebSocketServer`
- `public function getOptions(): Renesans\WebSocket\WebSocketOptions`
- `public function handleUpgrade(Psr\Http\Message\ServerRequestInterface $request, Renesans\Http\UpgradeContext $context): Psr\Http\Message\ResponseInterface` — Middleware-aware handshake handler. Runs inside HttpServer's PSR-15 pipeline, so global middleware can reject or modify the upgrade request before the 101 response is sent.
- `public function onConnection(callable $handler): Renesans\WebSocket\WebSocketServer`
- `public function onHandshake(callable $handler): Renesans\WebSocket\WebSocketServer` — Registers a pre-upgrade validator/authenticator. Return a response (for example 401 or 403) to reject the handshake before the 101 response is sent; return null to allow it.

