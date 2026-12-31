# renesans/manticore

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Клиент HTTP API Manticore Search поверх [`renesans/http-client`](../http-client/README.md) и [`renesans/http-message`](../http-message/README.md): SQL-запросы, управление таблицами, вставка/замена/обновление/удаление документов, bulk-операции и JSON-поиск.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/manticore":"0.1.0"}}}'
composer require renesans/manticore:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Http\Client\HttpClientOptions;
use Renesans\Manticore\ManticoreClient;

$client = new ManticoreClient(
    'https://manticore:9308',
    null,
    new HttpClientOptions(connectTimeout: 2.0, requestTimeout: 5.0),
);

try {
    $table = 'products_' . bin2hex(random_bytes(4));
    $client->createTable($table, [
        'title' => 'text',
        'price' => 'float',
        'category' => 'string',
    ], ['morphology' => 'stem_en']);

    $id = $client->insert($table, [
        'id' => 42,
        'title' => 'PHP Manticore client',
        'price' => 10.5,
        'category' => 'books',
    ]);

    $client->update($table, 42, ['price' => 12.0]);

    $result = $client->search($table, [
        'match' => ['title' => 'manticore'],
        'filter' => ['range' => ['price' => ['gte' => 10]]],
        'limit' => 10,
    ]);

    echo $id . ' ' . $result['hits']['total'] . "\n";

    $client->delete($table, 42);
    $client->dropTable($table);
} finally {
    $client->close();
}
```

## ManticoreClient

[`ManticoreClient`](src/ManticoreClient.php):

- Конструктор `new ManticoreClient(string $baseUrl = 'https://manticore:9308', ?HttpClient $http = null, ?HttpClientOptions $options = null, bool $allowInsecureHttp = false)`. `$baseUrl` должен использовать `https://` по умолчанию; `http://` допускается только при явном `allowInsecureHttp: true` (localhost/dev). URL обязан содержать хост, без credentials/query/fragment и только схемы `http`/`https`, иначе `InvalidArgumentException`. Если `HttpClient` не передан, создаётся собственный с `HttpClientOptions`; `close()` закрывает его только в этом случае.
- `sql(string $query): array` и синоним `query(string $sql): array` — `POST /sql?mode=raw` с телом SQL (`text/plain`), возвращают декодированный JSON.
- `createTable(string $table, array $columns, array $options = []): void` — строит `CREATE TABLE`; `$columns` — ассоциативный массив `имя => тип` или список готовых определений вроде `'category string attribute'`; `$options` — `имя => значение` (bool `true` добавляет флаг, `false` опускает; числа/строки экранируются и заключаются в кавычки) или список готовых строк-опций (строго по шаблону `option` или `option='value'`/`option=value`; комментарии, кавычки вне строки, `;`, `--`, `/*` и управляющие символы отклоняются). Идентификаторы проверяются `^[A-Za-z_][A-Za-z0-9_]*$`, пустой список колонок и небезопасные строки отклоняются `ManticoreException`; `escapeString` экранирует `\`, `'`, NUL и управляющие `\n/\r/\t`.
- `dropTable(string $table): void` — `DROP TABLE IF EXISTS`.
- `tableExists(string $table): bool` — через `SHOW TABLES`, сравнение имён без учёта регистра.
- `insert(string $table, array $document): int|string` — `POST /json/insert`; ключ `id` из документа извлекается и передаётся отдельно (если есть), возвращается id документа (число или строка из ответа). Вставлять full-text поля можно.
- `insertMany(string $table, array $documents): array` — NDJSON `POST /bulk`; для пустого массива возвращает `[]`.
- `replace(string $table, array $document): int|string` — `POST /json/replace`; `id` обязателен (положительное целое или цифровая строка без ведущих нулей; `"00042"` отклоняется).
- `replaceMany(string $table, array $documents): array` — NDJSON `POST /bulk` с действиями `replace`; пустой массив → `[]`.
- `update(string $table, int $id, array $document): void` — `POST /json/update`; `id > 0` и непустой документ обязательны, ключ `id` из документа удаляется. Manticore не позволяет обновлять full-text поля (сервер вернёт ошибку).
- `delete(string $table, int|array $ids): void` — один id через `POST /json/delete`, несколько — через `POST /bulk`; пустой массив — no-op; неположительные id отклоняются.
- `search(string $table, array $query): array` — `POST /json/search`; добавляет `index => $table`. Удобные сокращения: `match` → `query.match`, `match_all` → `query.match_all`, `filter` (ассоциативный массив или список фильтров) оборачивается/дополняется в `query.bool.filter` (если запроса нет или это `match_all` — создаётся `bool.filter`; если уже есть `bool` — фильтры дописываются; иначе исходный запрос кладётся в `bool.must`).
- `rawSearch(array $payload): array` — `POST /json/search` без преобразований.

## Ошибки

- [`ManticoreException`](src/Exception/ManticoreException.php) — `RuntimeException` с `getStatus(): int` (HTTP-код или 0), `getBody(): string`, `getServerError(): ?string`. Бросается на не-2xx ответах, невалидном JSON, полях `error`/`errors` в теле (в том числе в bulk-элементах), ошибках кодирования JSON, неверных id и идентификаторах.
- [`ConnectionException`](src/Exception/ConnectionException.php) — наследник `ManticoreException`; оборачивает ошибки транспорта/таймауты `HttpClientException`.

## Поведение HTTP-клиента

`ManticoreClient` использует корутиновый `renesans/http-client`: внутри корутины запросы неблокирующие и могут выполняться конкурентно, вне корутины клиент сам прокручивает event loop до ответа. Для настройки таймаутов/прокси/проверки TLS передайте `HttpClientOptions` или готовый `HttpClient` с пулом соединений.

## Интеграция

Зависит от `renesans/coroutine`, `renesans/event-loop`, `renesans/http-client`, `renesans/http-message`. В `docker-compose.yml` сервис `manticore` доступен из PHP-контейнера как `http://manticore:9308`; для plaintext-подключения в dev явно передайте `allowInsecureHttp: true`.

## Тесты

```bash
make test ARGS="--testsuite=Manticore"
docker compose exec -T php ./vendor/bin/phpunit packages/manticore/tests
```

Интеграционные тесты ходят в живой Manticore (`MANTICORE_URL`, по умолчанию `http://manticore:9308`; в тестовом helper явно передан `allowInsecureHttp: true`) и создают/удаляют временные таблицы.
