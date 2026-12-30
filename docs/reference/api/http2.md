# Пакет `renesans/http2`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Http2`, `Renesans\Http2\Connection`, `Renesans\Http2\Exception`, `Renesans\Http2\Hpack`, `Renesans\Http2\Server`. Публичных типов: 43.

## `Renesans\Http2\ConnectionPreface`

**final class** · namespace `Renesans\Http2`

**Cases / Constants**

- `public const string BYTES = 'PRI * HTTP/2.0

SM

'`

## `Renesans\Http2\Connection\ConnectionCore`

**final class** · namespace `Renesans\Http2\Connection`

Aggregated shared HTTP/2 connection-layer state: role policy, SETTINGS, stream registry, flow control, header block assembly and priority storage.

**Properties**

- `public readonly Renesans\Http2\Connection\FlowControl $flow`
- `public readonly Renesans\Http2\Connection\HeaderBlockAssembler $headers`
- `public readonly Renesans\Http2\Connection\PriorityStore $priorities`
- `public readonly Renesans\Http2\Connection\Role $role`
- `public readonly Renesans\Http2\Connection\SettingsState $settings`
- `public readonly Renesans\Http2\Connection\StreamRegistry $streams`

**Methods**

- `public function __construct(Renesans\Http2\Connection\Role $role, Renesans\Http2\Settings $localSettings = new \Renesans\Http2\Settings(...), array $extraSettings = [], ?callable $extensionValidator = null, ?Renesans\Http2\Connection\FlowControlConfig $flowConfig = null, ?Renesans\Http2\Settings $initialPeerSettings = null, int $maxContinuationFrames = 32, int $maxPriorityEntries = Renesans\Http2\Connection\PriorityStore::DEFAULT_MAX_ENTRIES)`

## `Renesans\Http2\Connection\ConnectionError`

**final class** · namespace `Renesans\Http2\Connection`

Shared HTTP/2 connection or stream error carrying the wire error code.

- Наследует: `Renesans\Http2\Exception\Http2Exception`
- Реализует: `Stringable`, `Throwable`

**Properties**

- `public readonly ?int $streamId`
- `public readonly Renesans\Http2\ErrorCode $errorCode`
- `public readonly bool $streamError`

**Methods**

- `public function __construct(Renesans\Http2\ErrorCode $errorCode, string $message = '', ?int $streamId = null, bool $streamError = false, ?Throwable $previous = null)`
- `public static function connection(Renesans\Http2\ErrorCode $errorCode, string $message, ?Throwable $previous = null): Renesans\Http2\Connection\ConnectionError`
- `public function isConnectionError(): bool`
- `public static function stream(int $streamId, Renesans\Http2\ErrorCode $errorCode, string $message, ?Throwable $previous = null): Renesans\Http2\Connection\ConnectionError`

## `Renesans\Http2\Connection\FlowControl`

**final class** · namespace `Renesans\Http2\Connection`

Shared HTTP/2 connection and stream flow-control windows, WINDOW\_UPDATE credit accounting and withheld-credit ledger.

**Cases / Constants**

- `public const int MAX_WINDOW = 2147483647`

**Methods**

- `public function __construct(Renesans\Http2\Connection\FlowControlConfig $config)`
- `public function applyPeerInitialWindowSize(int $newInitialWindowSize, array $streams): void` — Applies a peer SETTINGS\_INITIAL\_WINDOW\_SIZE change to all active streams.
- `public function availableSend(Renesans\Http2\Connection\Stream $stream, int $maxFrameSize): int`
- `public function clearStreamCredit(int $streamId): int`
- `public function clearWithheldStreamCredits(): void`
- `public function connectionPendingReceiveCredit(): int`
- `public function connectionReceiveWindow(): int`
- `public function connectionSendWindow(): int`
- `public function consumeSend(Renesans\Http2\Connection\Stream $stream, int $bytes): void`
- `public function creditConnection(int $bytes, bool $force = false, bool $backpressured = false): ?int`
- `public function creditStream(Renesans\Http2\Connection\Stream $stream, int $bytes, bool $force = false, bool $backpressured = false): ?int`
- `public function discardStreamCredit(Renesans\Http2\Connection\Stream $stream): void`
- `public function flushConnectionReceiveCredit(bool $force = false, bool $backpressured = false): ?int`
- `public function flushStreamReceiveCredit(Renesans\Http2\Connection\Stream $stream, bool $force = false, bool $backpressured = false): ?int`
- `public function localInitialWindowSize(): int`
- `public function peerInitialWindowSize(): int`
- `public function receiveConnection(int $flowLength): void`
- `public function receiveStream(Renesans\Http2\Connection\Stream $stream, int $flowLength): bool`
- `public function releaseStreamCredit(int $streamId, int $bytes): int`
- `public function tryAddConnectionSendWindow(int $increment): bool`
- `public function tryAddStreamSendWindow(Renesans\Http2\Connection\Stream $stream, int $increment): bool`
- `public function withheldStreamCreditFor(int $streamId): int`
- `public function withheldStreamCredits(): array`
- `public function withholdStreamCredit(int $streamId, int $bytes): void`

