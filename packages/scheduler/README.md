# renesans/scheduler

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Планировщик задач с cron-выражениями (5 полей), задачами и заданиями, защитой от повторного запуска в одну минуту, блокировками `withoutOverlapping`, хранилищами InMemory/Redis и демоном на event loop.

Пространство имён: `Renesans\Scheduler`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/scheduler":"0.1.0"}}}'
composer require renesans/scheduler:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Требования: PHP 8.6, `psr/log`, `renesans/coroutine`, `renesans/event-loop`; `renesans/redis` опционален (`suggest`) — нужен только для `RedisSchedulerStore`. Провайдер и команды вынесены в [`renesans/application-bindings`](../application-bindings/README.md).

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Scheduler\JobInterface;
use Renesans\Scheduler\Scheduler;

$scheduler = new Scheduler();

$scheduler->add('cleanup', '*/10 * * * *', static function (): void {
    // ...
});

$scheduler->daily('report', new class implements JobInterface {
    public function handle(): void
    {
        // ...
    }
}, hour: 9, minute: 0, timezone: 'Europe/Moscow');

$scheduler->everyMinute('sync', static function (): void {
    // ...
}, withoutOverlapping: true, lockTtlSeconds: 120);

$results = $scheduler->runDue();
```

## CronExpression

Конструктор и фабрика:

```php
use Renesans\Scheduler\CronExpression;

$cron = new CronExpression('*/5 * * * *', 'UTC');
$cron = CronExpression::parse('0 9 * * MON-FRI', 'Europe/Moscow');

