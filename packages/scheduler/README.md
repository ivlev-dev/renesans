# renesans/scheduler

Планировщик задач с cron-выражениями (5 полей), задачами и заданиями, защитой от повторного запуска в одну минуту, блокировками `withoutOverlapping`, хранилищами InMemory/Redis и демоном на event loop.

Пространство имён: `Renesans\Scheduler`.

## Установка

```bash
composer require renesans/scheduler
```

Требования: PHP 8.6, `psr/log`, `renesans/coroutine`, `renesans/event-loop`, `renesans/redis`.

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
- `nextRunAfter(DateTimeInterface|int $timestamp, ?string $timezone = null): DateTimeImmutable` — следующая подходящая минута строго после `$timestamp`; возвращает дату в выбранном поясе. Учитывает високосные годы, переходы DST (несуществующее локальное время пропускается) и ограничение поиска (около 10 лет). Если совпадений нет, выбрасывает `InvalidCronExpressionException`.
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

`ScheduledTask` — value object с полями `name`, `expression` (`CronExpression`), `handler` (`Closure|JobInterface`), `timezone`, `withoutOverlapping`, `lockTtlSeconds`.

`JobInterface`:

```php
interface JobInterface
{
    public function handle();
}
```

Реализация может объявить `handle(): void` или вернуть `Renesans\Coroutine\Future` — в последнем случае планировщик дождётся результата.

### `runDue(?int $now = null): list<TaskResult>`

Запускает задачи, у которых cron совпадает с текущей минутой:

- не подходящие по расписанию задачи пропускаются и не попадают в результат;
- для подходящей задачи атомарно «занимается» минута через `SchedulerStoreInterface::claimRun()`; повторный вызов в ту же минуту возвращает `TaskStatus::Skipped`, а `lastRun` не перезаписывается;
- при `withoutOverlapping: true` берётся блокировка с TTL и токеном владельца; если она занята — `TaskStatus::Locked`, задача не запускается; блокировка снимается в `finally` только владельцем;
- исключения задач перехватываются: результат `TaskStatus::Failed` с `error` (`Throwable`) и записью в лог, остальные задачи продолжают выполняться;
- `Future`, возвращённый задачей или `JobInterface::handle()`, ожидается через `await()`; для этого `runDue()` с такими задачами нужно вызывать внутри корутины.

`TaskResult` — `readonly`-класс с полями `taskName`, `status` (`TaskStatus`: `Success`, `Failed`, `Skipped`, `Locked`), `startedAt`, `durationSeconds`, `error` и методами `isSuccess()`, `isFailed()`, `isSkipped()`, `isLocked()`.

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
- `stop()` останавливает цикл и отменяет таймеры; демон также слушает `SIGINT`/`SIGTERM` (если доступен pcntl) и корректно освобождает ресурсы в `finally`;
- `isRunning()` сообщает, запущен ли цикл; повторный вход в `daemon()`/`runLoop()` во время работы даёт `InvalidSchedulerException`.

Некорректные опции (неположительный/нечисловой интервал, `maxIterations < 1`, неположительный `maxRuntimeSeconds`) дают `InvalidSchedulerException`.

Пример CLI-команды для cron/systemd:

```php
$scheduler = new Scheduler(store: $redisStore, logger: $logger);
$scheduler->add('cleanup', '*/10 * * * *', static function (): void {
    // ...
});
$scheduler->daemon(new SchedulerOptions(tickIntervalSeconds: 1.0));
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

Тесты `RedisSchedulerStoreTest` требуют доступный Redis (сервис `redis` в `docker-compose.yml`, переменные `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_DB`).