## `Renesans\Http2\Connection\FlowControlConfig`

**final readonly class** · namespace `Renesans\Http2\Connection`

Per-connection flow-control thresholds and initial windows.

**Properties**

- `public readonly int $connectionCreditLowWatermark`
- `public readonly int $connectionCreditThreshold`
- `public readonly int $connectionReceiveWindow`
- `public readonly int $connectionSendWindow`
- `public readonly int $localInitialWindowSize`
- `public readonly int $peerInitialWindowSize`
- `public readonly int $streamCreditLowWatermark`
- `public readonly int $streamCreditThreshold`

**Methods**

- `public function __construct(int $localInitialWindowSize = 65535, int $peerInitialWindowSize = 65535, int $connectionSendWindow = 65535, int $connectionReceiveWindow = 65535, int $connectionCreditThreshold = 16384, int $connectionCreditLowWatermark = 0, int $streamCreditThreshold = 16384, int $streamCreditLowWatermark = 0)`

## `Renesans\Http2\Connection\FrameValidator`

**final class** · namespace `Renesans\Http2\Connection`

Shared frame validation and error mapping helpers.

**Cases / Constants**

- `public const int MAX_PRIORITY_WEIGHT = 256`
- `public const int MIN_PRIORITY_WEIGHT = 1`

**Methods**

- `public static function decodeGoAway(Renesans\Http2\Frame $frame): array`
- `public static function decodeHeadersPriority(int $flags, string $payload, int $streamId): ?array`
- `public static function decodePing(Renesans\Http2\Frame $frame): array`
- `public static function decodePriorityPayload(string $payload, int $streamId, bool $rejectSelfDependency = true): array`
- `public static function decodeRstStream(Renesans\Http2\Frame $frame): int`
- `public static function decodeWindowUpdateIncrement(int $streamId, string $payload): int`
- `public static function encodePriorityPayload(int $streamId, int $streamDependency, int $weight, bool $exclusive = false): string`
- `public static function extractDataPayload(int $flags, string $payload): string`
- `public static function mapException(Throwable $error, Renesans\Http2\ErrorCode $fallback = Renesans\Http2\ErrorCode::INTERNAL_ERROR): Renesans\Http2\ErrorCode`
- `public static function requireNonZeroStreamId(int $streamId, string $frameName): void`
- `public static function requirePayloadSize(string $payload, int $size, string $frameName): void`
- `public static function requireStreamZero(int $streamId, string $frameName): void`

## `Renesans\Http2\Connection\HeaderBlock`

**final readonly class** · namespace `Renesans\Http2\Connection`

Completed HEADERS or PUSH\_PROMISE header block assembled from CONTINUATION frames.

**Properties**

- `public readonly ?int $promisedStreamId`
- `public readonly Renesans\Http2\Connection\HeaderBlockType $type`
- `public readonly bool $endStream`
- `public readonly int $streamId`
- `public readonly string $block`

**Methods**

- `public function __construct(int $streamId, string $block, bool $endStream, Renesans\Http2\Connection\HeaderBlockType $type = Renesans\Http2\Connection\HeaderBlockType::Headers, ?int $promisedStreamId = null)`

## `Renesans\Http2\Connection\HeaderBlockAssembler`

**final class** · namespace `Renesans\Http2\Connection`

Shared HEADERS / PUSH\_PROMISE + CONTINUATION assembly with padding/priority stripping and hardened size / continuation limits.

**Methods**