$cron->expression(); // исходное выражение
$cron->timezone();   // 'Europe/Moscow'
```

Поддерживаются 5 полей: минута (0–59), час (0–23), день месяца (1–31), месяц (1–12 или `JAN`–`DEC`), день недели (0–7 или `SUN`–`SAT`, где `0` и `7` — воскресенье).

Синтаксис: `*`, `?` (только для дня месяца/дня недели, эквивалент `*`), списки `,`, диапазоны `-`, шаги `/` (`*/5`, `10-30/5`, `5/15`), имена месяцев и дней недели в любом регистре. Некорректные выражения и часовые пояса дают `InvalidCronExpressionException`.

Если и день месяца, и день недели ограничены (не `*`/`?`), используется OR-семантика как в классическом cron: совпадение по любому из полей. Если одно из них wildcard — учитывается только второе.

Методы:

- `matches(DateTimeInterface|int $timestamp, ?string $timezone = null): bool` — проверяет попадание минуты (секунды игнорируются). Часовой пояс по умолчанию — пояс выражения; `$timezone` переопределяет его. `DateTimeInterface` рассматривается как момент времени и переводится в выбранный пояс.
- `nextRunAfter(DateTimeInterface|int $timestamp, ?string $timezone = null): DateTimeImmutable` — следующая подходящая минута строго после `$timestamp`; возвращает дату в выбранном поясе. Учитывает високосные годы, переходы DST (несуществующее локальное время пропускается, повторяющееся при fall-back время рассматривается дважды) и ограничение поиска (около 10 лет). Если совпадений нет, выбрасывает `InvalidCronExpressionException`.
- `nextRunTimestampAfter(DateTimeInterface|int $timestamp, ?string $timezone = null): int` — то же в виде Unix-времени.

```php
$cron = CronExpression::parse('0 9 * * *', 'Europe/Moscow');
$next = $cron->nextRunAfter(new DateTimeImmutable('2025-01-01 05:00:00', new DateTimeZone('UTC')));
// 2025-01-01 09:00:00 +03:00
```

## Scheduler

Конструктор:

```php
new Scheduler(
    ?SchedulerStoreInterface $store = null,
    ?EventLoop $loop = null,
    ?LoggerInterface $logger = null,
    ?callable $clock = null,
    string $timezone = 'UTC',
);
```

`$clock` возвращает Unix-время (`int`) и используется для `runDue()` без явного времени и в демоне. По умолчанию — `time()`. `$timezone` — пояс для строковых cron-выражений, если у задачи он не указан.

Регистрация задач:

- `add(string $name, CronExpression|string $expression, callable|JobInterface $callback, ?string $timezone = null, bool $withoutOverlapping = false, int $lockTtlSeconds = 300): ScheduledTask`
- `schedule(...)` — синоним `add`.
- `everyMinute(...)`, `everyFiveMinutes(...)`, `hourly(...)` — готовые выражения.
- `daily(string $name, callable|JobInterface $callback, int $hour = 0, int $minute = 0, ?string $timezone = null, bool $withoutOverlapping = false, int $lockTtlSeconds = 300): ScheduledTask`
- `tasks(): array<string, ScheduledTask>`, `getTask(string $name): ?ScheduledTask`, `hasTask(string $name): bool`, `removeTask(string $name): void`, `store(): SchedulerStoreInterface`.

Имена задач уникальны; пустое имя, невалидный пояс, TTL ≤ 0 или повторная регистрация дают `InvalidSchedulerException`.

`ScheduledTask` — value object с полями `name`, `expression` (`CronExpression`), `handler` (`Closure|JobInterface`), `timezone`, `withoutOverlapping`, `lockTtlSeconds`. В `SchedulerServiceProvider` для строкового `handler` допускается также id сервиса контейнера или имя класса (резолвится лениво при запуске задачи).

### Следующие запуски

- `nextRunForTask(ScheduledTask $task, ?int $now = null): int` — ближайший запуск задачи строго после `$now` (или часов планировщика) с учётом её таймзоны; бросает `InvalidCronExpressionException`, если выражение никогда не совпадает.
- `nextRunAt(?int $now = null): ?int` — минимальный `nextRunForTask()` по всем задачам или `null`, если задач/совпадений нет.

`JobInterface`:

```php
interface JobInterface
{
    public function handle();
}
```

Реализация может объявить `handle(): void` или вернуть `Renesans\Coroutine\Future` — в последнем случае планировщик дождётся результата.

### `runDue(?int $now = null, ?float $taskTimeoutSeconds = 300.0): list<TaskResult>`

Запускает задачи, у которых cron совпадает с текущей минутой:

- не подходящие по расписанию задачи пропускаются и не попадают в результат;
- для подходящей задачи атомарно «занимается» минута через `SchedulerStoreInterface::claimRun()`; повторный вызов в ту же минуту возвращает `TaskStatus::Skipped`, а `lastRun` не перезаписывается;
- блокировка `withoutOverlapping` берётся ДО `claimRun()`, поэтому занятый лок или ошибка acquisition не «съедают» минуту; если лок занят — `TaskStatus::Locked`, задача не запускается; блокировка снимается в `finally` только владельцем; пока задача выполняется в корутине, TTL блокировки продлевается через `SchedulerLockRenewalInterface::renewLock()` (для InMemory/Redis);
- исключения задач перехватываются: результат `TaskStatus::Failed` с `error` (`Throwable`) и записью в лог, остальные задачи продолжают выполняться;
- `Future`, возвращённый задачей или `JobInterface::handle()`, ожидается через `await()` и ограничен `taskTimeoutSeconds` (`SchedulerOptions::$taskTimeoutSeconds`, по умолчанию `300.0`; `null` — явное отключение таймаута). По истечении таймаута задача прерывается, получает `TaskStatus::Failed`, блокировка освобождается, а тики демона продолжают работать (зависшая задача не замораживает планировщик). Для `Future`-задач `runDue()` нужно вызывать внутри корутины. Ограничение: синхронный блокирующий callback не может быть прерван таймаутом (он всё равно блокирует текущий event loop); при превышении лимита после возврата фиксируется как ошибка времени — изолируйте тяжёлые синхронные задачи в отдельный процесс/воркер.

`TaskResult` — `readonly`-класс с полями `taskName`, `status` (`TaskStatus`: `Success`, `Failed`, `Skipped`, `Locked`), `startedAt`, `durationSeconds`, `error` и методами `isSuccess()`, `isFailed()`, `isSkipped()`, `isLocked()`.

## SchedulerServiceProvider и конфигурация

`SchedulerServiceProvider` регистрирует `Scheduler` синглтоном из секции `scheduler`: хранилище
(`memory` по умолчанию или `redis`), таймзону (`UTC` по умолчанию), PSR-3 логгер (если
`LoggerInterface` зарегистрирован в контейнере) и задачи из `scheduler.tasks`. Провайдер ленив
и опционален; он также добавляет команды `schedule:run`, `schedule:work`, `schedule:list` в
`console.commands` без дублей.

```php
// config/scheduler.php
return [
    'timezone' => 'UTC',
    'store' => [
        'driver' => 'memory', // 'redis' + 'client' => RedisClient::class / экземпляр, 'prefix' => 'renesans:scheduler:'
    ],
    // 'store' => new \Renesans\Scheduler\InMemorySchedulerStore(), // готовый экземпляр
    // 'store' => 'redis', 'prefix' => 'renesans:scheduler:', // RedisClient из контейнера
    'tasks' => [
        [
            'name' => 'cleanup',
            'expression' => '*/10 * * * *', // или 'cron' => ...
            'handler' => static function (): void {
                // ...
            },
            'timezone' => 'Europe/Moscow', // необязательно
            'without_overlapping' => true,
            'lock_ttl_seconds' => 120,
        ],
        [
            'name' => 'report',
            'cron' => '0 9 * * *',
            'handler' => \App\Scheduler\ReportJob::class, // JobInterface, callable, id сервиса или класс
        ],
    ],
];

