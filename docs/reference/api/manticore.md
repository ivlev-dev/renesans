# Пакет `renesans/manticore`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Manticore`, `Renesans\Manticore\Exception`. Публичных типов: 3.

## `Renesans\Manticore\Exception\ConnectionException`

**final class** · namespace `Renesans\Manticore\Exception`

- Наследует: `Renesans\Manticore\Exception\ManticoreException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Manticore\Exception\ManticoreException`

**class** · namespace `Renesans\Manticore\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message, int $status = 0, string $body = '', ?string $serverError = null, ?Throwable $previous = null)`
- `public function getBody(): string`
- `public function getServerError(): ?string`
- `public function getStatus(): int`

## `Renesans\Manticore\ManticoreClient`

**final class** · namespace `Renesans\Manticore`

**Methods**

- `public function __construct(string $baseUrl = 'https://manticore:9308', ?Renesans\Http\Client\HttpClient $http = null, ?Renesans\Http\Client\HttpClientOptions $options = null, bool $allowInsecureHttp = false)`
- `public function close(): void`
- `public function createTable(string $table, array $columns, array $options = []): void`
- `public function delete(string $table, array|int $ids): void`
- `public function dropTable(string $table): void`
- `public function insert(string $table, array $document): string|int`
- `public function insertMany(string $table, array $documents): array`
- `public function query(string $sql): array`
- `public function rawSearch(array $payload): array`
- `public function replace(string $table, array $document): string|int`
- `public function replaceMany(string $table, array $documents): array`
- `public function search(string $table, array $query): array`
- `public function sql(string $query): array`
- `public function tableExists(string $table): bool`
- `public function update(string $table, int $id, array $document): void`

