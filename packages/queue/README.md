# renesans/queue

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Очереди задач для Renesans: безопасная JSON-сериализация сообщений, драйверы InMemory / Redis / Database, воркеры с повторами, экспоненциальным backoff, visibility timeout и dead-letter хранилищем.

Пространство имён: `Renesans\Queue`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/queue":"0.1.0"}}}'
composer require renesans/queue:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Пакет использует PSR-3 логгер, `renesans/database`, `renesans/coroutine`, `renesans/event-loop`; `renesans/redis` опционален (`suggest`) и нужен только для `RedisQueueDriver`. Провайдер и команды вынесены в [`renesans/application-bindings`](../application-bindings/README.md). Для Redis-драйвера нужен `RedisClient`, для database-драйвера — любой `ConnectionInterface` (SQLite, PostgreSQL, MySQL, пул соединений или ORM).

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

Сообщение `QueueMessage` — readonly value object: `id` (UUID v4), `queue`, `jobClass`, `payload`, `attempts`, `maxAttempts`, `availableAt`, `createdAt`, `timeout`, `uniqueId`, `reservationToken`, `metadata` (строковые служебные поля, например `traceparent`/`tracestate`). `Queue::push(..., ?float $timeout = null, ?string $uniqueId = null)` принимает таймаут обработки и ключ дедупликации: уникальный `uniqueId` не ставит дубликат, пока задача находится в очереди/в работе (InMemory/Redis/Database), и освобождается после ack/fail/delete. `payloadTtlSeconds` в Redis при истечении тела перемещает задачу в dead-letter (`ExpiredJobException`), а не теряет её молча; повреждённый JSON также перемещается в dead-letter (`CorruptJobException`) и не блокирует воркер. Payload и сообщение кодируются только через JSON (`DefaultJobSerializer` / `JobSerializerInterface`); `unserialize()` не используется, object injection исключён.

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

Также можно регистрировать замыкания и любые callable. `HandlerRegistry` хранит обработчики, метки (`register($name, $handler, $label, $isolated = false)`, `label()`, `labels()`), умеет находить имя зарегистрированного callable (`nameFor()`). По умолчанию автоматическое инстанцирование классов по имени из сообщения отключено (безопасность); включается явно `new HandlerRegistry(true)` и создаёт класс, реализующий `JobHandlerInterface`, если у него нет обязательных аргументов конструктора. При отсутствии обработчика бросается `JobHandlerNotFoundException`.

Блокирующий обработчик (CPU-цикл, `usleep`, синхронный I/O), который не отдаёт управление event loop, можно пометить как изолируемый: зарегистрировать с `isolated: true` или реализовать маркерный интерфейс `IsolatedJobHandlerInterface` (расширяет `JobHandlerInterface`). Такой обработчик выполняется в отдельном процессе через `pcntl_fork`, а родительский воркер продолжает крутить event loop и продлевать lease (см. раздел ниже).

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

Встроенные драйверы также реализуют `FailedJobRetryInterface::retryFailed(string $queue, ?string $id = null): int`: переносят одну failed-задачу по id или все failed-задачи очереди обратно в исходную очередь с `attempts = 0` и сохранённым `maxAttempts`. Метод доступен через `Queue::retryFailed()` / `QueueManager::retryFailed()` и CLI `queue:retry`; сторонние драйверы могут реализовать интерфейс опционально.

Опциональная возможность `QueueLeaseRenewalInterface::renew(QueueMessage $message, int $now, int $visibilityTimeout): int` продлевает `reservedUntil` активной задачи с проверкой reservation token; её реализуют InMemory/Redis/Database драйверы. Воркер автоматически вызывает продление в корутине, пока выполняется долгая задача, и останавливает его перед `ack`/`release`/`fail`. Вне корутины используется централизованный планировщик `LeaseRenewer`: один общий обработчик `SIGUSR2` (с сохранением/восстановлением предыдущего handler'а и async-настройки, refcount для нескольких renewer'ов) лишь выставляет флаг, без сетевого/файлового I/O; I/O продления выполняется в основном цикле через `LeaseRenewer::dispatchPending()` (воркер вызывает его в цикле). Таймерный дочерний процесс отправляет сигнал с точностью до 10 мс; интервал продления строго меньше visibility timeout (`max(0.05, min(timeout/5, 5))`, для timeout=1с — 0.2с). Полностью блокирующий синхронный обработчик без корутин/изоляции не уступает управление, поэтому для него lease не продлевается внутри handler'а — используйте корутину или `IsolatedJobHandlerInterface`/`isolated: true`; в синхронном режиме без pcntl продление выполняется только на точках `dispatchPending()`. Сторонние драйверы и декораторы могут реализовать интерфейс или пробросить его к внутреннему драйверу (включая `InstrumentedQueueDriver`). Ошибки `reserve()` логируются, воркер делает backoff и продолжает цикл; `reserveTimeout` ограничивает ожидание reserve в корутине. `QueueMessage::timeout` ограничивает выполнение `Future`-обработчика (для синхронного обработчика превышение фиксируется после возврата как `TimeoutException`).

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

