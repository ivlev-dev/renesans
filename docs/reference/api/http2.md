# Пакет `renesans/http2`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Http2`, `Renesans\Http2\Exception`, `Renesans\Http2\Hpack`, `Renesans\Http2\Server`. Публичных типов: 24.

## `Renesans\Http2\ConnectionPreface`

**final class** · namespace `Renesans\Http2`

**Cases / Constants**

- `public const string BYTES = 'PRI * HTTP/2.0

SM

'`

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

- `public const int DEFAULT_MAX_TABLE_SIZE = 4096`
- `public const int ENTRY_OVERHEAD = 32`

**Methods**

- `public function __construct(int $maxTableSize = self::DEFAULT_MAX_TABLE_SIZE)`
- `public function decode(string $headerBlock): array`
- `public function getDynamicTable(): array`
- `public function getLastHeaderCount(): int`
- `public function getLastHeaderSize(): int`
- `public function getMaxTableSize(): int`
- `public function getTableSize(): int`
- `public function reset(): void`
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

- `public const int EOS = 256`

**Methods**

- `public static function decode(string $data): string`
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

**Properties**

- `public readonly bool $enablePush`
- `public readonly int $headerTableSize`
- `public readonly int $initialWindowSize`
- `public readonly int $maxConcurrentStreams`
- `public readonly int $maxFrameSize`
- `public readonly int $maxHeaderListSize`

**Methods**

- `public function __construct(int $headerTableSize = 4096, bool $enablePush = true, int $maxConcurrentStreams = 0, int $initialWindowSize = 65535, int $maxFrameSize = self::MIN_MAX_FRAME_SIZE, int $maxHeaderListSize = 0)`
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