// config/app.php
'providers' => [
    // ...
    \Renesans\Bindings\Scheduler\SchedulerServiceProvider::class,
],
```

`tasks` может быть массивом или `Closure`/callable, возвращающим массив (фабрика задач,
получает `Application`). Задача поддерживает ключи `name`, `expression`/`cron`, `handler`,
`timezone`, `without_overlapping`/`withoutOverlapping`, `lock_ttl_seconds`/`lockTtlSeconds`.
Валидация (cron, таймзона, дубли имён, handler, store) выполняется уже при `register()`.
Redis-хранилище использует зарегистрированный `RedisClient` (или `store.client` как
экземпляр/id сервиса); созданный клиент не закрывается провайдером.

## CLI-команды

| Команда | Опции | Назначение |
| --- | --- | --- |
| `schedule:run` | — | Однократный `Scheduler::runDue()`: печатает статусы задач, код `1` при любой `Failed` |
| `schedule:work` | `--max-iterations=`, `--max-runtime=` (сек), `--no-immediate` | Демон: спит до ближайшего `nextRunAt()` одним таймером (без busy-loop), обрабатывает `SIGINT`/`SIGTERM` |
| `schedule:list` | — | Таблица задач: имя, выражение, таймзона, следующий запуск, `withoutOverlapping`, TTL блокировки |

```bash
php bin/console schedule:run
php bin/console schedule:list
php bin/console schedule:work --max-runtime=3600
php bin/console schedule:work --no-immediate
```

`schedule:work` вызывает `Scheduler::work(new SchedulerOptions(...))`: первый тик выполняется
сразу (если не передан `--no-immediate`), затем планируется один `EventLoop::delay()` до
ближайшей due-минуты; после тика — снова сон до следующей. При `SIGTERM`/`SIGINT` цикл
останавливается, дожидаясь завершения текущего тика/задачи (включая `Future`), поэтому
`withoutOverlapping`-блокировки освобождаются в `finally` задачи. `--max-iterations` и
`--max-runtime` ограничивают работу (удобно для тестов/контейнеров), после остановки код `0`.

Пример systemd-юнита:

```ini
[Service]
User=www-data
WorkingDirectory=/srv/app
ExecStart=/usr/bin/php /srv/app/bin/console schedule:work
Restart=always
RestartSec=2
KillSignal=SIGTERM
TimeoutStopSec=30
```

При нескольких экземплярах используйте `RedisSchedulerStore` (атомарный `claimRun` и
`withoutOverlapping`-локи). Альтернатива демону — системный cron раз в минуту:

```cron
* * * * * cd /srv/app && /usr/bin/php bin/console schedule:run >> /var/log/app-schedule.log 2>&1
```

`schedule:run` использует `claimRun()`, поэтому безопасен для параллельных запусков cron и
контейнеров.

## Хранилища

`SchedulerStoreInterface`:

```php
public function claimRun(string $taskName, int $timestamp): bool;
public function lastRun(string $taskName): ?int;
public function clearRun(string $taskName): void;
public function acquireLock(string $taskName, string $owner, int $ttlSeconds): bool;
public function releaseLock(string $taskName, string $owner): bool;
public function isLocked(string $taskName): bool;
```

Опциональный интерфейс `SchedulerLockRenewalInterface::renewLock(string $taskName, string $owner, int $ttlSeconds): bool` реализован `InMemorySchedulerStore` и `RedisSchedulerStore` (Lua проверяет владельца) и используется продлением `withoutOverlapping`-лока. Сторонние store без него продолжают работать без продления.

### `InMemorySchedulerStore`

Подходит для тестов и одиночного процесса. Поддерживает инъекцию часов `new InMemorySchedulerStore(?callable $clock = null)` для проверки истечения TTL блокировок.

### `RedisSchedulerStore`

```php
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Scheduler\RedisSchedulerStore;

