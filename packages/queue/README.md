# renesans/queue

Очереди задач для Renesans: безопасная JSON-сериализация сообщений, драйверы InMemory / Redis / Database, воркеры с повторами, экспоненциальным backoff, visibility timeout и dead-letter хранилищем.

Пространство имён: `Renesans\Queue`.

## Установка

```bash
composer require renesans/queue
```

Пакет использует `renesans/redis`, `renesans/database`, `renesans/coroutine`, `renesans/event-loop` и PSR-3 логгер. Для Redis-драйвера нужен `RedisClient`, для database-драйвера — любой `ConnectionInterface` (SQLite, PostgreSQL, MySQL, пул соединений или ORM).

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\InMemoryQueueDriver;
use Renesans\Queue\Queue;
use Renesans\Queue\QueueOptions;

$options = new QueueOptions();
$driver = new InMemoryQueueDriver($options);
$registry = new HandlerRegistry();

$registry->register('mail.send', static function (array $payload, \Renesans\Queue\QueueMessage $message): void {
    $to = $payload['to'] ?? null;
}, 'Отправка письма');

$queue = new Queue($driver, $registry, $options);

$id = $queue->push('mail.send', ['to' => 'user@example.com'], 'default', 0, 3);
$queue->work('default', 1);
```

Воркер обычно запускается внутри корутины (через `CoroutineRunner`, событийный цикл или свой воркер-процесс). Внутри корутины паузы между пустыми опросами выполняются через `Renesans\Coroutine\delay`, а `Future`, возвращённый обработчиком, автоматически ожидается.

## Jobs, handlers и сериализация

Есть три способа поставить задачу:

1. Имя класса/идентификатор обработчика — `push(MyJob::class, $payload)` или `push('mail.send', $payload)`.
2. `JobInterface` — объект с `payload(): array` и `handle(): mixed`; `dispatch($job, ?string $queue = null)` берёт payload из объекта.
3. Зарегистрированный callable — `push($closure, $payload, ...)`. Замыкание не сериализуется: в очередь записывается идентификатор, под которым оно было зарегистрировано в `HandlerRegistry`.

Сообщение `QueueMessage` — readonly value object: `id` (UUID v4), `queue`, `jobClass`, `payload`, `attempts`, `maxAttempts`, `availableAt`, `createdAt`, `timeout`, `uniqueId`, `reservationToken`. Payload и сообщение кодируются только через JSON (`DefaultJobSerializer` / `JobSerializerInterface`); `unserialize()` не используется, object injection исключён.

Обработчики реализуют `JobHandlerInterface`:

```php
<?php

declare(strict_types=1);

use Renesans\Queue\JobHandlerInterface;
use Renesans\Queue\QueueMessage;

final class SendMailHandler implements JobHandlerInterface
{
    public function handle(array $payload, QueueMessage $message): mixed
    {
        return null;
    }
}

$registry = new HandlerRegistry();
$registry->register('mail.send', new SendMailHandler(), 'Отправка письма');
```

Также можно регистрировать замыкания и любые callable. `HandlerRegistry` хранит обработчики, метки (`register($name, $handler, $label)`, `label()`, `labels()`), умеет находить имя зарегистрированного callable (`nameFor()`). При `new HandlerRegistry(true)` разрешено автоматически создавать класс, реализующий `JobHandlerInterface`, если у него нет обязательных аргументов конструктора. При отсутствии обработчика бросается `JobHandlerNotFoundException`.

`DefaultJobSerializer` реализует `JobSerializerInterface`: `encode(QueueMessage)`, `decode(string)`, `encodePayload(array)`, `decodePayload(string)`. Ошибки кодирования — `InvalidJobException`, ошибки чтения сообщения — `InvalidQueueMessageException`.

### `JobInterface`

```php
<?php

declare(strict_types=1);

use Renesans\Queue\JobInterface;

final class GenerateReport implements JobInterface
{
    public function __construct(private readonly int $userId)
    {
    }

    public function payload(): array
    {
        return ['user_id' => $this->userId];
    }

    public function handle(): mixed
    {
        return null;
    }
}

$registry->register(GenerateReport::class, static function (array $payload): void {
});