- `public function __construct(int $maxContinuationFrames = 32)`
- `public function append(Renesans\Http2\Frame $frame, int $maxHeaderBytes): ?array`
- `public function appendFlat(int $flags, string $payload, int $maxHeaderBytes, ?string &$block, bool &$endStream): ?int`
- `public function appendFrame(Renesans\Http2\Frame $frame, int $maxHeaderBytes): ?Renesans\Http2\Connection\HeaderBlock`
- `public function fitsHeaderListLimits(array $headers, int $maxCount, int $maxBytes): bool`
- `public function hasPending(): bool`
- `public function lastPriority(): ?array`
- `public function pendingContinuationFrames(): int`
- `public function pendingPromisedStreamId(): ?int`
- `public function pendingStreamId(): ?int`
- `public function pendingType(): ?Renesans\Http2\Connection\HeaderBlockType`
- `public function reset(): void`
- `public function start(Renesans\Http2\Frame $frame, int $maxHeaderBytes): ?array`
- `public function startFlat(int $streamId, int $flags, string $payload, int $maxHeaderBytes, ?string &$block, bool &$endStream): bool`
- `public function startFrame(Renesans\Http2\Frame $frame, int $maxHeaderBytes): ?Renesans\Http2\Connection\HeaderBlock`
- `public function startPushPromise(int $streamId, int $flags, string $payload, int $maxHeaderBytes, ?string &$block, int &$promisedStreamId): bool`

## `Renesans\Http2\Connection\HeaderBlockType`