`QueueSchema` также умеет отдавать SQL для миграций: `toSql('sqlite'|'pgsql'|'mysql')` / `statements()`, `dropSql($driver)`. Имена таблиц по умолчанию — `queue_jobs` и `queue_failed_jobs`; можно передать свои: `new QueueSchema('app_', 'jobs_custom', 'jobs_failed')`. Правила префикса: пустая строка либо `[A-Za-z_][A-Za-z0-9_]*`, не длиннее 16 символов. Схема идемпотентна (`CREATE TABLE IF NOT EXISTS`, `CREATE INDEX IF NOT EXISTS`; для MySQL индексы объявляются в `CREATE TABLE`). `create()` дополнительно вызывает `upgrade()`.

**Обновление существующей БД:** колонка `metadata` и уникальный индекс `(queue, unique_id)` добавлены в схему; `QueueSchema::upgrade(ConnectionInterface $connection, ?Closure $onWarning = null)` (SQLite/PostgreSQL/MySQL, вызывается из `create()`) идемпотентно добавляет `metadata` (`ALTER TABLE ... ADD COLUMN metadata`), создаёт отсутствующие обычные индексы/уникальный индекс и при отсутствии таблиц создаёт их. Без `upgrade()`/повторного `create()` старые таблицы падают на `INSERT` при `push()`. Если в legacy-таблице есть дубли `(queue, unique_id)` с непустым `unique_id`, уникальный индекс не создаётся (данные не удаляются), а сообщение уходит в `$onWarning` или `error_log`; устраните дубли и повторите `upgrade()`. Старые строки после миграции читаются с `metadata = []`.

Поля `queue_jobs`: `id`, `queue`, `job_class`, `payload` (JSON), `attempts`, `max_attempts`, `available_at`, `reserved_at`, `reserved_until`, `reservation_token`, `timeout`, `unique_id`, `metadata` (JSON), `created_at`, `failed_at`; уникальный индекс по `(queue, unique_id)`. Поля failed-таблицы: `id`, `queue`, `job_class`, `payload`, `attempts`, `max_attempts`, `available_at`, `created_at`, `failed_at`, `exception_class`, `exception_message`.

```php
use Renesans\Queue\QueueSchema;

$schema = new QueueSchema('app_');
$schema->upgrade($connection, static function (string $message): void {
    error_log($message);
});
// или $schema->create($connection) — также идемпотентно создаст/обновит схему
```

Резервирование атомарно: транзакция выбирает доступную задачу (PostgreSQL/MySQL — `FOR UPDATE SKIP LOCKED`) и условным `UPDATE ... WHERE reserved_until IS NULL OR reserved_until <= ?` помечает её; при гонке/блокировке операция повторяется. Повреждённый payload после резервирования помечается failed и удаляется из jobs, не блокируя очередь. Для нескольких конкурентных воркеров передайте `ConnectionPool` или соединение с пулом.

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
        $this->schema->upgrade($connection);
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
- на время выполнения долгой задачи воркер продлевает lease/visibility timeout через `QueueLeaseRenewalInterface`, чтобы задачу не перехватил другой воркер; ошибки продления логируются и не прерывают обработку;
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

`$worker->run($queue, $maxJobs, $sleepSeconds)` — основной цикл; `$worker->work($queueFacade, $workerOptions, $queueName)` — запуск через фасад `Queue`. `WorkerOptions` поддерживает `stopWhenEmpty` (остановиться, когда очередной `reserve()` вернул `null`, причина `empty`). При необходимости graceful-остановки по сигналу вызывайте `requestStop()` из обработчика сигнала или хука — воркер завершит текущую задачу и выйдет.

### Изоляция блокирующих обработчиков

Обычный корутинный путь не меняется: обработчик выполняется в текущей корутине, а `LeaseRenewer` продлевает lease, пока обработчик уступает управление event loop. Если обработчик полностью блокирует процесс (например, долгий CPU-цикл или синхронный I/O), lease не продлевается внутри той же корутины. Для таких задач пометьте обработчик `IsolatedJobHandlerInterface` или зарегистрируйте его с `isolated: true`:

```php
$registry->register('report.build', new BuildReportHandler(), 'Построение отчёта', isolated: true);

final class BuildReportHandler implements \Renesans\Queue\IsolatedJobHandlerInterface
{
    public function handle(array $payload, \Renesans\Queue\QueueMessage $message): mixed
    {
        return null;
    }
}
```

```php
$worker = new Worker($driver, $registry, $options, $logger);
$worker->run('default');
```

В изолированном режиме воркер запускает обработчик в дочернем процессе (`pcntl_fork`), сам остаётся в event loop, продолжает продлевать lease через `QueueLeaseRenewalInterface::renew` и после завершения ребёнка выполняет штатный `ack`/`release`/`fail`. Исключение обработчика передаётся в родителя с исходными классом и сообщением, поэтому retry/backoff/dead-letter и `JobResult` работают как обычно.

Ограничения изолированного режима:

- требуется расширение `pcntl`; при его отсутствии воркер один раз логирует warning и выполняет обработчик inline (lease во время блокировки не продлевается);
- обработчик должен завершаться синхронно: возврат `Future` в изолированном режиме считается ошибкой;
- изменения памяти/свойств объектов в дочернем процессе не видны родителю (copy-on-write после `pcntl_fork`), а общие открытые соединения/блокировки должны быть безопасны после fork; для блокирующего CPU-кода без общей мутабельной памяти это штатный сценарий.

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
$manager->retryFailed('default', null, 'redis'); // все failed-задачи; или id вторым аргументом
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

### `QueueServiceProvider` и конфигурация

`QueueServiceProvider` регистрирует в контейнере `HandlerRegistry` (если не зарегистрирован вручную),
`JobHandlerResolverInterface`, `WorkerOptions` из `queue.worker`, `QueueManager`, `Queue` и
`Worker`; зависимости Redis/БД берутся из контейнера или конфигурации соединения. Провайдер
опционален, ленив (сервисы создаются при первом `get()`) и заодно добавляет команды
`queue:work`, `queue:failed`, `queue:retry`, `queue:flush` в `console.commands`.

```php
// config/queue.php
return [
    'default' => 'redis', // имя соединения по умолчанию (иначе первое из connections)
    'options' => [
        'default_queue' => 'default',
        'max_attempts' => 3,
        'retry_backoff' => 5,
        'retry_backoff_multiplier' => 2.0,
        'max_retry_backoff' => 3600,
        'visibility_timeout' => 60,
        'dead_letter_queue_suffix' => 'failed',
    ],
    'connections' => [
        'memory' => ['driver' => 'memory'],
        'redis' => [
            'driver' => 'redis',
            // 'client' => RedisClient::class, // или зарегистрированный RedisClient в контейнере
            'prefix' => 'renesans:queue:',
            'payload_ttl' => 86400,
        ],
        'database' => [
            'driver' => 'database',
            // 'connection' => ConnectionInterface::class, // или имя сервиса/соединения БД
            'table_prefix' => 'app_',
        ],
    ],
    'worker' => [
        'max_jobs' => 0,
        'max_time' => null,
        'memory_limit_bytes' => 0,
        'sleep_seconds' => 0.1,
        'visibility_timeout' => null,
        'stop_when_empty' => false,
    ],
];

// config/app.php
'providers' => [
    // ...
    \Renesans\Bindings\Queue\QueueServiceProvider::class,
],
```

Без секции `queue` (или с пустыми `connections`) провайдер поднимает `default` с
`InMemoryQueueDriver` — удобно для тестов и dev. Для Redis-соединения зарегистрируйте
`RedisClient` в контейнере (или укажите `client` как экземпляр/имя сервиса); для database —
`ConnectionInterface` (или укажите `connection` как экземпляр/имя сервиса, в том числе имена из
`OrmServiceProvider`). `queue.worker` парсится в `WorkerOptions::fromArray()`.

Обработчики регистрируйте в `HandlerRegistry` из контейнера (провайдер создаёт его с
`new HandlerRegistry()`, автоинстанцирование по имени отключено), например в своём `AppServiceProvider::register()`/`boot()`. Опции конкретного connection переопределяют глобальные и передаются в `Queue`/`Worker`; при необходимости можно явно создать `new HandlerRegistry(true)`.

## CLI-команды

Команды попадают в `ConsoleKernel` автоматически при регистрации `QueueServiceProvider`
(добавляются в `console.commands` без дублей). Все команды выполняют операции драйвера внутри
корутины, поэтому работают с `InMemoryQueueDriver`, `DatabaseQueueDriver` и `RedisQueueDriver`.

