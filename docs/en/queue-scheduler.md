# Queues and scheduler

Packages: [`renesans/queue`](https://github.com/ivlev-dev/renesans/blob/main/packages/queue/README.md) and
[`renesans/scheduler`](https://github.com/ivlev-dev/renesans/blob/main/packages/scheduler/README.md); service providers, console commands
and `ConsoleKernel` live in [`renesans/application-bindings`](https://github.com/ivlev-dev/renesans/blob/main/packages/application-bindings/README.md)
(`Renesans\Bindings\<Domain>`). Providers are lazy: not registering them in `app.providers` and
not requesting their services leaves the application unaffected. Workers and scheduler stores must
run inside coroutines/EventLoop. `ext-pcntl` is optional (`suggest`): without it `queue:work`/
`schedule:work` do not intercept signals (install it for graceful daemons).

## Queue configuration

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
            'prefix' => 'renesans:queue:',
            'payload_ttl' => 86400,
        ],
        'database' => [
            'driver' => 'database',
            'table_prefix' => 'app_', // QueueSchema creates queue_jobs/queue_failed_jobs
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

Register providers in `config/app.php`:

```php
'providers' => [
    \Renesans\Bindings\Logger\LoggerServiceProvider::class,
    \Renesans\Bindings\Orm\OrmServiceProvider::class,
    \Renesans\Bindings\Queue\QueueServiceProvider::class,
],
```

`Renesans\Bindings\Queue\QueueServiceProvider` registers `HandlerRegistry` (with automatic class
instantiation disabled: `new HandlerRegistry()`; use explicit `new HandlerRegistry(true)` or register
handlers for class-name jobs), `JobHandlerResolverInterface`, `WorkerOptions`,
`QueueManager`, `Queue`, `Worker`, and adds console commands `queue:work`, `queue:failed`,
`queue:retry`, `queue:flush`. Register handlers in `HandlerRegistry` from the container:

```php
$registry = $app->get(\Renesans\Queue\HandlerRegistry::class);
$registry->register('mail.send', static function (array $payload): void {
    // ...
}, 'Send email');
```

Payloads are serialized as JSON only (no PHP `unserialize`). `Worker` reserves jobs with a
visibility timeout, retries with exponential backoff
(`retryBackoff * multiplier^(attempts-1)` capped by `maxRetryBackoff`), moves exhausted jobs to the
dead-letter queue, supports `requestStop()`, `maxJobs`, `maxTime`, `memoryLimitBytes`,
`stopWhenEmpty`. While a long-running job executes, `Worker` automatically renews the lease /
visibility timeout via `QueueLeaseRenewalInterface::renew()` (implemented by InMemory/Redis/
Database drivers with reservation-token checks) from a coroutine and stops it before
`ack`/`release`/`fail`; renewal errors are logged without aborting the job. Drivers:
`InMemoryQueueDriver`, `RedisQueueDriver` (atomic Lua operations), `DatabaseQueueDriver`
(SQLite/PostgreSQL/MySQL via `QueueSchema`). Queue tables for the database driver are created or
updated with `QueueSchema::create()/upgrade()` (`toSql('sqlite'|'pgsql'|'mysql')` or as a migration);
existing tables need `upgrade()`/`create()` to add `metadata` and indexes.

## Queue CLI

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

`queue:work` options: `--connection`, `--queue`, `--once`, `--stop-when-empty`, `--max-jobs`,
`--max-time` (seconds), `--max-memory` (MB), `--sleep` (seconds). `queue:failed` prints failed jobs;
`queue:retry` accepts an id or `all` and resets `attempts = 0` keeping `maxAttempts`; `queue:flush`
removes failed jobs. Exit code `0` on success/graceful stop, `1` on configuration/option/driver
error.

`queue:work` installs `SIGTERM`/`SIGINT` handlers via `pcntl_signal`/`pcntl_async_signals(true)`
when `ext-pcntl` is available and calls `Worker::requestStop()`: the current job is completed
(ack/release/fail), no new job is reserved, and the worker exits with code `0`. Without `pcntl`
the worker runs without signal interception. Run it as a systemd/supervisor daemon with
`Restart=always`, `KillSignal=SIGTERM`, `TimeoutStopSec=30`, and optional `--max-jobs/--max-time/
--max-memory` to recycle processes.

## Scheduler

```php
<?php

declare(strict_types=1);

// config/scheduler.php
return [
    'timezone' => 'UTC',
    'store' => [
        'driver' => 'redis', // for multi-instance; 'memory' for one process/tests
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
            'handler' => \App\Scheduler\ReportJob::class,
            'timezone' => 'Europe/Moscow',
        ],
    ],
];
```

Register `\Renesans\Bindings\Scheduler\SchedulerServiceProvider::class` in `app.providers`. `tasks` may be an
array or a `Closure`/callable returning an array (receives `Application`). Tasks can also be added
programmatically via `$app->get(Scheduler::class)->add(...)`.

`Scheduler` supports 5-field cron expressions (`CronExpression`), timezones/DST, `runDue()` with
atomic `claimRun()` and `withoutOverlapping` locks. Task execution is bounded by
`taskTimeoutSeconds` (default `300.0` seconds in `SchedulerOptions` and
`runDue(?int $now = null, ?float $taskTimeoutSeconds = 300.0)`; `null` explicitly disables the
timeout): a hung `Future` task is interrupted, marked `TaskStatus::Failed`, releases its
`withoutOverlapping` lock in `finally`, and daemon ticks keep running instead of freezing.
`RedisSchedulerStore` uses Lua to claim a minute and `SET NX EX` for locks.
`Renesans\Bindings\Scheduler\SchedulerServiceProvider` registers the scheduler and commands
`schedule:run`, `schedule:list`, `schedule:work`.

```bash
php bin/console schedule:list
php bin/console schedule:run
php bin/console schedule:work
php bin/console schedule:work --max-runtime=3600
php bin/console schedule:work --no-immediate
```

- `schedule:run` — one `Scheduler::runDue()` pass, prints
  `[success|failed|skipped|locked]` per task, exits `1` if any task failed. Suitable for system cron:
  `* * * * * cd /srv/app && php bin/console schedule:run`.
- `schedule:work` — daemon: immediate tick (unless `--no-immediate`), then sleeps with a single timer
  until the next `Scheduler::nextRunAt()` (no busy-loop); `--max-iterations`/`--max-runtime` bound the
  loop. Handles `SIGTERM`/`SIGINT`, finishes the current tick (including `Future` tasks), releases
  `withoutOverlapping` locks in `finally`, exits `0`.
- `schedule:list` — table of registered tasks: cron expression, timezone, next run, overlap flag/TTL.

For monitoring failed jobs use `QueueManager::failedJobs($queue, $limit, $connection)` and
`QueueManager::size($queue, $connection)`; build Prometheus/health metrics on top with
`renesans/observability`.

## Limitations

- No built-in web dashboard/API for failed jobs; use CLI and `QueueManager`.
- `InMemory` drivers/stores are per process; use Redis/SQL for multiple workers/instances and
  `withoutOverlapping` locks need shared storage (`RedisSchedulerStore`).
- Queue payloads are JSON; closures/resources/objects are not supported (register handlers by id).
- No automatic retry on SMTP/HTTP errors unless the handler throws/returns failure as queue contract
  requires; no exactly-once delivery guarantee.
- `schedule:work`/`queue:work` need `ext-pcntl` for graceful `SIGTERM`/`SIGINT` handling (optional
  `suggest`; absent — signals are not intercepted) and must run in the container/CLI with event
  loop; systemd/supervisor should restart them on exit.
- Dead-letter jobs stay in storage until `queue:flush`/`purgeFailed`; monitor their growth.

See also: [Russian queue/scheduler guide](../guides/queue-scheduler.md),
[Database and migrations](database.md), [Observability](../guides/observability-logging.md).