**final enum** · namespace `Renesans\Http2\Connection`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Http2\Connection\HeaderValidator`

**final class** · namespace `Renesans\Http2\Connection`

**Methods**

- `public static function fitsHeaderListLimits(array $headers, int $maxCount, int $maxBytes): bool`
- `public static function headerListSize(array $headers): int`
- `public static function isForbiddenConnectionHeader(string $name): bool`
- `public static function isValidAuthority(string $authority): bool`
- `public static function isValidMethod(string $method): bool`
- `public static function isValidName(string $name): bool`
- `public static function isValidPath(string $path, string $method = ''): bool`
- `public static function isValidProtocol(string $protocol): bool`
- `public static function isValidTeValue(string $value): bool`
- `public static function isValidToken(string $value): bool`
- `public static function isValidValue(string $value): bool`
- `public static function normalizeAuthority(string $authority, ?string $scheme = null): string`
- `public static function validateHeaderList(array $headers, bool $isRequest, bool $isResponse, bool $isTrailers, bool $allowExtendedConnect = true): ?string`

## `Renesans\Http2\Connection\HpackBlockScanner`

**final class** · namespace `Renesans\Http2\Connection`

**Methods**

- `public static function validate(string $block, int $maxFieldCount, int $maxHeaderListBytes = Renesans\Http2\Hpack\HpackDecoder::DEFAULT_MAX_HEADER_LIST_BYTES, ?Renesans\Http2\Hpack\HpackDecoder $decoder = null): void`

## `Renesans\Http2\Connection\LocalSettingsSnapshot`

**final readonly class** · namespace `Renesans\Http2\Connection`

Immutable local SETTINGS snapshot queued until the peer acknowledges it.

**Properties**

- `public readonly Renesans\Http2\Settings $settings`
- `public readonly array $extraSettings`

**Methods**

- `public function __construct(Renesans\Http2\Settings $settings, array $extraSettings)`

## `Renesans\Http2\Connection\PriorityStore`

**final class** · namespace `Renesans\Http2\Connection`

Bounded RFC 7540 priority state storage shared by HTTP/2 stacks.

**Cases / Constants**

- `public const int DEFAULT_MAX_ENTRIES = 256`

**Methods**

- `public function __construct(int $maxEntries = self::DEFAULT_MAX_ENTRIES)`
- `public function all(): array`
- `public function clear(): void`
- `public function count(): int`
- `public function remove(int $streamId): void`
- `public function update(int $streamId, int $dependency, int $weight): void`

## `Renesans\Http2\Connection\Role`

**final enum** · namespace `Renesans\Http2\Connection`

Connection role policy shared by HTTP/2 servers, clients and WebTransport stacks.

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public function allowsExtendedConnect(): bool`
- `public function allowsPush(): bool`
- `public static function cases(): array`
- `public function expectsPeerPreface(): bool`
- `public static function from(string|int $value): static`
- `public function isClient(): bool`
- `public function isLocallyInitiated(int $streamId): bool`
- `public function isPeerInitiated(int $streamId): bool`
- `public function isServer(): bool`
- `public function isWebTransport(): bool`
- `public function localStreamParity(): int`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Http2\Connection\SettingsState`

**final class** · namespace `Renesans\Http2\Connection`

Tracks local and peer HTTP/2 SETTINGS, including raw extension entries and ACK-ordered local snapshots.

**Methods**

- `public function __construct(Renesans\Http2\Settings $localSettings = new \Renesans\Http2\Settings(...), array $extraSettings = [], ?callable $extensionValidator = null, ?Renesans\Http2\Settings $initialPeerSettings = null)`
- `public function ackedLocalExtraSettings(): array`
- `public function ackedLocalSetting(int $id): int`
- `public function ackedLocalSettings(): Renesans\Http2\Settings`
- `public function acknowledgeLocal(): ?Renesans\Http2\Connection\LocalSettingsSnapshot`
- `public function applyPeerFrame(Renesans\Http2\Frame $frame): Renesans\Http2\Connection\SettingsUpdate`
- `public function applyPeerPayload(string $payload): Renesans\Http2\Connection\SettingsUpdate` — Applies a SETTINGS payload without ACK handling (used by h2c upgrade HTTP2-Settings parameter and raw SETTINGS frames).
- `public static function effectiveLocalSettings(Renesans\Http2\Settings $localSettings, array $extraSettings = [], ?callable $extensionValidator = null): Renesans\Http2\Settings` — Resolves a base Settings object plus raw extension/override entries into the effective local Settings without keeping any connection state.
- `public static function encodeFrame(array $entries): Renesans\Http2\Frame`
- `public function initialLocalFrame(): Renesans\Http2\Frame`
- `public static function isStandardSetting(int $id): bool`
- `public function local(): Renesans\Http2\Settings`
- `public function localEntries(): array`
- `public function localExtraSettings(): array`
- `public function localSetting(int $id): int`
- `public function peer(): Renesans\Http2\Settings`
- `public function peerExtraSettings(): array`
- `public function peerSetting(int $id): int`
- `public function pendingLocalSnapshotCount(): int`
- `public function updateLocal(array $entries): Renesans\Http2\Frame` — Applies a local partial SETTINGS update, queues an ACK snapshot and returns the frame carrying only the supplied entries.

## `Renesans\Http2\Connection\SettingsUpdate`

**final readonly class** · namespace `Renesans\Http2\Connection`

Result of applying an incoming SETTINGS frame (or upgrade settings payload).

**Properties**

- `public readonly ?Renesans\Http2\Connection\LocalSettingsSnapshot $ackedLocal`
- `public readonly Renesans\Http2\Settings $next`
- `public readonly Renesans\Http2\Settings $previous`
- `public readonly array $entries`
- `public readonly bool $acknowledged`
- `public readonly int $initialWindowDelta`

**Methods**

- `public function __construct(bool $acknowledged, Renesans\Http2\Settings $previous, Renesans\Http2\Settings $next, array $entries, int $initialWindowDelta, ?Renesans\Http2\Connection\LocalSettingsSnapshot $ackedLocal = null)`
- `public function has(int $id): bool`

## `Renesans\Http2\Connection\Stream`

**class** · namespace `Renesans\Http2\Connection`

Shared per-stream state, flow-control windows and lifecycle transitions. Transport-specific connection classes may extend it with their own buffers and waiters.

**Cases / Constants**

- `public const int DEFAULT_WINDOW = 65535`
- `public const int MAX_WINDOW = 2147483647`

**Properties**

- `public bool $endStreamReceived = false`
- `public bool $endStreamSent = false`
- `public bool $headersReceived = false`
- `public bool $headersSent = false`
- `public bool $reset = false`
- `public int $pendingReceiveCredit = 0`
- `public int $receiveWindow`
- `public int $sendWindow`
- `public readonly bool $localInitiated`
- `public readonly int $id`

**Methods**

- `public function __construct(int $id, bool $localInitiated, int $sendWindow, int $receiveWindow = self::DEFAULT_WINDOW)`
- `public function canReceive(): bool`
- `public function canSend(): bool`
- `public function isClosed(): bool`
- `public function markHeadersReceived(): void`
- `public function markHeadersSent(): void`
- `public function markLocalEnd(): void`
- `public function markRemoteEnd(): void`
- `public function markReset(): void`
- `public function pendingReceiveCredit(): int`
- `public function state(): Renesans\Http2\Connection\StreamState`

## `Renesans\Http2\Connection\StreamRegistry`

**final class** · namespace `Renesans\Http2\Connection`

Shared active stream table with role-aware stream ID / parity / idle checks.

- Реализует: `Countable`

**Methods**

- `public function __construct(Renesans\Http2\Connection\Role $role = Renesans\Http2\Connection\Role::Server)`
- `public function activeLocalCount(): int`
- `public function activePeerCount(): int`
- `public function add(Renesans\Http2\Connection\Stream $stream): void`
- `public function advanceClientStreamId(int $streamId): void`
- `public function all(): array`
- `public function allocateLocalStreamId(): ?int`
- `public function clear(): void`
- `public function count(): int`
- `public function get(int $streamId): ?Renesans\Http2\Connection\Stream`
- `public function getLastClientStreamId(): int`
- `public function getLastLocalStreamId(): int`
- `public function getLastPeerStreamId(): int`
- `public function getLastServerStreamId(): int`
- `public function has(int $streamId): bool`
- `public function isEmpty(): bool`
- `public function isIdleStream(int $streamId): bool`
- `public function isPreviouslyOpened(int $streamId): bool`
- `public function isValidNewPeerStreamId(int $streamId): bool`
- `public function markLocalStreamId(int $streamId): void`
- `public function markPeerStreamId(int $streamId): void`
- `public function nextServerStreamId(): ?int`
- `public function peekNextLocalStreamId(): ?int`
- `public function remove(Renesans\Http2\Connection\Stream $stream): void`
- `public function removeId(int $streamId): void`
- `public function role(): Renesans\Http2\Connection\Role`
- `public function setLastServerStreamId(int $streamId): void`

## `Renesans\Http2\Connection\StreamState`

**final enum** · namespace `Renesans\Http2\Connection`

RFC 9113 stream lifecycle states.

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public function afterLocalEnd(): Renesans\Http2\Connection\StreamState`
- `public function afterRemoteEnd(): Renesans\Http2\Connection\StreamState`
- `public function canReceive(): bool`
- `public function canSend(): bool`
- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public function isClosed(): bool`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Http2\ErrorCode`

