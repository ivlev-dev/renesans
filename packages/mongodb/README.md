# renesans/mongodb

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Асинхронный чистый PHP-драйвер MongoDB без расширения `ext-mongodb`: BSON-кодек, OP_MSG, SCRAM-SHA-256, команды, CRUD, агрегация, индексы и курсоры.

Пространство имён: `Renesans\MongoDb`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/mongodb":"0.1.0"}}}'
composer require renesans/mongodb:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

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
- [`MongoClientOptions`](src/MongoClientOptions.php) — `host` (`127.0.0.1`), `port` (`27017`), `username`/`password` (`''`), `authSource` (`admin`), `defaultDatabase` (`test`), `connectTimeout` (`5.0`), `requestTimeout` (`30.0`), `appName` (`renesans-mongodb`), а также TLS-параметры:
  - `tls` (`true` для удалённых хостов, `false` для `localhost`/`127.0.0.0/8`/`::1`) — TLS 1.2/1.3, SNI, проверка цепочки и имени хоста. Для loopback plaintext остаётся по умолчанию; для удалённого хоста TLS включается автоматически. Явное `tls: false`/`tls=false` — документированный dev opt-in;
  - `tlsCaFile` (`null`) — CA-сертификат (PEM) для self-signed/корпоративного/Atlas CA;
  - `tlsCertificateKeyFile` (`null`) — клиентский сертификат+ключ (combined PEM) для mTLS;
  - `tlsCertificateKeyFilePassword` (`null`) — пароль ключа (требует `tlsCertificateKeyFile`);
  - `tlsAllowInvalidCertificates` (`false`) — отключает только проверку цепочки сертификата (не имени); используйте только в отладке;
  - `tlsInsecure` (`false`) — явное отключение проверки сертификата и имени хоста; не используйте в production;
  - `tlsDisableOcspEndpointCheck` (`false`) — принимается для совместимости с MongoDB connection string (PHP stream-транспорт не делает OCSP endpoint check);
  - `serverSelectionTimeout` (`30.0`) — таймаут выбора сервера/установления соединения (ограничивает сверху `connectTimeout` при подключении).

  Таймауты должны быть положительными конечными числами. `MongoClientOptions::fromUri(string)` (алиас `fromDsn()`) разбирает `mongodb://[user:pass@]host[:port][/database][?options]` с percent-decoding и опциями `tls`/`ssl`, `tlsCAFile`, `tlsCertificateKeyFile`, `tlsCertificateKeyFilePassword`, `tlsAllowInvalidCertificates`, `tlsInsecure`, `tlsDisableOCSPEndpointCheck`, `authSource`, `authMechanism=SCRAM-SHA-256`, `serverSelectionTimeoutMS`, `connectTimeoutMS`, `socketTimeoutMS`/`requestTimeoutMS`, `appName`. Если `tls`/`ssl` не задан, TLS включается для удалённого хоста (и при наличии TLS-опций) и выключается для loopback; явное `tls=false` с TLS-опциями отклоняется. Пароль и пароль ключа скрыты в `__debugInfo` (`[redacted]`).

```php
$options = MongoClientOptions::fromUri(
    'mongodb://app:secret@mongo.internal:27017/appdb'
    . '?tls=true'
    . '&tlsCAFile=%2Fetc%2Fssl%2Fmongo-ca.pem'
    . '&authSource=appdb'
    . '&authMechanism=SCRAM-SHA-256'
    . '&serverSelectionTimeoutMS=5000'
    . '&appName=orders-api',
);
$client = new MongoClient($options);
```

### TLS и аутентификация

- **TLS**: handshake выполняется неблокирующим `stream_socket_enable_crypto()` с ожиданием через event loop и ограничением по `connectTimeout`/`serverSelectionTimeout`. При ошибке проверки сертификата/имени или handshake бросается `TlsException` (наследник `ConnectionException`) с описанием ошибки OpenSSL. По умолчанию `verify_peer=true`, `verify_peer_name=true`, `allow_self_signed=false`, SNI включён, `peer_name` берётся из `host`. Для TLS нужен `ext-openssl`.
- **SCRAM**: поддерживается `SCRAM-SHA-256` через `saslStart`/`saslContinue` с проверкой nonce, PBKDF2-HMAC-SHA256, client proof и server signature (тест-векторы RFC 7677/5802). `username`/`password` можно задать в конструкторе или в URI; `authSource` — в опциях или URI (по умолчанию БД из пути URI, иначе `admin`). При неверных кредах подключение прерывается `ConnectionException`, пароль не попадает в сообщения/логи.

```php
// Atlas / managed MongoDB: TLS + SCRAM-SHA-256
$client = new MongoClient(new MongoClientOptions(
    host: 'cluster0.example.mongodb.net',
    username: 'app',
    password: getenv('MONGO_PASSWORD') ?: '',
    authSource: 'admin',
    tls: true,
    tlsCaFile: '/etc/ssl/certs/atlas-ca.pem',
    connectTimeout: 5.0,
    requestTimeout: 30.0,
    serverSelectionTimeout: 10.0,
    appName: 'orders-api',
));
```
- [`Database`](src/Database.php) — `collection()`, `command()`, `listCollections()`, `drop()`, `name()`.
- [`Collection`](src/Collection.php):
  - `insertOne(array $document): ObjectId|string`, `insertMany(list<array>): list<ObjectId|string>` (при отсутствии `_id` генерируется `ObjectId`);
  - `find(array $filter = [], array $options = []): Cursor` — опции `projection`, `sort`, `skip`, `limit`, `batchSize`;
  - `findOne()`, `countDocuments()`, `aggregate(list $pipeline)`, `createIndex(array $keys, array $options = []): string`, `drop()`;
  - `updateOne()` / `updateMany()` (опции `upsert`, `arrayFilters`, `collation`) возвращают `UpdateResult` (`matchedCount`, `modifiedCount`, `upsertedId`, `wasUpserted()`);
  - `deleteOne()` / `deleteMany()` возвращают `DeleteResult` (`deletedCount`).