$queue->dispatch(new GenerateReport(42), 'reports');
```

Для обработки классов `JobInterface` через воркер зарегистрируйте обработчик под именем класса (как в примере выше) или реализуйте `JobHandlerInterface`.

## Драйверы

Общий контракт — `QueueDriverInterface`:

- `push(QueueMessage): string`
- `reserve(string $queue, int $now, int $visibilityTimeout): ?ReservedJob`
- `ack(QueueMessage): void`
- `release(QueueMessage, int $delaySeconds, int $now): void`
- `fail(QueueMessage, int $now, ?string $errorClass = null, ?string $errorMessage = null): void`
- `delete(QueueMessage): void`
- `size(string $queue): int`, `clear(string $queue): void`
- `failedJobs(string $queue, ?int $limit = null): array`, `purgeFailed(string $queue): int`

`ReservedJob` содержит сообщение с обновлёнными `attempts` и `reservationToken`, токен резервирования и `reservedUntil`. Все операции `ack`/`release`/`fail` проверяют токен: устаревший воркер не сможет удалить или вернуть задачу, которую уже перехватил другой воркер.

### InMemoryQueueDriver

Для тестов и разработки. Поддерживает injectable `ClockInterface`, задержку `availableAt`, visibility timeout (зарезервированная задача скрыта до истечения срока и затем возвращается с увеличенным `attempts`), FIFO, dead-letter хранилище. Подходит для одного процесса.

```php
$driver = new InMemoryQueueDriver(new QueueOptions(), new SystemClock());
```

### RedisQueueDriver

Работает через `Renesans\Redis\RedisClient`. Все операции выполняются внутри корутины. Ключи: ready-list, delayed-ZSET по `availableAt`, reserved-ZSET по `reservedUntil`, JSON-тела задач с опциональным TTL. Резервирование, подтверждение, освобождение, dead-letter и очистка реализованы атомарными Lua-скриптами, поэтому безопасны при нескольких воркерах.

```php
use Renesans\Queue\RedisQueueDriver;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;

$client = new RedisClient(RedisOptions::fromArray([
    'host' => 'redis',
    'port' => 6379,
    'database' => 0,
]));

$driver = new RedisQueueDriver(
    $client,
    new QueueOptions(visibilityTimeout: 60, maxAttempts: 3),
    prefix: 'renesans:queue:',
    payloadTtlSeconds: 86400,
);
```

`prefix` изолирует окружения/тесты, `payloadTtlSeconds` задаёт TTL JSON-тела (`null` — без истечения). При резервировании TTL обновляется. `clear()` удаляет active/delayed/reserved задачи и их тела, не затрагивая failed-список; `failedJobs()` принимает как исходное имя очереди (`default`), так и dead-letter имя (`default:failed`).

### DatabaseQueueDriver и QueueSchema

Работает через `Renesans\Database\ConnectionInterface` и поддерживает SQLite, PostgreSQL и MySQL. Таблица jobs и failed-таблица создаются через `QueueSchema`; префикс и имена таблиц настраиваются.

```php
use Renesans\Queue\DatabaseQueueDriver;
use Renesans\Queue\QueueSchema;

$schema = new QueueSchema('app_');
$schema->create($connection);

$driver = new DatabaseQueueDriver(
    $connection,
    new QueueOptions(),
    tablePrefix: 'app_',
);
```

`QueueSchema` также умеет отдавать SQL для миграций: `toSql('sqlite'|'pgsql'|'mysql')` / `statements()`, `dropSql($driver)`. Имена таблиц по умолчанию — `queue_jobs` и `queue_failed_jobs`; можно передать свои: `new QueueSchema('app_', 'jobs_custom', 'jobs_failed')`. Правила префикса: пустая строка либо `[A-Za-z_][A-Za-z0-9_]*`, не длиннее 16 символов. Схема идемпотентна (`CREATE TABLE IF NOT EXISTS`, `CREATE INDEX IF NOT EXISTS`; для MySQL индексы объявляются в `CREATE TABLE`).

Поля `queue_jobs`: `id`, `queue`, `job_class`, `payload` (JSON), `attempts`, `max_attempts`, `available_at`, `reserved_at`, `reserved_until`, `reservation_token`, `timeout`, `unique_id`, `created_at`, `failed_at`. Поля failed-таблицы: `id`, `queue`, `job_class`, `payload`, `attempts`, `max_attempts`, `available_at`, `created_at`, `failed_at`, `exception_class`, `exception_message`.

Резервирование атомарно: транзакция выбирает доступную задачу и условным `UPDATE ... WHERE reserved_until IS NULL OR reserved_until <= ?` помечает её; при гонке/блокировке операция повторяется. Для нескольких конкурентных воркеров передайте `ConnectionPool` или соединение с пулом.

Пример миграции:

```php
use Renesans\Database\ConnectionInterface;
use Renesans\Migrations\AbstractMigration;
use Renesans\Queue\QueueSchema;