**final enum** · namespace `Renesans\Http2`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly int $value`
- `public readonly string $name`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Http2\Exception\CompressionException`

**class** · namespace `Renesans\Http2\Exception`

- Наследует: `Renesans\Http2\Exception\Http2Exception`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Http2\Exception\FrameSizeException`

**class** · namespace `Renesans\Http2\Exception`

- Наследует: `Renesans\Http2\Exception\ProtocolException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Http2\Exception\HeaderException`

**final class** · namespace `Renesans\Http2\Exception`

- Наследует: `Renesans\Http2\Exception\ProtocolException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Http2\Exception\HeaderListLimitException`

**final class** · namespace `Renesans\Http2\Exception`

- Наследует: `Renesans\Http2\Exception\CompressionException`
- Реализует: `Stringable`, `Throwable`

**Properties**

- `public readonly bool $countExceeded`

**Methods**

- `public function __construct(string $message, bool $countExceeded)`

## `Renesans\Http2\Exception\Http2Exception`

**class** · namespace `Renesans\Http2\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Http2\Exception\ProtocolException`

**class** · namespace `Renesans\Http2\Exception`

- Наследует: `Renesans\Http2\Exception\Http2Exception`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Http2\Flags`

**final class** · namespace `Renesans\Http2`

**Cases / Constants**

- `public const int ACK = 1`
- `public const int END_HEADERS = 4`
- `public const int END_STREAM = 1`
- `public const int PADDED = 8`
- `public const int PRIORITY = 32`

## `Renesans\Http2\Frame`

**final class** · namespace `Renesans\Http2`

**Cases / Constants**

- `public const int MAX_FLAGS = 255`
- `public const int MAX_PAYLOAD_LENGTH = 16777215`
- `public const int MAX_STREAM_ID = 2147483647`
- `public const int MAX_TYPE = 255`

**Properties**

- `public readonly int $flags`
- `public readonly int $streamId`
- `public readonly int $type`
- `public readonly string $payload`

**Methods**