- [`Cursor`](src/Cursor.php) — реализует `Iterator`, методы `toArray()`, `getId()`, `close()`; при исчерпании партии прозрачно вызывает `getMore` и освобождает уже прочитанные партии (память O(batch)); повторный `rewind()` после перехода на следующие партии или после `toArray()` запрещён (`MongoException`); `close()`/деструктор отправляет `killCursors`.
- BSON ([`Bson`](src/Bson)): `Encoder::encodeDocument()/encodeValue()`, `Decoder::decodeDocument()/decodeDocumentAt()`, `ObjectId` (`generate`, `fromHex`, `toHex`, `getTimestamp`, `equals`, `toBytes`), `Binary` (декодируется с сохранением subtype), `Int64`, `Regex`, `Timestamp`, `Decimal128`, `MinKey`, `MaxKey`, `JavaScript`, `Symbol`, `DBPointer`. Поддерживаются double, string, document, array, binary, ObjectId, bool, UTC `DateTimeImmutable`, null, regex, int32/int64, timestamp, Decimal128 и др.; лимит вложенности 100, размер BSON-документа 16 МБ, запроса — 48 МБ; `insertMany` разбивается на батчи до 1000 документов/12 МБ.
- Пул соединений `MongoClientOptions`: `maxConnections` (100), `maxIdle` (10), `idleTimeout` (60с), `maxLifetime` (0), `acquireTimeout` (5с); при исчерпании лимита команда ждёт соединение с таймаутом. Для TLS нужно расширение `openssl` (в `suggest`).
- Исключения: `MongoException` (базовое), `CommandException` (`getCodeName()`, `fromResponse()`), `ConnectionException`.

## Особенности

- Драйвер реализует wire protocol поверх `renesans/event-loop`: операции должны вызываться внутри корутины; несколько корутин могут конкурентно использовать один `MongoClient`, каждая берёт свободное соединение из пула.
- Аутентификация — только SCRAM-SHA-256 (`saslStart`/`saslContinue`), выполняется при подключении, если задан `username`. `SCRAM-SHA-1` и `MONGODB-X509`/`PLAIN` не поддерживаются; `authMechanism` в URI допускается только `SCRAM-SHA-256`.
- TLS-опции читаются при подключении; клиентские сертификаты не перечитываются на лету. Для mTLS используется combined PEM в `tlsCertificateKeyFile`.
- `tlsAllowInvalidCertificates` отключает только проверку цепочки, а `tlsInsecure` — и цепочку, и имя хоста; оба флага по умолчанию `false` и предназначены только для отладки/тестовых стендов.
- Для `find` с пустым фильтром используется `stdClass`, чтобы фильтр был корректным пустым BSON-документом.
- `insertMany()` отправляет `ordered: true`; первая ошибка записи поднимает `CommandException`.
- `MongoClient::command()` возвращает декодированный BSON-документ как PHP-массив.

## Тесты

Юнит-тесты BSON/SCRAM/URI/TLS-конфига и тесты с локальным fake MongoDB-сервером (SCRAM-SHA-256, TLS handshake, self-signed/hostname mismatch, `tlsAllowInvalidCertificates`/`tlsInsecure`) не требуют внешнего Mongo:

```bash
php vendor/bin/phpunit packages/mongodb/tests/Bson packages/mongodb/tests/Internal packages/mongodb/tests/MongoClientOptionsTest.php packages/mongodb/tests/MongoClientUriTest.php packages/mongodb/tests/MongoTlsAndScramTest.php
```

Интеграционные тесты требуют сервис `mongo` из `docker-compose.yml` и переменные `MONGO_HOST`, `MONGO_PORT`, `MONGO_USER`, `MONGO_PASSWORD`; если сервер недоступен, они помечаются как skipped.

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/mongodb/tests
# или из корня
make test ARGS="--testsuite=MongoDb"
```

## Ограничения

- Поддерживается только одиночный `mongodb://host` (без `mongodb+srv://`, нескольких хостов/реплик и DNS seedlist), только SCRAM-SHA-256 (без SCRAM-SHA-1), TLS 1.2/1.3 (TLS 1.0/1.1 и SSL отключены). Для TLS нужен `ext-openssl`.
- Не поддерживаются изменение TLS-настроек на лету, OCSP-проверка (опция `tlsDisableOCSPEndpointCheck` только принимается), сжатие (`OP_COMPRESSED`), `OP_MSG` document sequence и транзакции MongoDB.
- Ошибки TLS/handshake/сертификата приходят как `TlsException` (наследник `ConnectionException`, который в свою очередь наследует `MongoException`).
