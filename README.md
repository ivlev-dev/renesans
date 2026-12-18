# Renesans

Renesans — асинхронный backend-фреймворк на **PHP 8.6**. Это монорепозиторий Composer-пакетов
(`packages/*`), из которых собраны ядро рантайма и собственные сетевые серверы.

Три технические опоры:

- **Нативный Polling API PHP 8.6** (`Io\Poll\Context`, `Io\Poll\Watcher`, `Io\Poll\Event`,
  `Io\Poll\Backend`) — event loop построен прямо поверх него, без C-расширений и без
  `stream_select()`-циклов.
- **Fiber-корутины** — примитивы `async`/`await`/`Channel`/`Mutex`/`TaskGroup` поверх
  собственного цикла.
- **Собственные серверы** — TCP-транспорт, HTTP/1.1 и последующие протоколы пишутся в этом же
  монорепозитории, а не оборачиваются вокруг стороннего рантайма.

Задержки и интервалы во всех API принимаются как `int` (секунды), `float` (доли секунды) или
`Time\Duration` — типы из той же версии PHP.

## Оглавление

- [Требования](#требования)
- [Запуск окружения](#запуск-окружения)
- [Команды Makefile](#команды-makefile)
- [Пакеты](#пакеты)
- [Быстрый старт](#быстрый-старт)
  - [Event loop](#event-loop)
  - [Корутины](#корутины)
  - [Application и HttpKernel](#application-и-httpkernel)
  - [HTTP-сервер: сжатие и кеширование](#http-сервер-сжатие-и-кеширование)
  - [HTTP-клиент](#http-клиент)
- [Каркас приложения](#каркас-приложения)
- [Тесты](#тесты)
- [Бенчмарки](#бенчмарки)
- [Структура репозитория](#структура-репозитория)

## Требования

- Docker и Docker Compose (v2, плагин `docker compose`);
- `make`;
- PHP 8.6 — не нужен на хосте: весь код выполняется в контейнере `renesans/php:8.6`
  (образ `php:8.6-cli`, ZTS; расширения `curl`, `zip`, `intl`, `exif`, `gd`, `mbstring`,
  `pcntl`, `posix`, `openssl`, `inotify`, `imagick`; composer 2 и pie).

Пакеты подключены к корневому `composer.json` как path-репозиторий (`repositories: packages/*`),
поэтому внутри монорепозитория они доступны по своим именам:

```bash
make composer ARGS="require renesans/coroutine"
```

## Запуск окружения

```bash
cp .env.example .env    # порты и креды postgres/redis/qdrant/manticore
make up                 # собрать образы и поднять контейнеры
make php                # интерактивный bash в контейнере php (рабочая директория /app)
make ps                 # список контейнеров
make logs SERVICE=php   # логи (SERVICE пустой — всех сервисов)
make down               # остановить и удалить контейнеры (volumes сохраняются)
```

`make up` поднимает пять сервисов в сети `renesans`:

| Сервис      | Образ                              | Доступ из хоста                        |
|-------------|------------------------------------|----------------------------------------|
| `php`       | `renesans/php:8.6` (сборка)        | —                                      |
| `postgres`  | `postgres:18-alpine`               | не публикуется, только сеть `renesans` |
| `mysql`     | `mysql:8.4`                        | не публикуется, только сеть `renesans` |
| `mongo`     | `mongo:8.0`                        | не публикуется, только сеть `renesans` |
| `redis`     | `redis:8-alpine`                   | не публикуется, только сеть `renesans` |
| `qdrant`    | `qdrant/qdrant:latest`             | не публикуется, только сеть `renesans` |
| `manticore` | `manticoresearch/manticore:latest` | не публикуется, только сеть `renesans` |

Порты сервисов наружу не публикуются: контейнеры доступны только из сети `renesans`
(внутри PHP-контейнера — по именам `postgres`, `redis`, `qdrant`, `manticore` и стандартным портам).

Контейнер `php` монтирует корень репозитория в `/app` и живёт на `sleep infinity`, так что
изменения на хосте видны сразу, без пересборки.

## Команды Makefile

| Команда | Что делает |
|---------|-----------|
| `make up` | Собрать и запустить контейнеры |
| `make down` | Остановить и удалить контейнеры (volumes сохраняются) |
| `make build` | Собрать образы |
| `make php` | Интерактивный bash в контейнере `php` |
| `make logs` | Логи сервисов (`SERVICE=php` — одного) |
| `make ps` | Список контейнеров |
| `make composer ARGS="install"` | Выполнить composer внутри контейнера `php` |
| `make test` | Запустить PHPUnit (`ARGS="--testsuite=DI"`, `ARGS="--filter=..."`) |
| `make analyse` | Запустить PHPStan (`ARGS="packages/orm/src"`, `--memory-limit=1G`) |
| `make bench-build` | Собрать benchmark-образ |
| `make bench-deps` | Установить composer-зависимости для бенчмарков |
| `make bench-up` / `make bench-down` | Запустить / остановить benchmark-контейнер |
| `make bench` | Все микробенчмарки (event-loop, корутины) |
| `make bench-quick` | Быстрый прогон микробенчмарков |
| `make bench-servers` | Серверные бенчмарки: HTTP, WebSocket, raw TCP |
| `make bench-servers-quick` | Быстрый прогон серверных бенчмарков |
| `make bench-http-client` | Бенчмарк Renesans HTTP-клиента |
| `make bench-http-client-quick` | Быстрый прогон бенчмарка HTTP-клиента |
| `make bench-http2` | Бенчмарк HTTP/2 (h2c) сервера/клиента: sequential, concurrent, multiplex, push |
| `make bench-http2-quick` | Быстрый прогон бенчмарка HTTP/2 (h2c) |
| `make bench-http-features` | Бенчмарк сжатия gzip/zstd/brotli и серверного response cache |
| `make bench-http-features-quick` | Быстрый прогон бенчмарка сжатия и response cache |
| `make bench-packages` | Бенчмарки всех пакетов фреймворка |
| `make bench-packages-quick` | Быстрый прогон бенчмарков пакетов |

## Пакеты

| Пакет | Namespace | Назначение | Код и тесты | Статус |
|-------|-----------|-----------|-------------|--------|
| [`renesans/event-loop`](packages/event-loop/composer.json) | `Renesans\EventLoop` | Event loop на Polling API PHP 8.6: [`EventLoop`](packages/event-loop/src/EventLoop.php), фасад [`Loop`](packages/event-loop/src/Loop.php), таймеры (`delay`/`repeat`), потоки (`onReadable`/`onWritable`/`onStream`), сигналы (`onSignal`), очереди колбэков (`defer`/`queue`) | [src](packages/event-loop/src) · [tests](packages/event-loop/tests) | реализован, покрыт тестами |
| [`renesans/coroutine`](packages/coroutine/composer.json) | `Renesans\Coroutine` | Корутины на Fiber: [`async`/`go`/`await`/`delay`/`sleep`/`timeout`/`awaitReadable`/`awaitWritable`](packages/coroutine/src/functions.php), [`Future`](packages/coroutine/src/Future.php), [`Deferred`](packages/coroutine/src/Deferred.php), [`Channel`](packages/coroutine/src/Channel.php), [`Mutex`](packages/coroutine/src/Mutex.php), [`Semaphore`](packages/coroutine/src/Semaphore.php), [`WaitGroup`](packages/coroutine/src/WaitGroup.php), [`TaskGroup`](packages/coroutine/src/TaskGroup.php), отмена ([`CancellationSource`](packages/coroutine/src/CancellationSource.php)) | [src](packages/coroutine/src) · [tests](packages/coroutine/tests) | реализован, покрыт тестами |
| [`renesans/reflection`](packages/reflection/composer.json) | `Renesans\Reflection` | [`ReflectionCache`](packages/reflection/src/ReflectionCache.php) и метаданные классов/методов/функций/свойств/параметров/типов/атрибутов; in-memory кэш плюс опциональный файловый | [src](packages/reflection/src) · [tests](packages/reflection/tests) | реализован, покрыт тестами |
| [`renesans/di`](packages/di/composer.json) | `Renesans\DI` | Корутино-безопасный PSR-11 [`Container`](packages/di/src/Container.php): автовайринг, lifetime `singleton`/`scoped`/`transient`, async-фабрики, атрибуты [`#[Inject]`/`#[Singleton]`/`#[Scoped]`/`#[Transient]`](packages/di/src/Attribute), `withScope()`, `invoke()`, disposal | [src](packages/di/src) · [tests](packages/di/tests) | реализован, покрыт тестами |
| [`renesans/config`](packages/config/composer.json) | `Renesans\Config` | Конфигурация с dot-нотацией ([`Config`](packages/config/src/Config.php)) и окружение ([`Env`](packages/config/src/Env.php), [`Dotenv`](packages/config/src/Dotenv.php)): загрузка `.env` и `config/*.php`, `get`/`has`/`set`/`with`, типизированные хелперы | [src](packages/config/src) · [tests](packages/config/tests) | реализован, покрыт тестами |
| [`renesans/application`](packages/application/composer.json) | `Renesans\Application` | Каркас приложения: [`Application`](packages/application/src/Application.php) (загрузка `.env`/конфигов, DI, провайдеры, `boot`/`shutdown`), [`ServiceProviderInterface`](packages/application/src/ServiceProviderInterface.php), [`HttpKernel`](packages/application/src/HttpKernel.php) с HTTP-жизненным циклом и graceful shutdown по сигналам | [src](packages/application/src) · [tests](packages/application/tests) | реализован, покрыт тестами |
| [`renesans/logger`](packages/logger/composer.json) | `Renesans\Logger` | PSR-3 логгер ([`Logger`](packages/logger/src/Logger.php), [`LineFormatter`](packages/logger/src/LineFormatter.php), [`StreamHandler`](packages/logger/src/StreamHandler.php), [`LoggerServiceProvider`](packages/logger/src/LoggerServiceProvider.php)): уровни, интерполяция контекста, каналы, stderr/stdout/файлы, интеграция с `Application` | [src](packages/logger/src) · [tests](packages/logger/tests) | реализован, покрыт тестами |
| [`renesans/mailer`](packages/mailer/composer.json) | `Renesans\Mailer` | Почта: MIME-рендеринг ([`Message`](packages/mailer/src/Message.php), [`MessageBuilder`](packages/mailer/src/MessageBuilder.php), [`MessageRenderer`](packages/mailer/src/MessageRenderer.php)), вложения, DKIM ([`DkimSigner`](packages/mailer/src/Dkim/DkimSigner.php)), асинхронный [`SmtpTransport`](packages/mailer/src/Transport/SmtpTransport.php) с TLS/AUTH и транспорты [`MemoryTransport`](packages/mailer/src/Transport/MemoryTransport.php)/[`LogTransport`](packages/mailer/src/Transport/LogTransport.php)/[`NullTransport`](packages/mailer/src/Transport/NullTransport.php) | [src](packages/mailer/src) · [tests](packages/mailer/tests) | реализован, покрыт тестами |
| [`renesans/observability`](packages/observability/composer.json) | `Renesans\Observability` | Наблюдаемость: health/readiness ([`HealthRegistry`](packages/observability/src/Health/HealthRegistry.php), [`LivenessHandler`](packages/observability/src/Health/LivenessHandler.php), [`ReadinessHandler`](packages/observability/src/Health/ReadinessHandler.php)), метрики Prometheus ([`MetricsRegistry`](packages/observability/src/Metrics/MetricsRegistry.php), [`MetricsMiddleware`](packages/observability/src/Metrics/MetricsMiddleware.php)), W3C tracing/OpenTelemetry-совместимые спаны и OTLP/HTTP ([`TracerProvider`](packages/observability/src/Tracing/TracerProvider.php), [`TracingMiddleware`](packages/observability/src/Tracing/TracingMiddleware.php), [`OtlpExporter`](packages/observability/src/Otlp/OtlpExporter.php)), access log ([`AccessLogMiddleware`](packages/observability/src/AccessLog/AccessLogMiddleware.php)) | [src](packages/observability/src) · [tests](packages/observability/tests) | реализован, покрыт тестами |
| [`renesans/console`](packages/console/composer.json) | `Renesans\Console` | Artisan-подобная консоль: [`Console`](packages/console/src/Console.php), [`ConsoleKernel`](packages/console/src/ConsoleKernel.php), [`InputDefinition`](packages/console/src/InputDefinition.php), ANSI-[`Output`](packages/console/src/Output.php), [`Table`](packages/console/src/Table.php), [`ProgressBar`](packages/console/src/ProgressBar.php), [`Interaction`](packages/console/src/Interaction.php), глобальные опции, встроенные `list`/`help`, корневой [`bin/console`](bin/console) | [src](packages/console/src) · [tests](packages/console/tests) | реализован, покрыт тестами |
| [`renesans/database`](packages/database/composer.json) | `Renesans\Database` | DBAL-ядро и пул соединений: [`ConnectionInterface`](packages/database/src/ConnectionInterface.php), [`ConnectionPool`](packages/database/src/ConnectionPool.php), [`Result`](packages/database/src/Result.php), [`CoroutineRunner`](packages/database/src/CoroutineRunner.php), компилятор параметров и исключения | [src](packages/database/src) · [tests](packages/database/tests) | реализован, покрыт тестами |
| [`renesans/database-postgres`](packages/database-postgres/composer.json) | `Renesans\Database\Postgres` | Асинхронный драйвер PostgreSQL (wire protocol v3, SCRAM/MD5, extended query, типы, транзакции/savepoints) | [src](packages/database-postgres/src) · [tests](packages/database-postgres/tests) | реализован, покрыт тестами |
| [`renesans/database-mysql`](packages/database-mysql/composer.json) | `Renesans\Database\Mysql` | Асинхронный драйвер MySQL (handshake v10, caching_sha2/mysql_native, COM_QUERY и prepared statements, типы, транзакции) | [src](packages/database-mysql/src) · [tests](packages/database-mysql/tests) | реализован, покрыт тестами |
| [`renesans/database-sqlite`](packages/database-sqlite/composer.json) | `Renesans\Database\Sqlite` | Свой асинхронный драйвер SQLite: worker-процессы на `ext-sqlite3`, неблокирующие pipes, без PDO | [src](packages/database-sqlite/src) · [tests](packages/database-sqlite/tests) | реализован, покрыт тестами |
| [`renesans/orm`](packages/orm/composer.json) | `Renesans\Orm` | DataMapper ORM: атрибуты и XML-маппинг метаданных, `EntityManager`, `UnitOfWork`, identity map, связи, lazy-прокси/коллекции, `QueryBuilder`, события, `SchemaTool`/`OrmServiceProvider`, команды `orm:schema:create`/`orm:schema:drop`/`make:entity` | [src](packages/orm/src) · [tests](packages/orm/tests) | реализован, покрыт тестами |
| [`renesans/migrations`](packages/migrations/composer.json) | `Renesans\Migrations` | Миграции БД: журнал `migrations`, загрузка файлов, блокировки, `Migrator` (`migrate`/`rollback`/`status`/dry-run), ORM schema diff, команды `migrate*`/`make:migration`, `MigrationServiceProvider` | [src](packages/migrations/src) · [tests](packages/migrations/tests) | реализован, покрыт тестами |
| [`renesans/mongodb`](packages/mongodb/composer.json) | `Renesans\MongoDb` | Асинхронный драйвер MongoDB без ext-mongodb: BSON-кодек, OP_MSG, SCRAM-SHA-256, CRUD/aggregate, курсоры | [src](packages/mongodb/src) · [tests](packages/mongodb/tests) | реализован, покрыт тестами |
| [`renesans/mongodb-odm`](packages/mongodb-odm/composer.json) | `Renesans\MongoDb\Odm` | Базовый ODM: атрибуты `Document`/`Id`/`Field`/`Reference`, `DocumentManager`, identity map, flush/changeset, репозиторий | [src](packages/mongodb-odm/src) · [tests](packages/mongodb-odm/tests) | реализован, покрыт тестами |
| [`renesans/redis`](packages/redis/composer.json) | `Renesans\Redis` | Корутиновый RESP3-клиент Redis с пулом соединений, pipeline, MULTI/EXEC, pub/sub | [src](packages/redis/src) · [tests](packages/redis/tests) | реализован, покрыт тестами |
| [`renesans/qdrant`](packages/qdrant/composer.json) | `Renesans\Qdrant` | Клиент Qdrant поверх `renesans/http-client`: коллекции, точки, поиск, scroll, payload | [src](packages/qdrant/src) · [tests](packages/qdrant/tests) | реализован, покрыт тестами |
| [`renesans/manticore`](packages/manticore/composer.json) | `Renesans\Manticore` | Клиент Manticore Search HTTP API поверх `renesans/http-client` | [src](packages/manticore/src) · [tests](packages/manticore/tests) | реализован, покрыт тестами |
| [`renesans/cache`](packages/cache/composer.json) | `Renesans\Cache` | PSR-6 и PSR-16 кэш: `MemoryStore`, `FileStore`, `RedisStore`, `CacheItemPool`, `SimpleCache`, `CacheServiceProvider` | [src](packages/cache/src) · [tests](packages/cache/tests) | реализован, покрыт тестами |
| [`renesans/filesystem`](packages/filesystem/composer.json) | `Renesans\Filesystem` | Файловые абстракции [`FilesystemInterface`](packages/filesystem/src/FilesystemInterface.php): локальный драйвер [`LocalFilesystem`](packages/filesystem/src/LocalFilesystem.php), S3/MinIO [`S3Filesystem`](packages/filesystem/src/S3/S3Filesystem.php) с AWS SigV4, подписанные URL ([`UrlSigner`](packages/filesystem/src/UrlSigner.php)), загрузки ([`UploadManager`](packages/filesystem/src/Upload/UploadManager.php)), безопасная работа с путями | [src](packages/filesystem/src) · [tests](packages/filesystem/tests) | реализован, покрыт тестами |
| [`renesans/features`](packages/features/composer.json) | `Renesans\Features` | Feature flags: [`FeatureManager`](packages/features/src/FeatureManager.php), [`FeatureFlag`](packages/features/src/FeatureFlag.php), контекстные allow/deny-списки, детерминированный rollout и взвешенные варианты, хранилища [`InMemoryFeatureStore`](packages/features/src/InMemoryFeatureStore.php), [`ArrayFeatureStore`](packages/features/src/ArrayFeatureStore.php), [`JsonFileFeatureStore`](packages/features/src/JsonFileFeatureStore.php) | [src](packages/features/src) · [tests](packages/features/tests) | реализован, покрыт тестами |
| [`renesans/translation`](packages/translation/composer.json) | `Renesans\Translation` | Переводы: [`Translator`](packages/translation/src/Translator.php), каталоги [`ArrayCatalog`](packages/translation/src/Catalogs/ArrayCatalog.php)/[`JsonFileCatalog`](packages/translation/src/Catalogs/JsonFileCatalog.php)/[`PhpFileCatalog`](packages/translation/src/Catalogs/PhpFileCatalog.php), fallback, плейсхолдеры, склонения ([`Pluralizer`](packages/translation/src/Pluralizer.php)), согласование `Accept-Language` ([`LocaleNegotiator`](packages/translation/src/LocaleNegotiator.php)) | [src](packages/translation/src) · [tests](packages/translation/tests) | реализован, покрыт тестами |
| [`renesans/validation`](packages/validation/composer.json) | `Renesans\Validation` | Валидация классов по атрибутам: `Required`, `NotBlank`, `Length`, `Range`, `Email`, `Url`, `Regex`, `Choice`, `Integer`, `Numeric`, `Positive`, `Boolean`, `DateTime`, `Uuid`, `Count`, `Each`, `Valid`, `Groups`, кастомные `ConstraintInterface`, `Validator`, `ValidationResult`/`ValidationException` | [src](packages/validation/src) · [tests](packages/validation/tests) | реализован, покрыт тестами |
| [`renesans/serializer`](packages/serializer/composer.json) | `Renesans\Serializer` | Автопарсинг JSON/XML в типизированные DTO: атрибуты `SerializedName`, `XmlAttribute`, `XmlValue`, `XmlList`, `XmlRoot`, `CollectionOf`, `DateTimeFormat`, `Ignore`; `Denormalizer`/`Normalizer`, `Json`/`Xml` сериализация, `RequestMapper` из PSR-7 `ServerRequest` с `Content-Type`, безопасный XML, интеграция с валидацией, потоковые декодеры `NdjsonDecoder`/`JsonStreamDecoder`/`XmlStreamDecoder` | [src](packages/serializer/src) · [tests](packages/serializer/tests) | реализован, покрыт тестами |
| [`renesans/http-message`](packages/http-message/composer.json) | `Renesans\Http\Message` | PSR-7 и PSR-17: [`Request`](packages/http-message/src/Request.php), [`ServerRequest`](packages/http-message/src/ServerRequest.php), [`Response`](packages/http-message/src/Response.php), [`Uri`](packages/http-message/src/Uri.php), [`Stream`](packages/http-message/src/Stream.php), [`UploadedFile`](packages/http-message/src/UploadedFile.php) и фабрики | [src](packages/http-message/src) · [tests](packages/http-message/tests) | реализован, покрыт тестами |
| [`renesans/server`](packages/server/composer.json) | `Renesans\Server` | Корутиновый TCP-транспорт: [`TcpServer`](packages/server/src/TcpServer.php), [`Connection`](packages/server/src/Connection.php) (`read`/`readExactly`/`readLine`/`write`), [`ServerOptions`](packages/server/src/ServerOptions.php) | [src](packages/server/src) · [tests](packages/server/tests) | реализован, покрыт тестами |
| [`renesans/http`](packages/http/composer.json) | `Renesans\Http` | HTTP/1.1 и HTTP/2 сервер поверх `TcpServer`: h2c prior-knowledge/`Upgrade: h2c` и HTTPS с TLS/ALPN `h2`/`http/1.1` ([`TlsOptions`](packages/server/src/TlsOptions.php)), [`HttpServer`](packages/http/src/HttpServer.php), server push через [`PushRequest`](packages/http/src/PushRequest.php) и `setPushHandler()`, PSR-15 middleware ([`MiddlewareDispatcher`](packages/http/src/MiddlewareDispatcher.php)), [`Router`](packages/http/src/Router.php) с параметрами пути, [`StaticFileHandler`](packages/http/src/StaticFileHandler.php) с [`StaticFileHandlerOptions`](packages/http/src/StaticFileHandlerOptions.php) и precompressed-статикой, потоковые запросы/ответы и [`StreamingBody`](packages/http/src/StreamingBody.php), сжатие ответов `gzip`/`deflate`/`zstd`/`brotli` ([`CompressionOptions`](packages/http/src/Compression/CompressionOptions.php), [`ResponseCompressor`](packages/http/src/Compression/ResponseCompressor.php)), in-memory кеш ответов ([`ResponseCacheMiddleware`](packages/http/src/Cache/ResponseCacheMiddleware.php), [`ResponseCacheOptions`](packages/http/src/Cache/ResponseCacheOptions.php)), form-urlencoded и websocket upgrade | [src](packages/http/src) · [tests](packages/http/tests) | реализован, покрыт тестами |
| [`renesans/http-client`](packages/http-client/composer.json) | `Renesans\Http\Client` | Корутиновый PSR-18 HTTP/1.1 и HTTP/2-клиент ([`HttpClient`](packages/http-client/src/HttpClient.php), [`HttpClientOptions`](packages/http-client/src/HttpClientOptions.php)): ALPN `h2`/fallback для HTTPS, h2c prior knowledge и `Upgrade: h2c` (`h2cUpgrade`, включая запросы с телом), клиентский server push (`http2Push`, `setPushHandler()`), мультиплексирование, keep-alive пул, редиректы, chunked/close-delimited, потоковые запросы и ленивые ответы, gzip/deflate/br/zstd, таймауты, лимиты, OpenSSL, PSR-18-исключения | [src](packages/http-client/src) · [tests](packages/http-client/tests) | реализован, покрыт тестами |
| [`renesans/openapi`](packages/openapi/composer.json) | `Renesans\OpenApi` | OpenAPI 3.1 из маршрутов [`Router`](packages/http/src/Router.php), DTO и атрибутов сериализации/валидации: [`OpenApiGenerator`](packages/openapi/src/OpenApiGenerator.php), [`Document`](packages/openapi/src/Document.php), [`OpenApiHandler`](packages/openapi/src/OpenApiHandler.php), [`OpenApiValidator`](packages/openapi/src/OpenApiValidator.php), [`SwaggerUiHandler`](packages/openapi/src/SwaggerUiHandler.php), security-схемы и атрибуты [`ApiOperation`](packages/openapi/src/Attribute/ApiOperation.php)/`ApiResponse`/`ApiParam`/`ApiSchema` | [src](packages/openapi/src) · [tests](packages/openapi/tests) | реализован, покрыт тестами |
| [`renesans/websocket`](packages/websocket/composer.json) | `Renesans\WebSocket` | WebSocket-сервер и клиент RFC 6455: [`WebSocketServer`](packages/websocket/src/WebSocketServer.php), [`WebSocketClient`](packages/websocket/src/WebSocketClient.php), [`WebSocketConnection`](packages/websocket/src/WebSocketConnection.php), фрагментация, ping/pong, close-коды, subprotocols, лимиты | [src](packages/websocket/src) · [tests](packages/websocket/tests) | реализован, покрыт тестами |
| [`renesans/state-machine`](packages/state-machine/composer.json) | `Renesans\StateMachine` | Графовая событийная машина состояний: [`StateMachine`](packages/state-machine/src/StateMachine.php), [`StateMachineBuilder`](packages/state-machine/src/StateMachineBuilder.php), guard/action/onEnter/onExit на корутинах, очередь событий, экспорт в Mermaid/DOT | [src](packages/state-machine/src) · [tests](packages/state-machine/tests) | реализован, покрыт тестами |
| [`renesans/events`](packages/events/composer.json) | `Renesans\Events` | Диспетчер событий в стиле PSR-14: [`EventDispatcher`](packages/events/src/EventDispatcher.php), [`NamedEvent`](packages/events/src/NamedEvent.php), приоритеты, wildcard-события, подписчики [`EventSubscriberInterface`](packages/events/src/EventSubscriberInterface.php), остановка распространения, строковые слушатели через резолвер, async-доставка на корутинах | [src](packages/events/src) · [tests](packages/events/tests) | реализован, покрыт тестами |
| [`renesans/scheduler`](packages/scheduler/composer.json) | `Renesans\Scheduler` | Планировщик задач: [`CronExpression`](packages/scheduler/src/CronExpression.php) (5 полей, таймзоны/DST), [`Scheduler`](packages/scheduler/src/Scheduler.php) с `runDue()`, защитой от повторов и `withoutOverlapping`-блокировками, [`InMemorySchedulerStore`](packages/scheduler/src/InMemorySchedulerStore.php)/[`RedisSchedulerStore`](packages/scheduler/src/RedisSchedulerStore.php), демон [`SchedulerOptions`](packages/scheduler/src/SchedulerOptions.php) с `SIGINT`/`SIGTERM` | [src](packages/scheduler/src) · [tests](packages/scheduler/tests) | реализован, покрыт тестами |
| [`renesans/queue`](packages/queue/composer.json) | `Renesans\Queue` | Очереди задач: драйверы [`InMemoryQueueDriver`](packages/queue/src/InMemoryQueueDriver.php)/[`RedisQueueDriver`](packages/queue/src/RedisQueueDriver.php)/[`DatabaseQueueDriver`](packages/queue/src/DatabaseQueueDriver.php), [`Queue`](packages/queue/src/Queue.php)/[`QueueManager`](packages/queue/src/QueueManager.php), [`Worker`](packages/queue/src/Worker.php) с повторами, экспоненциальным backoff, visibility timeout и dead-letter ([`QueueSchema`](packages/queue/src/QueueSchema.php)), JSON-сериализация без `unserialize` | [src](packages/queue/src) · [tests](packages/queue/tests) | реализован, покрыт тестами |
| [`renesans/http2`](packages/http2/composer.json) | `Renesans\Http2` | HTTP/2 протокол: [`FrameParser`](packages/http2/src/FrameParser.php), [`FrameCodec`](packages/http2/src/FrameCodec.php), HPACK ([`HpackEncoder`](packages/http2/src/Hpack/HpackEncoder.php), [`HpackDecoder`](packages/http2/src/Hpack/HpackDecoder.php), Хаффман), SETTINGS/PING/GOAWAY/WINDOW_UPDATE/RST_STREAM, [`ConnectionPreface`](packages/http2/src/ConnectionPreface.php) и валидация серверных заголовков `Server\RequestHeaderValidator` | [src](packages/http2/src) · [tests](packages/http2/tests) | реализован, покрыт тестами |
| [`renesans/dns`](packages/dns/composer.json) | `Renesans\Dns` | DNS wire-кодек ([`DnsCodec`](packages/dns/src/DnsCodec.php), [`Message`](packages/dns/src/Message.php), [`DnsName`](packages/dns/src/DnsName.php)) и корутиновый UDP/TCP клиент ([`DnsClient`](packages/dns/src/DnsClient.php)) с EDNS0 и TCP-fallback | [src](packages/dns/src) · [tests](packages/dns/tests) | реализован, покрыт тестами; DNS-сервер — следующий этап |
| [`renesans/password`](packages/password/composer.json) | `Renesans\Password` | Хеширование и политики паролей: [`PasswordHasher`](packages/password/src/PasswordHasher.php) (Argon2id по умолчанию, Argon2i/bcrypt legacy, `verifyAndRehash`, `verifyDummy`), [`PasswordHasherOptions`](packages/password/src/PasswordHasherOptions.php), [`PasswordPolicy`](packages/password/src/PasswordPolicy.php), [`PasswordPolicyResult`](packages/password/src/PasswordPolicyResult.php), [`PasswordHashInfo`](packages/password/src/PasswordHashInfo.php) | [src](packages/password/src) · [tests](packages/password/tests) | реализован, покрыт тестами |
| [`renesans/cookie`](packages/cookie/composer.json) | `Renesans\Cookie` | Cookies: [`Cookie`](packages/cookie/src/Cookie.php), [`SameSite`](packages/cookie/src/SameSite.php), [`CookieFormatter`](packages/cookie/src/CookieFormatter.php), [`CookieParser`](packages/cookie/src/CookieParser.php), [`CookieJar`](packages/cookie/src/CookieJar.php), [`CookieMiddleware`](packages/cookie/src/CookieMiddleware.php), [`CookieSigner`](packages/cookie/src/CookieSigner.php) (HMAC-SHA256, ротация ключей) | [src](packages/cookie/src) · [tests](packages/cookie/tests) | реализован, покрыт тестами |
| [`renesans/session`](packages/session/composer.json) | `Renesans\Session` | Сессии: [`SessionManager`](packages/session/src/SessionManager.php), [`Session`](packages/session/src/Session.php), [`SessionOptions`](packages/session/src/SessionOptions.php), [`SessionMiddleware`](packages/session/src/SessionMiddleware.php), flash/CSRF/ротация ID/подписанные cookie, хранилища [`InMemorySessionStore`](packages/session/src/InMemorySessionStore.php), [`FileSessionStore`](packages/session/src/FileSessionStore.php), [`RedisSessionStore`](packages/session/src/RedisSessionStore.php) | [src](packages/session/src) · [tests](packages/session/tests) | реализован, покрыт тестами |
| [`renesans/jwt`](packages/jwt/composer.json) | `Renesans\Jwt` | JWT/JWS по RFC 7515/7519: [`JwtManager`](packages/jwt/src/JwtManager.php), [`Jwt`](packages/jwt/src/Jwt.php), [`Algorithm`](packages/jwt/src/Algorithm.php) (HS*/RS*/ES*/EdDSA), ключи `HmacKey`/`RsaKey`/`EcKey`/`EdDsaKey`, [`KeySet`](packages/jwt/src/Key/KeySet.php), [`JwkSet`](packages/jwt/src/Key/JwkSet.php), валидация claims (`exp`/`nbf`/`iat`/`iss`/`aud`/required, leeway), [`InMemoryJwtRevocation`](packages/jwt/src/InMemoryJwtRevocation.php) | [src](packages/jwt/src) · [tests](packages/jwt/tests) | реализован, покрыт тестами |
| [`renesans/encryption`](packages/encryption/composer.json) | `Renesans\Encryption` | AEAD-шифрование XChaCha20-Poly1305: [`Encrypter`](packages/encryption/src/Encrypter.php), [`EncryptedPayload`](packages/encryption/src/EncryptedPayload.php), [`Key`](packages/encryption/src/Key.php), [`KeyRing`](packages/encryption/src/KeyRing.php) с ротацией по `kid`, секреты [`EnvSecrets`](packages/encryption/src/EnvSecrets.php)/[`CompositeSecrets`](packages/encryption/src/CompositeSecrets.php)/[`JsonFileSecrets`](packages/encryption/src/JsonFileSecrets.php) | [src](packages/encryption/src) · [tests](packages/encryption/tests) | реализован, покрыт тестами |
| [`renesans/auth`](packages/auth/composer.json) | `Renesans\Auth` | Аутентификация и авторизация: [`AuthManager`](packages/auth/src/AuthManager.php), [`AuthContext`](packages/auth/src/AuthContext.php), [`UserInterface`](packages/auth/src/UserInterface.php), [`GenericUser`](packages/auth/src/GenericUser.php), [`InMemoryUserProvider`](packages/auth/src/InMemoryUserProvider.php), [`PasswordAuthenticator`](packages/auth/src/PasswordAuthenticator.php), guards [`SessionGuard`](packages/auth/src/SessionGuard.php)/[`JwtGuard`](packages/auth/src/JwtGuard.php)/[`ApiTokenGuard`](packages/auth/src/ApiTokenGuard.php), remember-me [`RememberMeManager`](packages/auth/src/RememberMeManager.php), [`Gate`](packages/auth/src/Gate.php) (abilities/policies/роли/permissions), middleware [`AuthMiddleware`](packages/auth/src/AuthMiddleware.php), [`RequireAuthMiddleware`](packages/auth/src/RequireAuthMiddleware.php), [`RequireAbilityMiddleware`](packages/auth/src/RequireAbilityMiddleware.php), [`RequireRoleMiddleware`](packages/auth/src/RequireRoleMiddleware.php), API-токены [`ApiTokenManager`](packages/auth/src/ApiTokenManager.php), password reset [`PasswordResetManager`](packages/auth/src/PasswordResetManager.php), email verification [`EmailVerificationManager`](packages/auth/src/EmailVerificationManager.php), passkeys [`PasskeyLoginService`](packages/auth/src/PasskeyLoginService.php), Redis-хранилища токенов | [src](packages/auth/src) · [tests](packages/auth/tests) | реализован, покрыт тестами |
| [`renesans/oauth2-server`](packages/oauth2-server/composer.json) | `Renesans\OAuth2\Server` | OAuth2 authorization server (RFC 6749/6750/7636/7009/7662): grants `authorization_code` + PKCE, `refresh_token` с ротацией, `client_credentials`, opaque и JWT access-токены, [`TokenEndpoint`](packages/oauth2-server/src/Endpoint/TokenEndpoint.php), [`AuthorizationEndpoint`](packages/oauth2-server/src/Authorization/AuthorizationEndpoint.php), [`RevocationEndpoint`](packages/oauth2-server/src/Endpoint/RevocationEndpoint.php), [`IntrospectionEndpoint`](packages/oauth2-server/src/Endpoint/IntrospectionEndpoint.php), [`BearerTokenMiddleware`](packages/oauth2-server/src/Middleware/BearerTokenMiddleware.php), [`OAuth2Server`](packages/oauth2-server/src/OAuth2Server.php), in-memory хранилища и pluggable интерфейсы | [src](packages/oauth2-server/src) · [tests](packages/oauth2-server/tests) | реализован, покрыт тестами |
| [`renesans/oauth2-client`](packages/oauth2-client/composer.json) | `Renesans\OAuth2\Client` | PSR-18 OAuth2-клиент: [`OAuth2Client`](packages/oauth2-client/src/OAuth2Client.php), authorization code + PKCE/state, refresh с ротацией, client credentials, revoke/introspect, авторизованные запросы с auto-refresh, [`OAuth2Token`](packages/oauth2-client/src/OAuth2Token.php), [`Pkce`](packages/oauth2-client/src/Pkce.php), in-memory state/token stores | [src](packages/oauth2-client/src) · [tests](packages/oauth2-client/tests) | реализован, покрыт тестами |
| [`renesans/oidc`](packages/oidc/composer.json) | `Renesans\Oidc` | OpenID Connect: relying party [`OidcClient`](packages/oidc/src/Client/OidcClient.php) (discovery+кеш, state/nonce/PKCE, валидация ID Token через JWKS, `at_hash`/`c_hash`, userinfo, refresh, end-session) и provider [`OidcProvider`](packages/oidc/src/Provider/OidcProvider.php) (`DiscoveryHandler`, `JwksHandler`, `UserInfoHandler`, [`IdTokenIssuer`](packages/oidc/src/Provider/IdTokenIssuer.php), hook в oauth2-server) | [src](packages/oidc/src) · [tests](packages/oidc/tests) | реализован, покрыт тестами |
| [`renesans/webauthn`](packages/webauthn/composer.json) | `Renesans\WebAuthn` | WebAuthn/FIDO2/passkeys: [`WebAuthnManager`](packages/webauthn/src/WebAuthnManager.php)/[`PasskeyManager`](packages/webauthn/src/PasskeyManager.php), CBOR [`CborDecoder`](packages/webauthn/src/CborDecoder.php)/`CborEncoder`, [`CoseKey`](packages/webauthn/src/CoseKey.php) (ES256/384/512, EdDSA, RS256/384/512), registration/authentication ceremonies, attestation `none`/`packed`, challenge/credential stores, clone detection | [src](packages/webauthn/src) · [tests](packages/webauthn/tests) | реализован, покрыт тестами |
| [`renesans/two-factor`](packages/two-factor/composer.json) | `Renesans\TwoFactor` | Двухфакторная аутентификация: TOTP RFC 6238 и HOTP RFC 4226 ([`Totp`](packages/two-factor/src/Totp.php), [`Hotp`](packages/two-factor/src/Hotp.php), [`Base32`](packages/two-factor/src/Base32.php)), provisioning URI, replay-защита, recovery-коды через `renesans/password`, [`TwoFactorManager`](packages/two-factor/src/TwoFactorManager.php), challenge-flow в сессии и [`TwoFactorLoginService`](packages/two-factor/src/TwoFactorLoginService.php) с `AuthManager` | [src](packages/two-factor/src) · [tests](packages/two-factor/tests) | реализован, покрыт тестами |
| [`renesans/rate-limit`](packages/rate-limit/composer.json) | `Renesans\RateLimit` | Rate limiting: fixed window, sliding window, token bucket, [`RateLimiter`](packages/rate-limit/src/RateLimiter.php), [`InMemoryRateLimitStore`](packages/rate-limit/src/InMemoryRateLimitStore.php), [`RedisRateLimitStore`](packages/rate-limit/src/RedisRateLimitStore.php) (атомарные Lua-скрипты), SQL-хранилище в `auth-storage`, [`RateLimitMiddleware`](packages/rate-limit/src/RateLimitMiddleware.php) с `RateLimit-*`/`Retry-After`, `429` и резолверами ключей IP/пользователь/кастомный | [src](packages/rate-limit/src) · [tests](packages/rate-limit/tests) | реализован, покрыт тестами |
| [`renesans/dev-server`](packages/dev-server/composer.json) | `Renesans\DevServer` | Dev-режим серверов: [`DevServer`](packages/dev-server/src/DevServer.php), [`InotifyWatcher`](packages/dev-server/src/InotifyWatcher.php) (рекурсивный inotify + debounce), [`ChildProcess`](packages/dev-server/src/ChildProcess.php), [`DevServerOptions`](packages/dev-server/src/DevServerOptions.php), автоперезапуск по изменениям, graceful stop/SIGKILL fallback, сигналы; команда `serve` в [`skeleton`](skeleton/src/Command/ServeCommand.php) | [src](packages/dev-server/src) · [tests](packages/dev-server/tests) | реализован, покрыт тестами |
| [`renesans/runtime`](packages/runtime/composer.json) | `Renesans\Runtime` | Production process manager: [`Runtime`](packages/runtime/src/Runtime.php) (multi-worker через `SO_REUSEPORT`, IPC готовности, рестарты с backoff/лимитом, memory limit по RSS), [`RuntimeOptions`](packages/runtime/src/RuntimeOptions.php), [`WorkerInterface`](packages/runtime/src/WorkerInterface.php), [`HttpServerWorker`](packages/runtime/src/HttpServerWorker.php)/[`TcpServerWorker`](packages/runtime/src/TcpServerWorker.php), graceful stop `SIGTERM`/`SIGINT`, rolling reload `SIGHUP`, перезагрузка TLS `SIGUSR1`, примеры systemd/Docker в [`examples/`](packages/runtime/examples/README.md) | [src](packages/runtime/src) · [tests](packages/runtime/tests) | реализован, покрыт тестами |
| [`renesans/csrf`](packages/csrf/composer.json) | `Renesans\Csrf` | CSRF-защита на базе сессионного токена: [`CsrfMiddleware`](packages/csrf/src/CsrfMiddleware.php) (PSR-15, `X-CSRF-Token`/`_token`, safe methods, `exceptPaths`/`skipWhen`, кастомный 403), [`CsrfTokenManager`](packages/csrf/src/CsrfTokenManager.php), [`CsrfOptions`](packages/csrf/src/CsrfOptions.php), [`CsrfToken`](packages/csrf/src/CsrfToken.php) | [src](packages/csrf/src) · [tests](packages/csrf/tests) | реализован, покрыт тестами |
| [`renesans/security`](packages/security/composer.json) | `Renesans\Security` | Безопасные HTTP-заголовки: [`SecurityHeadersMiddleware`](packages/security/src/SecurityHeadersMiddleware.php), [`SecurityHeadersOptions`](packages/security/src/SecurityHeadersOptions.php), CSP [`CspBuilder`](packages/security/src/CspBuilder.php)/[`ContentSecurityPolicy`](packages/security/src/ContentSecurityPolicy.php) с nonce, [`PermissionsPolicy`](packages/security/src/PermissionsPolicy.php), HSTS; доверенные прокси [`TrustedProxies`](packages/security/src/TrustedProxies.php)/[`ClientIpResolver`](packages/security/src/ClientIpResolver.php)/`ForwardedHeader` и адаптер [`ClientIpRateLimitKeyResolver`](packages/security/src/ClientIpRateLimitKeyResolver.php), детерминированные fuzz/conformance-тесты парсеров | [src](packages/security/src) · [tests](packages/security/tests) | реализован, покрыт тестами |
| [`renesans/auth-storage`](packages/auth-storage/composer.json) | `Renesans\AuthStorage` | SQL/ORM-хранилища и схема для OAuth2 (clients/codes/access/refresh), OIDC-кешей/состояний, WebAuthn (credentials/challenges), 2FA (secrets/recovery/time steps), remember/API/password-reset/email-verification токенов и rate-limit: [`AuthSchema`](packages/auth-storage/src/AuthSchema.php) (SQLite/PostgreSQL/MySQL, миграции, table prefix), `Database*Store` реализации всех интерфейсов, атомарные consume/revoke family/CAS | [src](packages/auth-storage/src) · [tests](packages/auth-storage/tests) | реализован, покрыт тестами |
| [`renesans/webdav`](packages/webdav/composer.json) | `Renesans\WebDav` | WebDAV Class 2 сервер ([`DavServer`](packages/webdav/src/DavServer.php)): PSR-15 обработчик, `OPTIONS`, `PROPFIND`, `PROPPATCH`, `MKCOL`, `GET`/`HEAD`, `PUT`, `DELETE`, `COPY`, `MOVE`, `LOCK`/`UNLOCK`, `If`/`Depth`/`Overwrite`/`Destination`, подключаемые [`DavBackendInterface`](packages/webdav/src/DavBackendInterface.php), [`PropertyStoreInterface`](packages/webdav/src/PropertyStoreInterface.php) и [`LockStoreInterface`](packages/webdav/src/LockStoreInterface.php) с in-memory реализациями по умолчанию | [src](packages/webdav/src) · [tests](packages/webdav/tests) | реализован, покрыт тестами |
| [`renesans/testing`](packages/testing/composer.json) | `Renesans\Testing` | Тестовые хелперы и фейки: [`TestClient`](packages/testing/src/TestClient.php)/[`TestResponse`](packages/testing/src/TestResponse.php) (in-process HTTP и middleware), [`AuthTestKit`](packages/testing/src/AuthTestKit.php), [`SessionTestHelper`](packages/testing/src/SessionTestHelper.php), [`MailerTester`](packages/testing/src/MailerTester.php)/[`FakeMailer`](packages/testing/src/FakeMailer.php), [`FakeHttpClient`](packages/testing/src/FakeHttpClient.php), [`TestClock`](packages/testing/src/TestClock.php), [`JwtTestHelper`](packages/testing/src/JwtTestHelper.php), [`ResponseAssertions`](packages/testing/src/ResponseAssertions.php) | [src](packages/testing/src) · [tests](packages/testing/tests) | реализован, покрыт тестами |

Версии всех пакетов — `0.1.0`. У каждого пакета есть собственный `README.md` в `packages/<name>/`
с примерами использования и описанием API; дополнительные примеры даёт каталог `tests/` каждого
пакета, а готовый однопроцессный сервер на `renesans/event-loop` —
[`benchmarks/bin/servers/renesans.php`](benchmarks/bin/servers/renesans.php).

Пользовательская документация собрана в [`docs/`](docs/index.md) как MkDocs-сайт
([`docs/mkdocs.yml`](docs/mkdocs.yml)): гайды по установке, HTTP/WebSocket, БД/ORM, Redis, сессиям,
auth, 2FA/WebAuthn, OAuth2/OIDC, WebDAV, dev-режиму, production и тестированию, архитектурные
обзоры и справочники пакетов, команд, окружения и бенчмарков. Production-возможности включают
многопроцессный [`renesans/runtime`](packages/runtime/README.md) (graceful reload и TLS reload без
рестарта), [`renesans/observability`](packages/observability/README.md), очереди/планировщик/события,
почту, файловые хранилища S3/MinIO, шифрование и секреты, OpenAPI 3.1, feature flags, переводы и
`renesans/testing` с in-process хелперами для тестов.

## Быстрый старт

Оба примера предполагают подключённый `vendor/autoload.php` и запуск внутри контейнера
(`make php`, рабочая директория `/app`), а также `composer install` в монорепозитории. Если
запускаете несколько независимых примеров в одном PHP-процессе — вызывайте `Loop::reset()`
между ними, иначе второй пример унаследует дефолтный цикл первого со старыми таймерами и
очередями.

### Event loop

`Loop` — статический фасад над дефолтным [`EventLoop`](packages/event-loop/src/EventLoop.php).
`queue()` ставит колбэк в очередь микрозадач (дренируется до опроса I/O в текущем тике),
`defer()` — в очередь конца тика.

```php
<?php

declare(strict_types=1);

use Renesans\EventLoop\Loop;

Loop::queue(static function (): void {
    echo "queue: микрозадача — исполняется раньше defer\n";
});

Loop::defer(static function (): void {
    echo "defer: в конце текущего тика\n";
});

$ticks = 0;
$repeat = null;

$repeat = Loop::repeat(0.01, static function () use (&$ticks, &$repeat): void {
    echo 'repeat: тик ' . (++$ticks) . "\n";

    if ($ticks === 3) {
        $repeat->cancel();
    }
});

Loop::delay(0.05, static function (string $tag): void {
    echo "delay: сработал через 50 мс (tag={$tag})\n";
}, 'TIMER');

Loop::run();

echo "цикл завершился сам, когда работать стало нечего: тиков repeat — {$ticks}\n";
```

Вывод:

```text
queue: микрозадача — исполняется раньше defer
defer: в конце текущего тика
repeat: тик 1
repeat: тик 2
repeat: тик 3
delay: сработал через 50 мс (tag=TIMER)
цикл завершился сам, когда работать стало нечего: тиков repeat — 3
```

`Loop::run()` выходит, когда не осталось таймеров, потоков и колбэков; остановить цикл досрочно
можно `Loop::stop()` (он прерывает цикл на следующей итерации, неотработавшие таймеры не
срабатывают). `delay()` и `repeat()` возвращают объект `Timer` с `cancel()`/`isActive()`, а
дополнительные аргументы, переданные после колбэка, приходят в сам колбэк — как `tag` выше. Для
нескольких изолированных циклов создавайте `new Renesans\EventLoop\EventLoop()` и передавайте его
в `Loop::set()` или напрямую.

### Корутины

`async()` возвращает `Future` и ставит старт корутины в очередь цикла, поэтому цикл нужно
запустить; `await()` работает только внутри корутины.

```php
<?php

declare(strict_types=1);

use Renesans\Coroutine\Future;
use Renesans\EventLoop\Loop;
use function Renesans\Coroutine\{async, await, delay};

async(static function (): void {
    $user = async(static function (): string {
        delay(0.03);
        return 'иван';
    });

    $orders = async(static function (): int {
        delay(0.01);
        return 42;
    });

    $started = hrtime(true);

    /** @var array{string, int} $both */
    $both = await(Future::all([$user, $orders]));
    $ms = (int) round((hrtime(true) - $started) / 1_000_000);

    echo 'Future::all => ' . json_encode($both, JSON_UNESCAPED_UNICODE) . " за {$ms} мс\n";
});

Loop::run();
echo "готово\n";
```

Вывод:

```text
Future::all => ["иван",42] за 30 мс
готово
```

30 мс вместо 40 подтверждают, что вложенные корутины выполняются параллельно. `Future::all()`
ждёт все `Future` и отдаёт массив значений в том же порядке, ошибочно завершившись на первом же
отклонении; альтернативы — `Future::race()` и `Future::any()`.

Про `async()` и `go()` — оба создают корутину и ставят её старт в очередь цикла, но:

- `async(callable, ...$args): Future` — результат нужен вам: вы читаете его через `await()` или
  `then()`/`map()`/`catch()`/`finally()`. Необработанная ошибка остаётся в `Future` и бросается
  только при ожидании.
- `go(callable, ...$args): Coroutine` — результат не нужен: ошибка, дошедшая до конца корутины,
  пробрасывается в event loop (`forwardUnhandledErrorsToLoop()`) и уходит в его error handler
  (`EventLoop::setErrorHandler()`), а не теряется. Объект `Coroutine` даёт `getId()`,
  `isTerminated()` и `cancel()` для принудительной отмены, а `getFuture()` — если значение всё же
  понадобилось.

Всё остальное — в тестах пакетов: [`Channel`](packages/coroutine/tests/ChannelTest.php),
[`TaskGroup` и `WaitGroup`](packages/coroutine/tests/TaskGroupTest.php),
[`Mutex`/`Semaphore`](packages/coroutine/tests/MutexTest.php),
[отмена и таймауты](packages/coroutine/tests/CancellationTest.php),
[DI-контейнер](packages/di/tests/ContainerTest.php),
[атрибуты и скоупы](packages/di/tests/ScopedTest.php),
[`ReflectionCache`](packages/reflection/tests/ClassMetadataTest.php),
[PSR-7 и фабрики](packages/http-message/tests/ResponseTest.php),
[TCP-сервер](packages/server/tests/TcpServerLifecycleTest.php),
[HTTP-сервер](packages/http/tests/HttpServerTest.php).

### Application и HttpKernel

`Application` сам читает `.env` и `config/*.php` из `basePath`, поднимает DI-контейнер и
провайдеров из `app.providers`, а `HttpKernel` собирает `HttpServer` по секции `http.*` и
корректно завершает приложение по `SIGTERM`/`SIGINT`.

```php
<?php

declare(strict_types=1);

use Renesans\Application\Application;
use Renesans\Application\HttpKernel;
use Renesans\Config\Config;
use Renesans\Http\Message\Response;

$app = new Application(__DIR__, new Config([
    'app' => ['env' => 'development'],
    'http' => [
        'address' => '127.0.0.1:8080',
        'handler' => static fn ($request) => new Response(200, ['Content-Type' => 'text/plain'], 'OK'),
        'middleware' => [],
        'options' => ['keep_alive_timeout' => 10.0],
    ],
]));

$app->onShutdown(static function (): void {
    echo "shutdown\n";
});

(new HttpKernel($app))->run();
```

Провайдер реализует `ServiceProviderInterface` (`register`/`boot`) или наследует
`AbstractServiceProvider`; строки из `app.providers` резолвятся через контейнер. Подробности —
в тестах [`Config`](packages/config/tests/ConfigTest.php),
[`Env`/`Dotenv`](packages/config/tests/EnvTest.php),
[`Application`](packages/application/tests/ApplicationTest.php) и
[`HttpKernel`](packages/application/tests/HttpKernelTest.php).

### HTTP-сервер: сжатие и кеширование

Сервер сжимает ответы по умолчанию (`gzip`/`deflate`/`zstd`/`brotli`, согласование по
`Accept-Encoding`, уровни, `minSize`, MIME-шаблоны, `Vary`, ослабление `ETag`, потоковые
ответы); отключается через `new CompressionOptions(enabled: false)`. Статика умеет отдавать
precompressed-сайдкары `.br`/`.zst`/`.gz` и настраиваемый `Cache-Control` через
`StaticFileHandlerOptions`. `ResponseCacheMiddleware` — PSR-15 in-memory кеш ответов
(`X-Cache: HIT/MISS/BYPASS`, TTL, `Cache-Control`, `Vary`, обход по `Authorization`/`Cookie`,
`clear()`/`invalidate()`/`getStats()`); регистрируйте его первым, как внешний слой, — сжатие
выполняется позже в сериализаторе ответа.

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Cache\ResponseCacheMiddleware;
use Renesans\Http\Cache\ResponseCacheOptions;
use Renesans\Http\Compression\CompressionOptions;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;
use Renesans\Http\Router;
use Renesans\Http\StaticFileHandler;
use Renesans\Http\StaticFileHandlerOptions;

$server = new HttpServer(
    '127.0.0.1:8080',
    options: new HttpServerOptions(
        compression: new CompressionOptions(
            algorithms: ['br', 'zstd', 'gzip'],
            minSize: 1024,
            addVary: true,
        ),
    ),
);

$cache = new ResponseCacheMiddleware(new ResponseCacheOptions(
    defaultTtl: 30,
    maxEntries: 500,
    maxBodyBytes: 512 * 1024,
));
$server->use($cache);

$router = new Router();
$router->get('/health', static fn (): ResponseInterface => new Response(
    200,
    ['Content-Type' => 'application/json'],
    '{"status":"ok"}',
));

$server->setHandler(new StaticFileHandler(
    __DIR__ . '/public',
    $router,
    'index.html',
    new StaticFileHandlerOptions(
        maxAge: 3600,
        servePrecompressed: true,
        staleWhileRevalidate: 60,
    ),
));
```

Подробности — в [`packages/http/README.md`](packages/http/README.md).

### HTTP-клиент

`HttpClient` реализует PSR-18 поверх `renesans/http-message` и корутин: пул keep-alive соединений,
редиректы, chunked/close-delimited, gzip/deflate/br/zstd, таймауты и лимиты. Внутри корутины запрос
работает конкурентно, вне корутины клиент сам прокручивает event loop до ответа.

```php
<?php

declare(strict_types=1);

use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;

$client = new HttpClient(new HttpClientOptions(
    connectTimeout: 2.0,
    requestTimeout: 10.0,
    verifyPeer: true,
    verifyPeerName: true,
));

$response = $client->sendRequest(new Request(
    'POST',
    'http://127.0.0.1:6333/collections',
    ['Content-Type' => 'application/json'],
    '{"name":"demo"}',
));

echo $response->getStatusCode() . ' ' . (string) $response->getBody() . "\n";
$client->close();
```

Для HTTPS проверка сертификата и `peer_name` включены по умолчанию; доступны `caFile`, `caPath`,
`allowSelfSigned`, `verifyPeer`, `verifyPeerName`. При `http2: true` для HTTPS клиент предлагает
ALPN `h2` и откатывается на HTTP/1.1, если сервер его не выбрал; для cleartext HTTP/2 включается
опцией `h2c: true` (prior knowledge) или `h2cUpgrade: true` (HTTP/1.1 `Upgrade: h2c` с
последующим переиспользованием соединения, в том числе для запросов с телом). Server push
включается опцией `http2Push: true` и обрабатывается через `HttpClient::setPushHandler()`.
Потоковые тела запросов и ленивое чтение ответов настраиваются опциями `bufferRequestBodies`
и `responseBufferThreshold`. Ошибки приходят как PSR-18-исключения (`NetworkException`,
`RequestException`, `TimeoutException`, `TooManyRedirectsException`). Тесты:
[`HttpClientIntegrationTest`](packages/http-client/tests/HttpClientIntegrationTest.php),
[`Http2IntegrationTest`](packages/http-client/tests/Http2IntegrationTest.php),
[`H2cUpgradeIntegrationTest`](packages/http-client/tests/H2cUpgradeIntegrationTest.php),
[`StreamingIntegrationTest`](packages/http-client/tests/StreamingIntegrationTest.php),
[`RawHttpTest`](packages/http-client/tests/RawHttpTest.php),
[`RedirectIntegrationTest`](packages/http-client/tests/RedirectIntegrationTest.php),
[`HttpsTest`](packages/http-client/tests/HttpsTest.php), а также сквозные
[`Http2ClientServerIntegrationTest`](tests/Http2ClientServerIntegrationTest.php) и
[`Http2TlsUpgradeIntegrationTest`](tests/Http2TlsUpgradeIntegrationTest.php) и
[`Http2PushIntegrationTest`](tests/Http2PushIntegrationTest.php).

## Каркас приложения

Готовый шаблон приложения лежит в [`skeleton/`](skeleton/README.md): конфиги `config/*.php`,
`bin/console` с командами фреймворка, миграции и ORM-сущность для SQLite, HTTP-сервер с
маршрутом `/health`, middleware и PHPUnit-тесты. В шаблоне есть полный JSON API аутентификации на
`renesans/auth`, `renesans/auth-storage` (SQL-таблицы SQLite через `AuthSchema` с префиксом `app_`),
`renesans/session`, `renesans/cookie`, `renesans/csrf`, `renesans/rate-limit`, `renesans/two-factor`,
`renesans/webauthn` и `renesans/mailer`: регистрация, вход с 2FA/passkeys, выход, `/auth/me`,
подтверждение email, сброс пароля, API-токены (`/api-tokens`, `/api/me`), `/auth/csrf` и rate limit.
Письма подтверждения/сброса отправляются через `AccountMailer` с транспортами `log` (по умолчанию),
`memory` и `smtp`, настраиваемыми через `MAIL_*` в `skeleton/.env.example`. Команда `serve`
(`php skeleton/bin/console serve`) запускает приложение в dev-режиме с inotify-перезапуском
(`--no-watch`/`--prod`, `--watch=DIR`, `--address=HOST:PORT`). Быстрый запуск из монорепозитория:

```bash
docker compose exec -T php php skeleton/bin/console list
docker compose exec -T php php skeleton/bin/console migrate
docker compose exec -T php php skeleton/bin/console serve
docker compose exec -T php php skeleton/public/index.php
docker compose exec -T php ./vendor/bin/phpunit -c skeleton/phpunit.xml
```

Подробности об эндпоинтах, `.env` и ограничениях — в [`skeleton/README.md`](skeleton/README.md).

## Тесты

```bash
make composer ARGS="install"
make test                                  # весь набор из phpunit.xml
make test ARGS="--testsuite=Coroutine"     # один пакет
make test ARGS="--filter=itAutowiresNestedDependencies"
make analyse                               # статический анализ PHPStan (level 8)
composer analyse
```

`phpunit.xml` описывает наборы `Root` (корневые `tests/`, включая проверку версии PHP и списка
обязательных расширений) и по одному набору на пакет. Флаги `failOnWarning` и `failOnRisky`
включены. PHPStan настроен в [`phpstan.neon`](phpstan.neon) на уровень 8 без baseline. Для тестов
приложений без сокетов и сети используйте [`renesans/testing`](packages/testing/README.md):
`TestClient`/`TestResponse`, `AuthTestKit`, `SessionTestHelper`, `MailerTester`/`FakeMailer`,
`FakeHttpClient`, `TestClock`, `JwtTestHelper`, `ResponseAssertions`.
CI для GitHub Actions описан в [`.github/workflows/ci.yml`](.github/workflows/ci.yml) и включает
валидацию composer/синтаксиса, PHPUnit с сервисами, статический анализ, job `thresholds-check`
(проверка порогов по сохранённым отчётам `benchmarks/results/*-latest.json`) и опциональный job
`benchmarks` с quick-прогонами и проверкой порогов.

## Бенчмарки

Подробности — в [`benchmarks/README.md`](benchmarks/README.md). Методика: один и тот же
PHP 8.6 (CLI, ZTS, OPcache с tracing JIT 128M) в одном контейнере: микробенчмарки — четыре
рантайма (`renesans/event-loop`/`renesans/coroutine`, `revolt/event-loop` 1.1.x,
`workerman/workerman` 5.2.x, `openswoole/ext-openswoole` 26.11.1); серверные — плюс
`amphp/http-server`/`amphp/websocket-server`, `react/http`/`react/socket`, RoadRunner 3.5.0 и
FrankenPHP 1.14.1; одинаковое число операций и задержки, замеры через `hrtime(true)`, HTTP-нагрузка через `wrk`.

```bash
make bench-up
make bench        # полный прогон микробенчмарков
make bench-quick  # быстрый прогон микробенчмарков
make bench-servers        # полный прогон серверов (HTTP, WebSocket, raw TCP)
make bench-servers-quick  # быстрый прогон серверов
make bench-http-client        # бенчмарк HTTP-клиента
make bench-http-client-quick  # быстрый прогон бенчмарка HTTP-клиента
make bench-http2-client       # бенчмарк HTTP/2 (h2c) клиента
make bench-http2-client-quick # быстрый прогон HTTP/2 (h2c) бенчмарка
make bench-http2              # HTTP/2 (h2c) сервер/клиент: sequential, concurrent, multiplex, push
make bench-http2-quick        # быстрый прогон бенчмарка HTTP/2 (h2c)
make bench-http-features      # сжатие gzip/zstd/brotli и серверный response cache
make bench-http-features-quick # быстрый прогон бенчмарка сжатия и response cache
make bench-packages           # бенчмарки всех пакетов фреймворка
make bench-packages-quick     # быстрый прогон бенчмарков пакетов
make bench-down
```

Результаты:
- микробенчмарки — `benchmarks/results/latest.json` (плюс копия с меткой времени): `timer`, `timer_cancel`, `defer`, `coroutine`, `tcp_echo`, `pingpong`;
- серверы — `benchmarks/results/servers-latest.json`: `http_basic`, `http_framework` (Renesans, OpenSwoole, Workerman, raw Revolt, Amp, ReactPHP, RoadRunner, FrankenPHP), `ws_echo_openswoole`/`ws_echo_renesans` (Renesans, OpenSwoole, Workerman, Amp), `tcp_raw` (Renesans, Revolt, Workerman, OpenSwoole, Amp, ReactPHP);
- HTTP-клиент — `benchmarks/results/http-client-latest.json`: `http_client_sequential`, `http_client_blocking`, `http_client_concurrent` (req/s и RTT avg/p50/p99);
- HTTP/2 — `benchmarks/results/http2-latest.json`: `http2_sequential`, `http2_concurrent`, `http2_multiplex`, `http2_push` (req/s, RTT avg/p50/p99, `max_streams_at_start`, число доставленных push-ответов);
- HTTP-функции — `benchmarks/results/http-features-latest.json`: `compression_identity`, `compression_gzip`, `compression_zstd`, `compression_brotli` (req/s, `ratio`, `compressed_bytes`), `cache_miss`/`cache_hit` (req/s, RTT, методика в `methodology`);
- пакеты — `benchmarks/results/packages-latest.json`: группы `core`, `database`, `orm`, `mongodb`, `redis_cache`, `search`, `validation_serializer`, `webdav`, `auth`, `auth_production`, `auth_storage`, `csrf`, `oauth2`, `oauth2_redis`, `oauth2_advanced`, `webauthn`, `webauthn_redis`, `two_factor`, `two_factor_redis`, `rate_limit`, `dev_server`, `event_loop`, `runtime_dev_server`, `observability`, `security`, `events`, `scheduler`, `queue`, `filesystem`, `encryption`, `translation`, `features`, `mailer`, `openapi`, `testing` (ops/sec, latency, memory peak).
Недоступный рантайм помечается `skipped` с причиной и не портит остальные строки; после каждого сервера runner проверяет отсутствие оставшихся процессов.

Пороговые проверки описаны в [`benchmarks/THRESHOLDS.md`](benchmarks/THRESHOLDS.md): минимальные
значения ключевых бенчмарков заданы в [`benchmarks/thresholds.json`](benchmarks/thresholds.json),
проверяются скриптом [`benchmarks/bin/check-thresholds.php`](benchmarks/bin/check-thresholds.php)
(`php benchmarks/bin/check-thresholds.php [--quick] [--file=...] [--json]`). В CI job
`thresholds-check` проверяет сохранённые отчёты на каждый push/PR, а job `benchmarks` — свежие
quick-отчёты по `workflow_dispatch` и push в `main`.

## Структура репозитория

```text
.
├── .github/                 # CI workflow GitHub Actions
├── Makefile                 # цели для разработки, тестов и бенчмарков
├── bin/console              # корневая Artisan-подобная консоль
├── config/                  # конфигурация корневого приложения (команды консоли)
├── composer.json            # корневой проект + path-репозиторий packages/*
├── docker-compose.yml       # php, postgres, mysql, mongo, redis, qdrant, manticore
├── docker/php/              # Dockerfile и php.ini для образа renesans/php:8.6
├── docs/                    # MkDocs-сайт: гайды, архитектура, справочники (mkdocs.yml)
├── packages/                # Composer-пакеты фреймворка (src/ + tests/ + README.md)
├── phpstan.neon             # статический анализ (PHPStan level 8)
├── skeleton/                # шаблон приложения: консоль, миграции, HTTP и auth API, serve
├── benchmarks/              # сравнение с Revolt/Workerman/OpenSwoole, пороги thresholds.json
├── src/                     # код корневого приложения (пока пусто)
└── tests/                   # корневые тесты окружения и сквозные интеграционные тесты
```