- `public function __construct(int $type, int $flags, int $streamId, string $payload)`
- `public static function data(int $streamId, string $payload, bool $endStream = false): Renesans\Http2\Frame`
- `public function getFrameType(): ?Renesans\Http2\FrameType`
- `public static function goAway(string $payload = ''): Renesans\Http2\Frame`
- `public function hasFlag(int $flag): bool`
- `public static function headers(int $streamId, string $payload, int $flags = 0): Renesans\Http2\Frame`
- `public function is(Renesans\Http2\FrameType $type): bool`
- `public static function ping(string $opaqueData, bool $ack = false): Renesans\Http2\Frame`
- `public static function pushPromise(int $streamId, int $promisedStreamId, string $payload = '', int $flags = 0): Renesans\Http2\Frame`
- `public static function rstStream(int $streamId, string $payload): Renesans\Http2\Frame`
- `public static function settings(string $payload = '', bool $ack = false): Renesans\Http2\Frame`
- `public static function windowUpdate(int $streamId, string $payload): Renesans\Http2\Frame`

## `Renesans\Http2\FrameCodec`

**final class** · namespace `Renesans\Http2`

**Cases / Constants**

- `public const int DEFAULT_MAX_FRAME_SIZE = 16384`
- `public const int HEADER_SIZE = 9`
- `public const int MAX_FRAME_SIZE = 16777215`

**Methods**

- `public static function decode(string $data): Renesans\Http2\Frame`
- `public static function decodeHeader(string $header): array`
- `public static function encode(Renesans\Http2\Frame $frame, int $maxFrameSize = self::MAX_FRAME_SIZE): string`

## `Renesans\Http2\FrameParser`

**final class** · namespace `Renesans\Http2`

**Methods**

- `public function __construct(int $maxFrameSize = Renesans\Http2\FrameCodec::DEFAULT_MAX_FRAME_SIZE)`
- `public function getBufferedBytes(): int`
- `public function hasBufferedData(): bool`
- `public function parse(string $data, callable $onFrame): void`
- `public function push(string $data): array`
- `public function reset(): void`

## `Renesans\Http2\FrameType`

**final enum** · namespace `Renesans\Http2`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly int $value`
- `public readonly string $name`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Http2\GoAway`

**final class** · namespace `Renesans\Http2`

**Methods**

- `public static function decode(Renesans\Http2\Frame $frame): array`
- `public static function encode(int $lastStreamId, Renesans\Http2\ErrorCode|int $errorCode, string $debugData = ''): Renesans\Http2\Frame`

## `Renesans\Http2\Hpack\HpackDecoder`

**final class** · namespace `Renesans\Http2\Hpack`

**Cases / Constants**

- `public const int DEFAULT_MAX_FIELD_COUNT = 65536`
- `public const int DEFAULT_MAX_HEADER_LIST_BYTES = 16777216`
- `public const int DEFAULT_MAX_TABLE_SIZE = 4096`
- `public const int ENTRY_OVERHEAD = 32`

**Methods**

- `public function __construct(int $maxTableSize = self::DEFAULT_MAX_TABLE_SIZE, int $maxFieldCount = self::DEFAULT_MAX_FIELD_COUNT, int $maxHeaderListBytes = self::DEFAULT_MAX_HEADER_LIST_BYTES)`
- `public function decode(string $headerBlock, ?int $maxFieldCount = null, ?int $maxHeaderListBytes = null): array`
- `public function getDynamicTable(): array`
- `public function getLastHeaderCount(): int`
- `public function getLastHeaderSize(): int`
- `public function getMaxFieldCount(): int`
- `public function getMaxHeaderListBytes(): int`
- `public function getMaxTableSize(): int`
- `public function getTableSize(): int`
- `public function reset(): void`
- `public function setLimits(int $maxFieldCount, int $maxHeaderListBytes): void`
- `public function setMaxTableSize(int $size): void`

## `Renesans\Http2\Hpack\HpackEncoder`

**final class** · namespace `Renesans\Http2\Hpack`

**Cases / Constants**

- `public const int DEFAULT_MAX_TABLE_SIZE = 4096`
- `public const int ENTRY_OVERHEAD = 32`

**Methods**

- `public function __construct(int $maxTableSize = self::DEFAULT_MAX_TABLE_SIZE)`
- `public function beginBlock(): string`
- `public function encode(array $headers): string`
- `public function encodeHeader(string $name, string $value): string`
- `public function getDynamicTable(): array`
- `public function getMaxTableSize(): int`
- `public function getTableSize(): int`
- `public function setMaxTableSize(int $size): void`

