# Очереди и планировщик

Пакеты: [`renesans/queue`](https://github.com/ivlev-dev/renesans/blob/main/packages/queue/README.md),
[`renesans/scheduler`](https://github.com/ivlev-dev/renesans/blob/main/packages/scheduler/README.md) и
[`renesans/application-bindings`](https://github.com/ivlev-dev/renesans/blob/main/packages/application-bindings/README.md) (ServiceProvider'ы,
`ConsoleKernel` и CLI-команды).

Доменные пакеты поставляют классы очередей/планировщика, а service provider'ы, `ConsoleKernel` и
CLI-команды — `renesans/application-bindings`. Провайдеры ленивы: если вы не добавили их в
`app.providers` и не запросили сервисы из контейнера, они не влияют на приложение. Graceful
shutdown фоновых процессов работает при наличии `ext-pcntl` (опционально/`suggest`).

## Очереди: конфигурация и провайдер

```php
<?php

declare(strict_types=1);

// config/queue.php
return [
    'default' => 'database',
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
            // RedisClient берётся из контейнера, если не указан 'client'.
            // 'client' => RedisClient::class,
            'prefix' => 'renesans:queue:',
            'payload_ttl' => 86400,
        ],
        'database' => [
            'driver' => 'database',
            // ConnectionInterface берётся из контейнера (OrmServiceProvider),
            // либо укажите имя сервиса/соединения: 'connection' => 'default'.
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
```

```php
<?php

declare(strict_types=1);

// config/app.php
return [
    'providers' => [
        \Renesans\Bindings\Logger\LoggerServiceProvider::class,
        \Renesans\Bindings\Orm\OrmServiceProvider::class,
        \Renesans\Bindings\Queue\QueueServiceProvider::class,
    ],
];
```

`Renesans\Bindings\Queue\QueueServiceProvider` регистрирует `HandlerRegistry` с отключённым
автоинстанцированием классов (`new HandlerRegistry()`), `JobHandlerResolverInterface`,
`WorkerOptions`, `QueueManager`, `Queue`, `Worker` и добавляет в `console.commands` команды
`queue:work`, `queue:failed`, `queue:retry`, `queue:flush`. Явное `new HandlerRegistry(true)` или
регистрация обработчиков требуется для классов обработчиков по имени (по умолчанию — только
зарегистрированные callable/`JobHandlerInterface`). Таблицы очереди для database-драйвера
создаются/обновляются через `QueueSchema::create()`/`upgrade()` (см. [`database.md`](database.md)).

Во время выполнения долгой задачи `Worker` автоматически продлевает lease/visibility timeout
через `QueueLeaseRenewalInterface::renew()` (реализован InMemory/Redis/Database драйверами;
проверяет reservation token) в отдельной корутине и останавливает продление перед
`ack`/`release`/`fail`. Это не даёт другому воркеру перехватить задачу дольше
`visibility_timeout` и не приводит к двойному выполнению; ошибки продления логируются и не
прерывают обработку. Сторонние драйверы/декораторы могут реализовать интерфейс опционально.

Обработчики регистрируйте в `HandlerRegistry` из контейнера:

```php
$registry = $app->get(\Renesans\Queue\HandlerRegistry::class);
$registry->register('mail.send', static function (array $payload): void {
    // ...
}, 'Отправка письма');
```

## Очереди: CLI-команды

```bash
php bin/console queue:work --connection=redis --queue=default
php bin/console queue:work --once
php bin/console queue:work --stop-when-empty --sleep=0.05
php bin/console queue:work --max-jobs=100 --max-time=3600 --max-memory=256
php bin/console queue:failed --connection=database --limit=20
php bin/console queue:retry all
php bin/console queue:retry <failed-job-id>
php bin/console queue:flush
```

- `queue:work` поддерживает `--connection`, `--queue`, `--once`,
  `--stop-when-empty`, `--max-jobs`, `--max-time` (сек), `--max-memory` (МБ), `--sleep` (сек).
  `--once` = один job и выход (в том числе если очередь пуста).
- `queue:failed` показывает таблицу failed-задач (id, очередь, job, попытки, время UTC,
  исключение).
- `queue:retry` принимает id или `all`, возвращает задачи в исходную очередь с `attempts = 0`
  и сохранённым `maxAttempts`; неизвестный id даёт код возврата `1`.
- `queue:flush` удаляет failed-задачи очереди (драйверный `purgeFailed`).
- Код возврата `0` — успех/graceful stop, `1` — ошибка конфигурации, опции или драйвера.

## Graceful shutdown воркеров

`queue:work` устанавливает обработчики `SIGTERM`/`SIGINT` через `pcntl_signal` с
`pcntl_async_signals(true)` (если доступен `ext-pcntl`; расширение опционально/`suggest`, без него
сигналы не перехватываются, поэтому для production-демонов установите его) и вызывает
`Worker::requestStop()`. Воркер:

1. завершает текущую задачу (`ack` при успехе, `release` с backoff при повторе,
   `fail` в dead-letter после исчерпания попыток);
2. не резервирует следующую задачу и выходит с причиной `stopped` (код `0`);
3. восстанавливает предыдущие обработчики сигналов; `Application::shutdown()` закрывает пулы
   БД/Redis и остальные disposable-ресурсы.

Для постоянного демона используйте systemd или supervisor, а не `--once`/`--stop-when-empty`:

```ini
# /etc/systemd/system/app-queue.service
[Unit]
Description=Renesans queue worker
After=network.target

[Service]
User=www-data
WorkingDirectory=/srv/app
ExecStart=/usr/bin/php /srv/app/bin/console queue:work --max-jobs=1000 --max-time=3600 --max-memory=256
Restart=always
RestartSec=2
KillSignal=SIGTERM
TimeoutStopSec=30

[Install]
WantedBy=multi-user.target
```

```ini
; /etc/supervisor/conf.d/app-queue.conf
[program:app-queue]
command=php /srv/app/bin/console queue:work --max-time=3600 --max-memory=256
directory=/srv/app
user=www-data
autostart=true
autorestart=true
stopasgroup=true
stopsignal=TERM
stopwaitsecs=30
numprocs=2
```

`--max-jobs`/`--max-time`/`--max-memory` ограничивают время жизни воркера — менеджер процессов
перезапустит его, что защищает от утечек памяти. Параметры можно задать и в `queue.worker`.

## Планировщик: конфигурация и задачи

```php
<?php

declare(strict_types=1);

// config/scheduler.php
return [
    'timezone' => 'UTC',
    'store' => [
        'driver' => 'redis', // для нескольких инстансов; 'memory' — для одного процесса/тестов
        'client' => \Renesans\Redis\RedisClient::class,
        'prefix' => 'renesans:scheduler:',
    ],
    'tasks' => [
        [
            'name' => 'cleanup',
            'expression' => '*/10 * * * *',
            'handler' => static function (): void {
                // ...
            },
            'without_overlapping' => true,
            'lock_ttl_seconds' => 120,
        ],
        [
            'name' => 'daily-report',
            'cron' => '0 9 * * *',
            'handler' => \App\Scheduler\ReportJob::class, // JobInterface/callable/id сервиса/класс
            'timezone' => 'Europe/Moscow',
        ],
    ],
];
```

```php
// config/app.php
'providers' => [
    // ...
    \Renesans\Bindings\Scheduler\SchedulerServiceProvider::class,
],
```

`tasks` может быть массивом или `Closure`/callable, возвращающим массив (фабрика получает
`Application`). Задачи можно добавлять и программно через `$app->get(Scheduler::class)->add(...)`
— существующий API планировщика не меняется. `Renesans\Bindings\Scheduler\SchedulerServiceProvider` регистрирует
`Scheduler` с хранилищем `memory`/`redis`, таймзоной, логгером и добавляет команды
`schedule:run`, `schedule:work`, `schedule:list`.

Выполнение задач ограничено по времени: `Scheduler::runDue(?int $now = null, ?float
$taskTimeoutSeconds = 300.0)` и `SchedulerOptions::$taskTimeoutSeconds` (по умолчанию `300.0`
секунд; `null` — явное отключение таймаута). `Future`-задача по истечении таймаута прерывается,
получает `TaskStatus::Failed` с ошибкой, блокировка `withoutOverlapping` освобождается в
`finally`, и тики демона продолжают работать — зависшая задача больше не замораживает
планировщик. `schedule:work` выполняет тики с этим дефолтом.

## Планировщик: CLI-команды

```bash
php bin/console schedule:list
php bin/console schedule:run
php bin/console schedule:work
php bin/console schedule:work --max-runtime=3600
php bin/console schedule:work --no-immediate
```

- `schedule:run` — однократный `Scheduler::runDue()`, печатает `[success|failed|skipped|locked]`
  по задачам и возвращает `1`, если хотя бы одна задача упала. Подходит для системного cron:
  `* * * * * cd /srv/app && php bin/console schedule:run`.
- `schedule:work` — демон: выполняет немедленный тик (если не передан `--no-immediate`), затем
  спит одним таймером до ближайшего `Scheduler::nextRunAt()` (без busy-loop), после тика снова
  планирует сон до следующей due-минуты. `--max-iterations`/`--max-runtime` ограничивают цикл.
- `schedule:list` — таблица зарегистрированных задач: выражение, таймзона, следующий запуск
  (`nextRunForTask()`), `withoutOverlapping`, TTL блокировки.

По `SIGTERM`/`SIGINT` (при наличии `ext-pcntl`) демон завершает текущий тик (включая
`Future`-задачи, ограниченные `taskTimeoutSeconds`), освобождает `withoutOverlapping`-блокировки
в `finally` и выходит с кодом `0`. Для нескольких экземпляров используйте `RedisSchedulerStore` —
`claimRun()` и блокировки атомарны.

```ini
# /etc/systemd/system/app-schedule.service
[Unit]
Description=Renesans scheduler worker
After=network.target

[Service]
User=www-data
WorkingDirectory=/srv/app
ExecStart=/usr/bin/php /srv/app/bin/console schedule:work
Restart=always
RestartSec=2
KillSignal=SIGTERM
TimeoutStopSec=30

[Install]
WantedBy=multi-user.target
```

## Мониторинг failed-задач

`queue:failed` — простая CLI-проверка dead-letter хранилища; для автоматизации используйте
`QueueManager::failedJobs($queue, $limit, $connection)` (тот же источник данных, что и команда) и
`QueueManager::size($queue, $connection)` для размера активной/отложенной/зарезервированной
очереди. Метрики и health-проверки приложения можно построить поверх этих вызовов через
`renesans/observability` (см. [`production.md`](production.md)).