final class QueueTablesMigration extends AbstractMigration
{
    private QueueSchema $schema;

    public function __construct()
    {
        $this->schema = new QueueSchema('app_');
    }

    public function getDescription(): string
    {
        return 'Create queue tables';
    }

    public function up(ConnectionInterface $connection): void
    {
        $this->schema->create($connection);
    }

    public function down(ConnectionInterface $connection): void
    {
        $this->schema->drop($connection);
    }
}
```

## Worker, повторы и dead-letter

`Worker` (и псевдоним `QueueWorker`) забирает задачу с visibility timeout, находит обработчик, выполняет его (поддерживаются `void`, обычный возврат и `Future`), делает `ack` при успехе. При исключении:

- если `attempts < maxAttempts` — задача освобождается через задержку `retryBackoffFor(attempts)` (экспоненциальный backoff: `retryBackoff * multiplier^(attempts-1)` с ограничением `maxRetryBackoff`), статус `released`;
- иначе задача переносится в failed/dead-letter хранилище с классом и сообщением исключения (без дампа секретов), статус `dead_letter`;
- ошибки `ack`/`release`/`fail` логируются; задача при этом не теряется и будет возвращена по visibility timeout;
- пустые опросы ждут через корутиновый `delay` (вне корутины — `usleep`), без busy-wait;
- поддерживаются `stop()` / `requestStop()`, `maxJobs`, `maxTime`, `memoryLimitBytes`; причина остановки доступна в `getStopReason()` (`stopped`, `max_jobs`, `max_time`, `memory_limit`), счётчик обработанных задач — `getProcessedCount()`.

`JobResult` содержит `id`, `queue`, `jobClass`, `status` (`JobStatus::Done|Released|Failed|DeadLetter`), `attempts`, `duration`, `errorClass`, `errorMessage`. Хуки `onJobProcessed` и `onJobFailed` получают `JobResult`; логгер PSR-3 получает контекст с `job_id`, `queue`, `job` и меткой обработчика.

```php
use Renesans\Queue\QueueOptions;
use Renesans\Queue\Worker;
use Renesans\Queue\WorkerOptions;

$worker = new Worker(
    $driver,
    $registry,
    new QueueOptions(maxAttempts: 3, retryBackoff: 5, retryBackoffMultiplier: 2.0, visibilityTimeout: 60),
    $logger,
    null,
    new WorkerOptions(maxJobs: 100, maxTime: 60.0, sleepSeconds: 0.25),
    onJobProcessed: static function (\Renesans\Queue\JobResult $result): void {
    },
    onJobFailed: static function (\Renesans\Queue\JobResult $result): void {
    },
);

$worker->run('default');
```

`$worker->run($queue, $maxJobs, $sleepSeconds)` — основной цикл; `$worker->work($queueFacade, $workerOptions, $queueName)` — запуск через фасад `Queue`. При необходимости graceful-остановки по сигналу вызовите `requestStop()` из обработчика сигнала или хука.

`FailedJob` — readonly модель записи dead-letter хранилища: `id`, `queue`, `jobClass`, `payload`, `attempts`, `maxAttempts`, `failedAt`, `exceptionClass`, `exceptionMessage`, `createdAt`; имеет `toArray()` / `fromArray()`.

## QueueManager и интеграция

`QueueManager` управляет несколькими соединениями-драйверами:

```php
use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\QueueManager;
use Renesans\Queue\QueueOptions;
use Renesans\Queue\WorkerOptions;

$registry = new HandlerRegistry();
$registry->register('mail.send', $sendMailHandler);

$manager = new QueueManager(
    drivers: [
        'memory' => new InMemoryQueueDriver(),
        'redis' => static fn (): RedisQueueDriver => new RedisQueueDriver($redisClient, new QueueOptions()),
    ],
    options: new QueueOptions(deadLetterQueueSuffix: 'failed'),
    resolver: $registry,
    defaultDriver: 'memory',
);