## `Renesans\Http2\Hpack\HpackHuffman`

**final class** · namespace `Renesans\Http2\Hpack`

**Cases / Constants**

- `public const int DECODE_CACHE_MAX_INPUT = 4096`
- `public const int EOS = 256`

**Methods**

- `public static function decode(string $data): string`
- `public static function decodeSlice(string $data, int $offset, int $length): string`
- `public static function encode(string $data): string`

## `Renesans\Http2\Hpack\HpackInteger`

**final class** · namespace `Renesans\Http2\Hpack`

**Methods**

- `public static function decode(string $data, int &$offset, int $prefixBits): int`
- `public static function encode(int $value, int $prefixBits, int $prefix = 0): string`

## `Renesans\Http2\Hpack\HpackStaticTable`

**final class** · namespace `Renesans\Http2\Hpack`

**Cases / Constants**

- `public const int SIZE = 61`

**Methods**

- `public static function entries(): array`
- `public static function exactMap(): array`
- `public static function findExact(string $name, string $value): ?int`
- `public static function findName(string $name): ?int`
- `public static function get(int $index): ?array`
- `public static function nameMap(): array`

## `Renesans\Http2\Ping`

**final class** · namespace `Renesans\Http2`

**Cases / Constants**

- `public const int PAYLOAD_SIZE = 8`

**Methods**

- `public static function decode(Renesans\Http2\Frame $frame): array`
- `public static function encode(string $opaqueData = '', bool $ack = false): Renesans\Http2\Frame`

## `Renesans\Http2\RstStream`

**final class** · namespace `Renesans\Http2`

**Methods**

- `public static function decode(Renesans\Http2\Frame $frame): int`
- `public static function encode(int $streamId, Renesans\Http2\ErrorCode|int $errorCode): Renesans\Http2\Frame`

## `Renesans\Http2\Server\RequestHead`

**final class** · namespace `Renesans\Http2\Server`

**Properties**

- `public readonly array $headers`
- `public readonly string $authority`
- `public readonly string $method`
- `public readonly string $path`
- `public readonly string $scheme`

**Methods**

- `public function __construct(string $method, string $scheme, string $authority, string $path, array $headers, ?int $contentLengthValue = null, bool $contentLengthResolved = false)`
- `public function getContentLength(): ?int`
- `public function getHeaderValues(string $name): array`

## `Renesans\Http2\Server\RequestHeaderValidator`

**final class** · namespace `Renesans\Http2\Server`

**Methods**

- `public static function validate(array $headers): Renesans\Http2\Server\RequestHead`

## `Renesans\Http2\Settings`

**final class** · namespace `Renesans\Http2`

**Cases / Constants**

- `public const int ENABLE_PUSH = 2`
- `public const int HEADER_TABLE_SIZE = 1`
- `public const int INITIAL_WINDOW_SIZE = 4`
- `public const int MAX_CONCURRENT_STREAMS = 3`
- `public const int MAX_FRAME_SIZE = 5`
- `public const int MAX_HEADER_LIST_SIZE = 6`
- `public const int UNLIMITED = 4294967295`

**Properties**

- `public readonly bool $enablePush`
- `public readonly int $headerTableSize`
- `public readonly int $initialWindowSize`
- `public readonly int $maxConcurrentStreams`
- `public readonly int $maxFrameSize`
- `public readonly int $maxHeaderListSize`

**Methods**

- `public function __construct(int $headerTableSize = 4096, bool $enablePush = true, int $maxConcurrentStreams = self::UNLIMITED, int $initialWindowSize = 65535, int $maxFrameSize = self::MIN_MAX_FRAME_SIZE, int $maxHeaderListSize = 0)`
- `public static function fromFrame(Renesans\Http2\Frame $frame): Renesans\Http2\Settings`
- `public static function isAck(Renesans\Http2\Frame $frame): bool`
- `public function toFrame(bool $ack = false): Renesans\Http2\Frame`

## `Renesans\Http2\WindowUpdate`

**final class** · namespace `Renesans\Http2`

**Cases / Constants**

- `public const int MAX_INCREMENT = 2147483647`

**Methods**

- `public static function decode(Renesans\Http2\Frame $frame): array`
- `public static function encode(int $streamId, int $increment): Renesans\Http2\Frame`

