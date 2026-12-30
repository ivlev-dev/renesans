# Пакет `renesans/dns`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Dns`, `Renesans\Dns\Exception`. Публичных типов: 19.

## `Renesans\Dns\CaaRecord`

**final class** · namespace `Renesans\Dns`

**Properties**

- `public readonly int $flags`
- `public readonly string $tag`
- `public readonly string $value`

**Methods**

- `public function __construct(int $flags, string $tag, string $value)`

## `Renesans\Dns\DnsClient`

**final class** · namespace `Renesans\Dns`

**Methods**

- `public function __construct(string $nameserver, ?Renesans\Dns\DnsClientOptions $options = null, ?Renesans\EventLoop\EventLoop $loop = null)`
- `public function __destruct()`
- `public function clearCache(): void`
- `public function close(): void`
- `public function getCacheSize(): int`
- `public function getNameserver(): string`
- `public function getOptions(): Renesans\Dns\DnsClientOptions`
- `public function query(string $name, Renesans\Dns\RecordType|int $type = Renesans\Dns\RecordType::A, ?int $id = null, ?int $deadline = null): Renesans\Dns\Message`
- `public function resolve(string $name, Renesans\Dns\RecordType|int $type = Renesans\Dns\RecordType::A): array`

## `Renesans\Dns\DnsClientOptions`

**final readonly class** · namespace `Renesans\Dns`

**Properties**

- `public readonly bool $cacheEnabled`
- `public readonly bool $coalesceInFlight`
- `public readonly bool $randomizeCase`
- `public readonly bool $tcpFallbackOnTruncated`
- `public readonly bool $useEdns`
- `public readonly float $cacheMaxTtl`
- `public readonly float $negativeCacheTtl`
- `public readonly float $timeout`
- `public readonly int $cacheMaxEntries`
- `public readonly int $port`
- `public readonly int $retries`
- `public readonly int $udpPayloadSize`

**Methods**

- `public function __construct(float $timeout = 2.0, int $retries = 1, int $udpPayloadSize = 1232, bool $useEdns = true, bool $tcpFallbackOnTruncated = true, int $port = 53, bool $cacheEnabled = true, int $cacheMaxEntries = 256, float $cacheMaxTtl = 3600.0, float $negativeCacheTtl = 30.0, bool $coalesceInFlight = true, bool $randomizeCase = false)`

## `Renesans\Dns\DnsCodec`

**final class** · namespace `Renesans\Dns`

**Methods**

- `public static function decode(string $data): Renesans\Dns\Message`
- `public static function encode(Renesans\Dns\Message $message): string`
- `public static function isResponse(string $data): bool`

## `Renesans\Dns\DnsName`

**final class** · namespace `Renesans\Dns`

- Реализует: `Stringable`

**Methods**

- `public function __construct(string $name)`
- `public function __toString(): string`
- `public function equals(Renesans\Dns\DnsName|string $other): bool`
- `public static function fromString(string $name): Renesans\Dns\DnsName`
- `public static function fromWire(string $data, int &$offset, int $maxJumps = 128): Renesans\Dns\DnsName`
- `public function getLabels(): array`
- `public function getName(): string`
- `public function isRoot(): bool`
- `public function toString(): string`
- `public function toWire(): string`

## `Renesans\Dns\Exception\DnsException`

**class** · namespace `Renesans\Dns\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Dns\Exception\DnsServerException`

**final class** · namespace `Renesans\Dns\Exception`

- Наследует: `Renesans\Dns\Exception\DnsException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Dns\Exception\FormatException`

**final class** · namespace `Renesans\Dns\Exception`

- Наследует: `Renesans\Dns\Exception\DnsException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Dns\Exception\TransportException`

**final class** · namespace `Renesans\Dns\Exception`

- Наследует: `Renesans\Dns\Exception\DnsException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Dns\Message`

**final class** · namespace `Renesans\Dns`

**Properties**