$manager->push('mail.send', ['to' => 'user@example.com']);
$manager->dispatch(new GenerateReport(42), 'reports', 'redis');
$manager->connection('redis');
$manager->queue('memory');
$manager->worker('redis', new WorkerOptions(maxJobs: 10));
$manager->size('default', 'redis');
$manager->failedJobs('default', 10, 'redis');
$manager->clear('default', 'redis');
$manager->purgeFailed('default', 'redis');
```

Также доступна фабрика из конфигурации:

```php
$manager = QueueManager::fromConfig([
    'default' => 'redis',
    'options' => [
        'default_queue' => 'default',
        'max_attempts' => 3,
        'retry_backoff' => 5,
        'retry_backoff_multiplier' => 2.0,
        'max_retry_backoff' => 3600,
        'visibility_timeout' => 60,
        'dead_letter_queue_suffix' => 'failed',
        'reserve_timeout' => 30,
    ],
    'connections' => [
        'memory' => [
            'driver' => 'memory',
        ],
        'redis' => [
            'driver' => 'redis',
            'client' => $redisClient,
            'prefix' => 'renesans:queue:',
            'payload_ttl' => 86400,
            'options' => [
                'visibility_timeout' => 90,
            ],
        ],
        'database' => [
            'driver' => 'database',
            'connection' => $connection,
            'table_prefix' => 'app_',
            'jobs_table' => null,
            'failed_table' => null,
        ],
    ],
], resolver: $registry, logger: $logger);
```

Пример подключения через ServiceProvider приложения:

```php
use Psr\Log\LoggerInterface;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\QueueManager;

final class QueueServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        $container = $app->getContainer();
        $container->singleton(HandlerRegistry::class, static fn (): HandlerRegistry => new HandlerRegistry(true));
        $container->singleton(QueueManager::class, static function (Application $app): QueueManager {
            $config = $app->getConfig();
            $container = $app->getContainer();

            return QueueManager::fromConfig(
                (array) $config->get('queue', []),
                resolver: $container->get(HandlerRegistry::class),
                logger: $container->get(LoggerInterface::class),
            );
        });
    }

    public function boot(Application $app): void
    {
    }
}
```

Зарегистрируйте обработчики в `HandlerRegistry` при старте приложения, затем используйте `QueueManager` из контейнера.

## Опции

`QueueOptions` (readonly):

| Поле | По умолчанию | Назначение |
| --- | --- | --- |
| `defaultQueue` | `default` | очередь по умолчанию |
| `maxAttempts` | `3` | максимальное число попыток |
| `retryBackoff` | `1` | базовая задержка повтора, сек |
| `retryBackoffMultiplier` | `2.0` | множитель экспоненциального backoff (>= 1) |
| `maxRetryBackoff` | `3600` | верхняя граница задержки, сек |
| `visibilityTimeout` | `60` | время скрытия зарезервированной задачи, сек |
| `deadLetterQueueSuffix` | `failed` | суффикс dead-letter очереди (`queue:failed`) |
| `reserveTimeout` | `30` | таймаут резервирования (опция конфигурации) |

`QueueOptions::fromArray()` принимает ключи `default_queue`, `max_attempts`, `retry_backoff`, `retry_backoff_multiplier`, `max_retry_backoff`, `visibility_timeout`, `dead_letter_queue_suffix`, `reserve_timeout`. Методы `retryBackoffFor(int $attempts)`, `deadLetterQueue(string $queue)`, `originalQueue(string $queue)`.

`WorkerOptions` (readonly): `maxJobs` (`0` — без лимита), `maxTime` (`null`), `memoryLimitBytes` (`0`), `sleepSeconds` (`0.1`), `visibilityTimeout` (`null` — из `QueueOptions`).

## Исключения

Все исключения лежат в `Renesans\Queue\Exception`:

- `QueueException` — базовое исключение;
- `InvalidJobException` — некорректная задача, payload, имя очереди, незарегистрированный callable;
- `JobHandlerNotFoundException` — обработчик не найден;
- `QueueDriverException` — ошибка драйвера, конфликт reservation token, ошибка БД/Redis-операции;
- `InvalidQueueMessageException` — некорректное JSON-сообщение/payload;
- `MaxAttemptsExceededException` — исключение для пользовательской логики исчерпания попыток (воркер обрабатывает лимит внутри и переводит задачу в dead-letter).

## Тесты

Тесты пакета включают unit-тесты InMemory, HandlerRegistry, Worker, QueueManager, QueueSchema, интеграционные тесты Redis и Database (SQLite, PostgreSQL, MySQL) на реальных сервисах `redis`, `postgres`, `mysql` из `docker-compose.yml`.

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Queue
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/queue
```
