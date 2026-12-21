# Пакет `renesans/serializer`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Serializer`, `Renesans\Serializer\Attribute`, `Renesans\Serializer\Exception`, `Renesans\Serializer\Streaming`. Публичных типов: 23.

## `Renesans\Serializer\Attribute\CollectionOf`

**final class** · namespace `Renesans\Serializer\Attribute`

**Properties**

- `public readonly string $class`

**Methods**

- `public function __construct(string $class)`

## `Renesans\Serializer\Attribute\DateTimeFormat`

**final class** · namespace `Renesans\Serializer\Attribute`

**Properties**

- `public readonly string $format`

**Methods**

- `public function __construct(string $format = DateTimeInterface::ATOM)`

## `Renesans\Serializer\Attribute\Ignore`

**final class** · namespace `Renesans\Serializer\Attribute`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Serializer\Attribute\SerializedName`

**final class** · namespace `Renesans\Serializer\Attribute`

**Properties**

- `public readonly string $name`

**Methods**

- `public function __construct(string $name)`

## `Renesans\Serializer\Attribute\XmlAttribute`

**final class** · namespace `Renesans\Serializer\Attribute`

**Properties**

- `public readonly ?string $name`

**Methods**

- `public function __construct(?string $name = null)`

## `Renesans\Serializer\Attribute\XmlList`

**final class** · namespace `Renesans\Serializer\Attribute`

**Properties**

- `public readonly ?string $wrapper`
- `public readonly string $item`

**Methods**

- `public function __construct(string $item, ?string $wrapper = null)`

## `Renesans\Serializer\Attribute\XmlRoot`

**final class** · namespace `Renesans\Serializer\Attribute`

**Properties**

- `public readonly string $name`

**Methods**

- `public function __construct(string $name)`

## `Renesans\Serializer\Attribute\XmlValue`

**final class** · namespace `Renesans\Serializer\Attribute`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Serializer\Denormalizer`

**final class** · namespace `Renesans\Serializer`

**Methods**

- `public function __construct(bool $strict = false)`
- `public function denormalize(array $data, string $class, bool $xml = false): object`
- `public function denormalizeJson(string $json, string $class): object`
- `public function denormalizeXml(string $xml, string $class): object`

## `Renesans\Serializer\Exception\MalformedPayloadException`

**final class** · namespace `Renesans\Serializer\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Serializer\Exception\MappingException`

**final class** · namespace `Renesans\Serializer\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Serializer\Exception\UnsupportedMediaTypeException`

**final class** · namespace `Renesans\Serializer\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $contentType, string $message = '')`
- `public function getContentType(): string`

## `Renesans\Serializer\JsonDecoder`

**final class** · namespace `Renesans\Serializer`

**Methods**

- `public function decodeArray(string $json): array`

## `Renesans\Serializer\JsonEncoder`

**final class** · namespace `Renesans\Serializer`

**Methods**

- `public function encodeArray(mixed $data): string`

## `Renesans\Serializer\Normalizer`

**final class** · namespace `Renesans\Serializer`

**Methods**

- `public function normalize(mixed $value, bool $xml = false): mixed`
- `public function normalizeJson(object $object): string`
- `public function normalizeXml(object $object): string`

## `Renesans\Serializer\RequestMapper`

**final class** · namespace `Renesans\Serializer`

**Methods**

- `public function __construct(?Renesans\Validation\Validator $validator = null, ?Renesans\Serializer\Denormalizer $denormalizer = null)`
- `public function getDenormalizer(): Renesans\Serializer\Denormalizer`
- `public function getValidator(): ?Renesans\Validation\Validator`
- `public function map(Psr\Http\Message\ServerRequestInterface $request, string $class): object`
- `public function mapAndValidate(Psr\Http\Message\ServerRequestInterface $request, string $class, ?array $groups = null): object`
- `public function mapJson(string $json, string $class): object`
- `public function mapXml(string $xml, string $class): object`
- `public function parse(Psr\Http\Message\ServerRequestInterface $request): array`

## `Renesans\Serializer\Streaming\AbstractStreamDecoder`

**abstract class** · namespace `Renesans\Serializer\Streaming`

- Реализует: `Renesans\Serializer\Streaming\StreamDecoderInterface`

**Methods**

- `public function __construct(int $chunkSize = Renesans\Serializer\Streaming\Internal\ChunkReader::DEFAULT_CHUNK_SIZE)`

## `Renesans\Serializer\Streaming\JsonStreamDecoder`

**final class** · namespace `Renesans\Serializer\Streaming`

- Наследует: `Renesans\Serializer\Streaming\AbstractStreamDecoder`
- Реализует: `Renesans\Serializer\Streaming\StreamDecoderInterface`

**Methods**

- `public function __construct(int $maxItemBytes = 1048576, int $maxDepth = 512, int $chunkSize = 8192)`
- `public function decode(mixed $source, ?callable $mapper = null): Generator`
- `public function decodeArrayElements(mixed $source, ?callable $mapper = null): Generator`
- `public function decodeSequence(mixed $source, ?callable $mapper = null): Generator`

## `Renesans\Serializer\Streaming\NdjsonDecoder`

**final class** · namespace `Renesans\Serializer\Streaming`

- Наследует: `Renesans\Serializer\Streaming\AbstractStreamDecoder`
- Реализует: `Renesans\Serializer\Streaming\StreamDecoderInterface`

**Methods**

- `public function __construct(int $maxLineBytes = 1048576, int $maxDepth = 512, ?Renesans\Serializer\Denormalizer $denormalizer = null, int $chunkSize = 8192)`
- `public function decode(mixed $source, ?callable $mapper = null): Generator`
- `public function decodeTo(mixed $source, string $class): Generator`

## `Renesans\Serializer\Streaming\StreamDecoderInterface`

**interface** · namespace `Renesans\Serializer\Streaming`

**Methods**

- `public function decode(mixed $source): iterable`

## `Renesans\Serializer\Streaming\XmlStreamDecoder`

**final class** · namespace `Renesans\Serializer\Streaming`

- Наследует: `Renesans\Serializer\Streaming\AbstractStreamDecoder`
- Реализует: `Renesans\Serializer\Streaming\StreamDecoderInterface`

**Methods**

- `public function __construct(?string $recordElement = null, int $maxElementBytes = 1048576, ?Renesans\Serializer\Denormalizer $denormalizer = null, int $chunkSize = 8192)`
- `public function decode(mixed $source, ?string $element = null, ?callable $mapper = null): Generator`
- `public function decodeInto(mixed $source, string $class, ?string $element = null): Generator`

## `Renesans\Serializer\XmlDecoder`

**final class** · namespace `Renesans\Serializer`

**Methods**

- `public function decode(string $xml): array`

## `Renesans\Serializer\XmlEncoder`

**final class** · namespace `Renesans\Serializer`

**Methods**

- `public function encode(array $data, string $root = 'root'): string`

