# Пакет `renesans/qdrant`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Qdrant`, `Renesans\Qdrant\Exception`. Публичных типов: 3.

## `Renesans\Qdrant\Exception\ConnectionException`

**final class** · namespace `Renesans\Qdrant\Exception`

- Наследует: `Renesans\Qdrant\Exception\QdrantException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Qdrant\Exception\QdrantException`

**class** · namespace `Renesans\Qdrant\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message, ?int $statusCode = null, ?string $responseBody = null, ?Throwable $previous = null)`
- `public function getResponseBody(): ?string`
- `public function getStatusCode(): ?int`

## `Renesans\Qdrant\QdrantClient`

**final class** · namespace `Renesans\Qdrant`

**Methods**

- `public function __construct(string $baseUrl = 'https://qdrant:6333', ?string $apiKey = null, ?Psr\Http\Client\ClientInterface $http = null, ?Renesans\Http\Client\HttpClientOptions $options = null, bool $allowInsecureHttp = false)`
- `public function __debugInfo(): array`
- `public function close(): void`
- `public function collectionExists(string $name): bool`
- `public function createCollection(string $name, int $vectorSize, string $distance = 'Cosine', array $options = []): bool`
- `public function deleteCollection(string $name): bool`
- `public function deletePayload(string $collection, array $keys, array $ids, bool $wait = true): array`
- `public function deletePoints(string $collection, array $ids, bool $wait = true): array`
- `public function getCollection(string $name): array`
- `public function listCollections(): array`
- `public function retrieve(string $collection, array $ids, array $options = []): array`
- `public function scroll(string $collection, array $options = []): array`
- `public function search(string $collection, array $vector, int $limit = 10, array $filter = [], array $options = []): array`
- `public function setPayload(string $collection, array $payload, array $ids, bool $wait = true): array`
- `public function upsert(string $collection, array $points, bool $wait = true): array`

