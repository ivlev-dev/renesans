# renesans/qdrant

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Клиент векторной базы Qdrant поверх асинхронного `renesans/http-client`: коллекции, точки, поиск, scroll и payload.

Пространство имён: `Renesans\Qdrant`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/qdrant":"0.1.0"}}}'
composer require renesans/qdrant:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Http\Client\HttpClientOptions;
use Renesans\Qdrant\QdrantClient;

$client = new QdrantClient(
    baseUrl: 'https://qdrant:6333',
    apiKey: null,
    options: new HttpClientOptions(connectTimeout: 3.0, requestTimeout: 10.0),
);

$client->createCollection('docs', 4, 'Cosine');
$client->upsert('docs', [
    ['id' => 1, 'vector' => [1.0, 0.0, 0.0, 0.0], 'payload' => ['category' => 'a', 'label' => 'first']],
    ['id' => 2, 'vector' => [0.8, 0.6, 0.0, 0.0], 'payload' => ['category' => 'b']],
]);

$results = $client->search('docs', [1.0, 0.0, 0.0, 0.0], limit: 3, filter: [
    'must' => [['key' => 'category', 'match' => ['value' => 'a']]],
]);

$page = $client->scroll('docs', ['limit' => 2, 'with_payload' => true, 'with_vector' => false]);
$next = $client->scroll('docs', [
    'limit' => 2,
    'offset' => $page['next_page_offset'],
    'with_payload' => true,
    'with_vector' => false,
]);

$client->deleteCollection('docs');
$client->close();
```

## Конструктор и настройки

```php
new QdrantClient(
    string $baseUrl = 'https://qdrant:6333',
    ?string $apiKey = null,
    ?HttpClient $http = null,
    ?HttpClientOptions $options = null,
    bool $allowInsecureHttp = false,
)
```

- `baseUrl` — адрес Qdrant, завершающие `/` отбрасываются. Допускаются только `https://` по умолчанию; `http://` отклоняется, если не передан явный `allowInsecureHttp: true` (для localhost/разработки). URL обязан содержать хост, не может содержать credentials, query или fragment; неподдерживаемые схемы отклоняются `InvalidArgumentException`.
- `apiKey` — если не пустой, отправляется заголовок `api-key`.
- Можно передать готовый `HttpClient`; в этом случае `close()` не закрывает его. Если клиент создан внутри, `close()` закрывает HTTP-клиент.
- `$options` используются только при создании собственного `HttpClient`; при этом автоматические редиректы отключаются (auth-заголовки не уходят на чужой origin). Можно передать любой PSR-18 `ClientInterface` (для совместимости `HttpClient` тоже подходит); `apiKey` и auth-заголовки скрываются в `__debugInfo()` (`[redacted]`). `baseUrl` валидирует HTTPS или `allowInsecureHttp` для локальной разработки.

HTTP-запросы работают в корутине; вне корутины `HttpClient` сам прокручивает event loop.

## Методы

- `listCollections(): list<array>` — `GET /collections`;
- `collectionExists(string $name): bool` — `false` только при HTTP 404;
- `getCollection(string $name): array`;
- `createCollection(string $name, int $vectorSize, string $distance = 'Cosine', array $options = []): bool` — `$options` сливаются в тело запроса (можно переопределить `vectors`, задать `shard_number`, `on_disk` и т.д.); `vectorSize >= 1`;
- `deleteCollection(string $name): bool`;
- `upsert(string $collection, array $points, bool $wait = true): array` — принимает список точек либо `['points' => [...]]`; `payload: null` удаляется из точки в обеих формах;
- `retrieve(string $collection, array $ids, array $options = []): array` — по умолчанию `with_payload: true`, `with_vector: true`; `$options` не может переопределить `ids`/`with_payload`/`with_vector`;
- `deletePoints(string $collection, array $ids, bool $wait = true): array`;
- `search(string $collection, array $vector, int $limit = 10, array $filter = [], array $options = []): list<array>` — по умолчанию `with_payload: true`, `with_vector: false`; `limit >= 1`; `$options` не может переопределить `vector`/`limit`/`with_payload`/`with_vector`;
- `scroll(string $collection, array $options = []): array` — опции (`limit`, `offset`, `filter`, `with_payload`, `with_vector`) передаются как есть;
- `setPayload(string $collection, array $payload, array $ids, bool $wait = true): array`;
- `deletePayload(string $collection, array $keys, array $ids, bool $wait = true): array`;
- `close(): void`.

Методы, возвращающие `array`, отдают содержимое поля `result` ответа Qdrant (кроме `listCollections`, который возвращает список элементов `result.collections`).

## Ошибки

- [`QdrantException`](src/Exception/QdrantException.php) — базовая ошибка: `getStatusCode(): ?int`, `getResponseBody(): ?string` (тело ошибки обрезается до 512 символов в сообщении/поле), код исключения равен HTTP-статусу (или 0). Возникает при HTTP-статусе вне 2xx, некорректном JSON/структуре ответа, невалидных параметрах (`vectorSize`, `limit`) и ошибках кодирования тела.
- [`ConnectionException`](src/Exception/ConnectionException.php) — наследник `QdrantException` при сетевой ошибке (`NetworkException` из `renesans/http-client`).

## Тесты

Юнит-тесты не требуют Qdrant; `QdrantClientTest` использует сервис `qdrant` (переменная `QDRANT_URL`, по умолчанию `http://qdrant:6333`; в интеграционном тесте явно передан `allowInsecureHttp: true` для локального plaintext-сервиса).

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/qdrant/tests
# или из корня
make test ARGS="--testsuite=Qdrant"
```