$store = new RedisSchedulerStore(
    new RedisClient(RedisOptions::fromArray($config)),
    'renesans:scheduler:',
);
```

Ключи: `<prefix>last:<task>` и `<prefix>lock:<task>`.

- `claimRun` выполняется атомарным Lua-скриптом: минута занимается только одним вызовом даже при нескольких процессах/клиентах.
- `acquireLock` использует `SET key owner NX EX ttl`.
- `releaseLock` выполняется Lua-скриптом и удаляет ключ только если владелец совпадает; чужая попытка возвращает `false`.
- ошибки Redis и вызов вне корутины оборачиваются в `SchedulerStoreException`; некорректные аргументы дают `InvalidSchedulerException`.

Redis-клиент корутиновый, поэтому работу с `RedisSchedulerStore` (в том числе `Scheduler::runDue()` и `daemon()`) выполняйте внутри корутины.

## Демон и интеграция

`daemon(?SchedulerOptions $options = null)` и его синоним `runLoop(...)` запускают цикл на `EventLoop`:

```php
use Renesans\Scheduler\SchedulerOptions;

$scheduler->daemon(new SchedulerOptions(
    tickIntervalSeconds: 1.0,
    maxIterations: null,
    maxRuntimeSeconds: null,
    runImmediately: true,
));
```

- тики ставятся через `EventLoop::repeat()` с интервалом `tickIntervalSeconds` (без busy-wait), каждый тик выполняется в корутине; если предыдущий тик ещё не завершился, новый не накладывается;
- `runImmediately: true` делает дополнительный первый тик сразу при старте;
- `maxIterations` и `maxRuntimeSeconds` ограничивают работу (удобно для тестов и разовых запусков); `null` — без ограничения;
- `stop()` останавливает цикл и отменяет таймеры; если в этот момент выполняется тик/задача, остановка откладывается до его завершения (graceful). Демон также слушает `SIGINT`/`SIGTERM` (если доступен pcntl) и корректно освобождает ресурсы/локи в `finally`;
- `isRunning()` сообщает, запущен ли цикл; повторный вход в `daemon()`/`runLoop()` во время работы даёт `InvalidSchedulerException`.

Некорректные опции (неположительный/нечисловой интервал, `maxIterations < 1`, неположительный `maxRuntimeSeconds`) дают `InvalidSchedulerException`.

Пример CLI-команды для cron/systemd (для сна до ближайшей due-минуты используйте `work()`;
`daemon()` тикает с фиксированным `tickIntervalSeconds`):

```php
$scheduler = new Scheduler(store: $redisStore, logger: $logger);
$scheduler->add('cleanup', '*/10 * * * *', static function (): void {
    // ...
});
$scheduler->work(new SchedulerOptions(maxRuntimeSeconds: 3600));
// или фиксированный тик:
// $scheduler->daemon(new SchedulerOptions(tickIntervalSeconds: 1.0));
```

Если запуск через системный cron раз в минуту, достаточно `runDue()`:

```php
$results = $scheduler->runDue();

foreach ($results as $result) {
    if ($result->isFailed()) {
        // $result->taskName, $result->error
    }
}
```

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Scheduler
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/scheduler
```

Тесты `RedisSchedulerStoreTest` требуют доступный Redis (сервис `redis` в `docker-compose.yml`, переменные `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_DB`). Unit-тесты `SchedulerServiceProviderTest`/`SchedulerCommandTest` покрывают конфигурацию задач, хранилища, CLI `schedule:run`/`schedule:list`/`schedule:work` (включая сон до следующей due-минуты и graceful shutdown по `SIGTERM`).