- `public array $additionals`
- `public array $answers`
- `public array $authorities`
- `public array $questions`
- `public bool $aa`
- `public bool $qr`
- `public bool $ra`
- `public bool $rd`
- `public bool $tc`
- `public int $id`
- `public int $opcode`
- `public int $rcode`

**Methods**

- `public function __construct(int $id = 0, bool $qr = false, int $opcode = 0, bool $aa = false, bool $tc = false, bool $rd = false, bool $ra = false, int $rcode = 0, array $questions = [], array $answers = [], array $authorities = [], array $additionals = [])`
- `public function getRcode(): int`
- `public function isResponse(): bool`
- `public static function query(Renesans\Dns\DnsName|string $name, Renesans\Dns\RecordType|int $type = Renesans\Dns\RecordType::A, bool $rd = true, ?int $id = null): Renesans\Dns\Message`
- `public static function responseTo(Renesans\Dns\Message $query, Renesans\Dns\Rcode|int $rcode = Renesans\Dns\Rcode::NOERROR, bool $aa = false, bool $tc = false, bool $ra = false): Renesans\Dns\Message`

## `Renesans\Dns\MxRecord`

**final class** · namespace `Renesans\Dns`

**Properties**

- `public readonly Renesans\Dns\DnsName $exchange`
- `public readonly int $preference`

**Methods**

- `public function __construct(int $preference, Renesans\Dns\DnsName|string $exchange)`

## `Renesans\Dns\Question`

**final class** · namespace `Renesans\Dns`

**Properties**

- `public readonly Renesans\Dns\DnsName $name`
- `public readonly int $class`
- `public readonly int $type`

**Methods**

- `public function __construct(Renesans\Dns\DnsName|string $name, Renesans\Dns\RecordType|int $type = Renesans\Dns\RecordType::A, Renesans\Dns\RecordClass|int $class = Renesans\Dns\RecordClass::IN)`

## `Renesans\Dns\Rcode`

**final enum** · namespace `Renesans\Dns`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly int $value`
- `public readonly string $name`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Dns\RecordClass`

**final enum** · namespace `Renesans\Dns`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly int $value`
- `public readonly string $name`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Dns\RecordType`

**final enum** · namespace `Renesans\Dns`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly int $value`
- `public readonly string $name`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Dns\ResourceRecord`

**final class** · namespace `Renesans\Dns`

**Properties**

- `public readonly Renesans\Dns\DnsName $name`
- `public readonly int $class`
- `public readonly int $ttl`
- `public readonly int $type`
- `public readonly mixed $data`

**Methods**

- `public function __construct(Renesans\Dns\DnsName|string $name, Renesans\Dns\RecordType|int $type, int $ttl, mixed $data, Renesans\Dns\RecordClass|int $class = Renesans\Dns\RecordClass::IN, bool $trusted = false)`

## `Renesans\Dns\SoaRecord`

**final class** · namespace `Renesans\Dns`

**Properties**

- `public readonly Renesans\Dns\DnsName $mname`
- `public readonly Renesans\Dns\DnsName $rname`
- `public readonly int $expire`
- `public readonly int $minimum`
- `public readonly int $refresh`
- `public readonly int $retry`
- `public readonly int $serial`

**Methods**

- `public function __construct(Renesans\Dns\DnsName|string $mname, Renesans\Dns\DnsName|string $rname, int $serial, int $refresh, int $retry, int $expire, int $minimum)`

## `Renesans\Dns\SrvRecord`

**final class** · namespace `Renesans\Dns`

**Properties**

- `public readonly Renesans\Dns\DnsName $target`
- `public readonly int $port`
- `public readonly int $priority`
- `public readonly int $weight`

**Methods**

- `public function __construct(int $priority, int $weight, int $port, Renesans\Dns\DnsName|string $target)`

## `Renesans\Dns\TxtRecord`

**final class** · namespace `Renesans\Dns`

**Properties**

- `public readonly array $texts`

**Methods**

- `public function __construct(array|string $texts)`

