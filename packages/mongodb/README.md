# renesans/mongodb

Асинхронный чистый PHP-драйвер MongoDB без расширения `ext-mongodb`: BSON-кодек, OP_MSG, SCRAM-SHA-256, команды, CRUD, агрегация, индексы и курсоры.

Пространство имён: `Renesans\MongoDb`.

## Установка

```bash
composer require renesans/mongodb
```

## Быстрый старт

Все операции с сетью выполняются внутри корутины (`async()`).

```php
<?php

declare(strict_types=1);

use Renesans\MongoDb\Bson\ObjectId;
use Renesans\MongoDb\MongoClient;
use Renesans\EventLoop\Loop;
use Renesans\MongoDb\MongoClientOptions;
use function Renesans\Coroutine\async;

$client = new MongoClient(new MongoClientOptions(
    host: 'mongo',
    port: 27017,
    username: 'renesans',
    password: 'renesans',
    authSource: 'admin',
    defaultDatabase: 'app',
));

async(static function () use ($client): void {
    $items = $client->selectCollection('app', 'items');

    $id = $items->insertOne(['name' => 'alpha', 'score' => 3]);
    $items->insertMany([
        ['name' => 'beta', 'score' => 1],
        ['name' => 'gamma', 'score' => 2],
    ]);

    $found = $items->findOne(['name' => 'beta']);
    $sorted = $items->find(['score' => ['$gte' => 1]], [
        'sort' => ['score' => -1],
        'projection' => ['_id' => 0, 'name' => 1],
    ])->toArray();

    $items->updateOne(['_id' => $id], ['$set' => ['tagged' => true]]);
    $deleted = $items->deleteMany(['score' => 99]);

    $client->close();
});

Loop::run();
```

## Ключевые классы

- [`MongoClient`](src/MongoClient.php) — `command(string $database, array $command): array`, `selectDatabase()`, `database()`, `selectCollection()`, `getOptions()`, `isConnected()`, `close()`. Команды получают `$db` автоматически; ошибки ответа (`ok != 1`, `writeErrors`, `writeConcernError`) превращаются в `CommandException`. Поддерживается пул свободных соединений и ленивое подключение.
- [`MongoClientOptions`](src/MongoClientOptions.php) — `host` (`127.0.0.1`), `port` (`27017`), `username`/`password` (`''`), `authSource` (`admin`), `defaultDatabase` (`test`), `connectTimeout` (`5.0`), `requestTimeout` (`30.0`), `appName` (`renesans-mongodb`). Таймауты должны быть положительными конечными числами.
- [`Database`](src/Database.php) — `collection()`, `command()`, `listCollections()`, `drop()`, `name()`.
- [`Collection`](src/Collection.php):
  - `insertOne(array $document): ObjectId|string`, `insertMany(list<array>): list<ObjectId|string>` (при отсутствии `_id` генерируется `ObjectId`);
  - `find(array $filter = [], array $options = []): Cursor` — опции `projection`, `sort`, `skip`, `limit`, `batchSize`;
  - `findOne()`, `countDocuments()`, `aggregate(list $pipeline)`, `createIndex(array $keys, array $options = []): string`, `drop()`;
  - `updateOne()` / `updateMany()` (опции `upsert`, `arrayFilters`, `collation`) возвращают `UpdateResult` (`matchedCount`, `modifiedCount`, `upsertedId`, `wasUpserted()`);
  - `deleteOne()` / `deleteMany()` возвращают `DeleteResult` (`deletedCount`).
- [`Cursor`](src/Cursor.php) — реализует `Iterator`, методы `toArray()`, `getId()`, `close()`; при исчерпании первой партии прозрачно вызывает `getMore`, `close()` отправляет `killCursors`.
- BSON ([`Bson`](src/Bson)): `Encoder::encodeDocument()/encodeValue()`, `Decoder::decodeDocument()/decodeDocumentAt()`, `ObjectId` (`generate`, `fromHex`, `toHex`, `getTimestamp`, `equals`, `toBytes`), `Binary`, `Int64`, `Regex`, `Timestamp`. Поддерживаются double, string, document, array, binary, ObjectId, bool, UTC `DateTimeImmutable`, null, regex, int32/int64, timestamp; большие int кодируются как int64.
- Исключения: `MongoException` (базовое), `CommandException` (`getCodeName()`, `fromResponse()`), `ConnectionException`.

## Особенности

- Драйвер реализует wire protocol поверх `renesans/event-loop`: операции должны вызываться внутри корутины; несколько корутин могут конкурентно использовать один `MongoClient`, каждая берёт свободное соединение из пула.
- Аутентификация — только SCRAM-SHA-256 (`saslStart`/`saslContinue`), выполняется при подключении, если задан `username`.
- Для `find` с пустым фильтром используется `stdClass`, чтобы фильтр был корректным пустым BSON-документом.
- `insertMany()` отправляет `ordered: true`; первая ошибка записи поднимает `CommandException`.
- `MongoClient::command()` возвращает декодированный BSON-документ как PHP-массив.

## Тесты

Юнит-тесты BSON/SCRAM: `packages/mongodb/tests/Bson`, `packages/mongodb/tests/Internal`.
Интеграционные тесты требуют сервис `mongo` из `docker-compose.yml` и переменные `MONGO_HOST`, `MONGO_PORT`, `MONGO_USER`, `MONGO_PASSWORD`.

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/mongodb/tests
# или из корня
make test ARGS="--testsuite=MongoDb"
```