| Команда | Опции / аргументы | Назначение |
| --- | --- | --- |
| `queue:work` | `--connection=`, `--queue=`, `--once`, `--stop-when-empty`, `--max-jobs=`, `--max-time=`, `--max-memory=` (MB), `--sleep=` (сек) | Запуск воркера; по `SIGTERM`/`SIGINT` завершает текущую задачу и выходит с кодом `0` |
| `queue:failed` | `--connection=`, `--queue=`, `--limit=` | Таблица failed-задач: id, очередь, job, попытки, время (UTC), исключение |
| `queue:retry <id\|all>` | `--connection=`, `--queue=` | Вернуть одну failed-задачу по id или все обратно в очередь (код `1`, если id не найден) |
| `queue:flush` | `--connection=`, `--queue=` | Удалить все failed-задачи очереди (dead-letter списка) |

По умолчанию `--queue` берётся из `queue.options.default_queue`. `--once` эквивалентен
`--max-jobs=1 --stop-when-empty`. Ненулевой код возврата (`1`) — ошибка конфигурации/опции,
недоступный драйвер или исключение команды.

```bash
php bin/console queue:work --connection=redis --queue=default
php bin/console queue:work --once
php bin/console queue:work --stop-when-empty --sleep=0.05
php bin/console queue:work --max-jobs=100 --max-time=3600 --max-memory=256
php bin/console queue:failed --connection=database --limit=20
php bin/console queue:retry all
php bin/console queue:flush
```

### Graceful shutdown и systemd/supervisor

`queue:work` устанавливает обработчики `SIGTERM`/`SIGINT` (через `pcntl_signal` +
`pcntl_async_signals`) и вызывает `Worker::requestStop()`: текущая задача доводится до конца
(`ack`/`release`/`fail`), новая не резервируется, обработчики сигналов восстанавливаются, после
чего `Application::shutdown()` освобождает пулы БД/Redis и другие disposable-ресурсы. Второй
сигнал также лишь повторяет `requestStop()`.

Пример systemd-юнита:

```ini
[Service]
User=www-data
WorkingDirectory=/srv/app
ExecStart=/usr/bin/php /srv/app/bin/console queue:work --max-jobs=1000 --max-time=3600 --max-memory=256
Restart=always
RestartSec=2
KillSignal=SIGTERM
TimeoutStopSec=30
```

Для supervisor: `command=php /srv/app/bin/console queue:work --max-time=3600`,
`stopasgroup=true`, `stopsignal=TERM`, `stopwaitsecs=30`, `autorestart=true`. Ограничители
`--max-jobs`/`--max-time`/`--max-memory` позволяют периодически перезапускать воркер (защита от
утечек памяти); `--stop-when-empty` и `--once` используйте для разовых прогонов/cron, а не для
постоянного демона.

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

`WorkerOptions` (readonly): `maxJobs` (`0` — без лимита), `maxTime` (`null`), `memoryLimitBytes` (`0`), `sleepSeconds` (`0.1`), `visibilityTimeout` (`null` — из `QueueOptions`), `stopWhenEmpty` (`false`). `WorkerOptions::fromArray()` принимает ключи `max_jobs`, `max_time`, `memory_limit_bytes`, `sleep_seconds`, `visibility_timeout`, `stop_when_empty`.

## Исключения

Все исключения лежат в `Renesans\Queue\Exception`:

- `QueueException` — базовое исключение;
- `InvalidJobException` — некорректная задача, payload, имя очереди, незарегистрированный callable;
- `JobHandlerNotFoundException` — обработчик не найден;
- `QueueDriverException` — ошибка драйвера, конфликт reservation token, ошибка БД/Redis-операции;
- `InvalidQueueMessageException` — некорректное JSON-сообщение/payload;
- `MaxAttemptsExceededException` — исключение для пользовательской логики исчерпания попыток (воркер обрабатывает лимит внутри и переводит задачу в dead-letter).

## Тесты

Тесты пакета включают unit-тесты InMemory, HandlerRegistry, Worker, WorkerIsolation (блокирующий CPU-обработчик дольше visibility timeout, ошибки и Future в изолированном режиме, fallback без pcntl), QueueManager, QueueSchema, `QueueServiceProvider`/`QueueCommandTest` (CLI `queue:work`/`failed`/`retry`/`flush`, graceful shutdown по сигналу, failed-job retry), а также интеграционные тесты Redis и Database (SQLite, PostgreSQL, MySQL) на реальных сервисах `redis`, `postgres`, `mysql` из `docker-compose.yml`.

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Queue
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/queue
```
