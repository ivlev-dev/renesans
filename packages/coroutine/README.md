# renesans/coroutine

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Корутины на PHP Fiber поверх [`renesans/event-loop`](../event-loop/README.md): `async`/`await`, `Future`/`Deferred`, каналы, мьютексы, семафоры, группы задач и отмена с токенами.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/coroutine":"0.1.0"}}}'
composer require renesans/coroutine:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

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

    /** @var array{string, int} $both */
    $both = await(Future::all([$user, $orders]));
    echo json_encode($both, JSON_UNESCAPED_UNICODE) . "\n";
});

Loop::run();
```

`async()` и `go()` только ставят старт корутины в очередь цикла, поэтому цикл нужно запустить (`Loop::run()` или `runOnce()`). Внутри корутины доступны `await()`, `delay()`, `Channel::receive()` и другие блокирующие для корутины операции.

## Функции

Пространство имён `Renesans\Coroutine` (файл [`src/functions.php`](src/functions.php)):

- `async(callable $callback, mixed ...$args): Future` — создаёт корутину и возвращает её результат как `Future`; необработанная ошибка сохраняется в `Future` и бросается при ожидании. Если отклонённый `Future` так и не был обработан (`await`/`catch`/`then`/`finally`) и покинут, ошибка перенаправляется в error handler event loop (или всплывает из `Loop::run()`), как у `go()`; отмена корутины не репортится.
- `go(callable $callback, mixed ...$args): Coroutine` — запускает корутину без ожидания результата; необработанная ошибка перенаправляется в error handler event loop (или всплывает из `Loop::run()`).
- `await(Future $future, ?CancellationToken $token = null): mixed` — дождаться результата (только внутри корутины).
- `delay(Duration|int|float $seconds, ?CancellationToken $token = null): void` — приостановить корутину, не блокируя цикл; `0` уступает управление очереди.
- `sleep(...)` — синоним `delay()`.
- `timeout(Future $future, Duration|int|float $seconds, ?string $message = null): Future` — возвращает `Future`, отклоняемый `TimeoutException` по истечении срока; исходная операция не отменяется.
- `awaitReadable($stream, ?CancellationToken $token = null): void` и `awaitWritable(...)` — дождаться готовности потока; если поток закрыт/снят извне или произошла ошибка event loop, ожидание отклоняется `StreamClosedException`.
- `streamIsEof(mixed $stream): bool` — проверка EOF по кэшированному флагу `eof` из `stream_get_meta_data()` без I/O и без `feof()`/`SSL_peek()`; возвращает `true` для не-ресурса. Используется в non-blocking read-циклах, чтобы не переносить уже полученный TLS-record в `SSL_pending()`, невидимый для `Io\Poll\Context::wait()`.
- `all(iterable $futures)`, `race(iterable $futures)`, `any(iterable $futures)` — обёртки над `Future::all()/race()/any()`.

## Future и Deferred

[`Future`](src/Future.php):

- Состояние: `isPending()`, `isSettled()`, `isFulfilled()`, `isRejected()`.
- `await(?CancellationToken $token = null): mixed`.
- `then(callable $onFulfilled, ?callable $onRejected = null): Future`, `catch(callable $onRejected): Future`, `finally(callable $onFinally): Future`, `map(callable $mapper): Future`. Колбэки `then`/`catch`/`finally` выполняются асинхронно через очередь цикла.
- `Future::all($futures)` ждёт все и возвращает массив с сохранением ключей; при первом отклонении отклоняется им же.
- `Future::race($futures)` завершается первым завершившимся `Future` (успехом или ошибкой); пустой список — `InvalidArgumentException`.
- `Future::any($futures)` возвращает первый успешный результат, а если отклонены все — `AggregateException` с массивом ошибок по ключам. Проигравшие/лишние подписки комбинаторов отписываются при первом завершении/отказе; элементы iterable валидируются как `Future`.

[`Deferred`](src/Deferred.php) — ручное управление `Future`:

```php
use Renesans\Coroutine\Deferred;

$deferred = new Deferred();
$future = $deferred->getFuture();
$deferred->resolve('готово');
```

`resolve()`/`reject()` нельзя вызывать дважды (`LogicException`). Доступны `isSettled()`, `await(?CancellationToken)`. Методы `onSettleImmediate()`/`whenSettled()` предназначены для внутренней интеграции; `whenSettled(\Closure(bool, mixed): void $handler): int` планирует вызов через очередь цикла и возвращает id подписки (`0`, если уже settled; отписка — `unsubscribeHandler(int $id)`). Сигнатура возврата изменена с `void` на `int` (BC-замечание: код, ожидающий `void`, обычно игнорирует результат).

## Отмена

[`CancellationSource`](src/CancellationSource.php) создаёт [`CancellationToken`](src/CancellationToken.php):

```php
use Renesans\Coroutine\CancellationSource;
use function Renesans\Coroutine\{async, delay};

$source = new CancellationSource();
$token = $source->getToken();

$future = async(static function () use ($token): void {
    delay(5, $token);
});

async(static function () use ($source): void {
    delay(0.01);
    $source->cancel();
});
```

- `cancel(?\Throwable $reason = null)` идемпотентен; без причины отмена бросает `OperationCancelledException`.
- `CancellationToken`: `isCancelled()`, `getReason()`, `throwIfCancelled()`, `onCancel(callable)` (колбэки вызываются в порядке регистрации; если токен уже отменён — сразу; исключения колбэков не останавливают остальные, а первое пробрасывается после их вызова).
- Токен поддерживают `delay()`, `Future::await()`, `Channel::send()/receive()`, `Mutex::lock()/synchronized()`, `Semaphore::acquire()`, `WaitGroup::wait()`, `TaskGroup::await()`.
- `Coroutine::cancel(?Throwable $reason = null)` отменяет корутины, ожидающие `Future`, канал, мьютекс и т.п.

## Синхронизация и каналы

- [`Channel`](src/Channel.php) — буферизованный канал; `new Channel($capacity = 0)`, где `0` — рандеву. Методы `send($value, ?CancellationToken)`, `receive(?CancellationToken)`, неблокирующие `trySend($value): bool` и `tryReceive(&$value): bool`, `close()`, `capacity()`, `length()`, `isClosed()`. После `close()` ожидающие получатели и отправители получают `ChannelClosedException`; повторный `close()` безопасен.
- [`Mutex`](src/Mutex.php) — нереентерабельная блокировка: `lock(?CancellationToken)`, `tryLock(): bool`, `unlock()` (только владелец-корутина), `synchronized(callable, ?CancellationToken): mixed`, `isLocked()`. Ожидающие получают блокировку в порядке FIFO; при завершении или отмене владельца блокировка освобождается и передаётся следующему ожидающему.
- [`Semaphore`](src/Semaphore.php) — `new Semaphore($permits)`, `acquire(int $permits = 1, ?CancellationToken)`, `tryAcquire(int $permits = 1): bool`, `release(int $permits = 1)`, `getAvailable()`, `getMaxPermits()`. FIFO; освобождение сверх максимума — `LogicException`.
- [`WaitGroup`](src/WaitGroup.php) — счётчик: `add(int $delta = 1)` (только положительный), `done()`, `wait(?CancellationToken)`, `getCount()`. `wait()` при нуле возвращается сразу даже вне корутины.
- [`TaskGroup`](src/TaskGroup.php) — `spawn(callable, ...$args): Future`, `await(?CancellationToken): array` (результаты в порядке spawn), `cancel(?Throwable)`, `close()`, `getPendingCount()`, `count()`. При первой ошибке дочерней задачи группа отменяет остальных, закрывается и пробрасывает эту ошибку из `await()`. `close()` запрещает новые `spawn()`, но даёт запущенным завершиться. Отмена ожидающего `await()` (через `Coroutine::cancel`) отменяет дочерние задачи и закрывает группу. Необработанные ошибки дочерних `spawn()` репортируются в error handler цикла, если группа не ожидалась через `await()`/`cancel()`.

## Coroutine API

[`Coroutine`](src/Coroutine.php): `create()`, `createOn(EventLoop)`, `createOnImmediate()`, `getCurrent()`, `getCurrentId()`, `requireCurrent()`, `getId()`, `isStarted()`, `isRunning()`, `isSuspended()`, `isTerminated()`, `getLoop()`, `getFuture()`, `cancel()`, `onComplete()`, `suspend(?callable $onCancel)`, `resume()`, `resumeWithError()`, `yieldCurrent()`. `create()`/`createOn()` планируют старт через очередь цикла; `createOnImmediate()` стартует сразу.

Текущая корутина определяется по активному Fiber через `WeakMap` (`Coroutine::getCurrent()`/`getCurrentId()` возвращают `null` вне корутины, в том числе внутри чужого Fiber). Каждая корутина выполняет пользовательский код внутри `Loop::scoped($loop, ...)`, поэтому `Loop::get()` и прокси-методы `Loop` внутри неё указывают на её собственный `EventLoop`, а несколько корутин на разных циклах не разделяют глобальный mutable-контекст. После завершения или отмены корутины ссылка на неё удаляется из контекстного `WeakMap`.

## Интеграция

Используется напрямую в [`renesans/di`](../di/README.md) (асинхронные фабрики, `getAsync()`, `withScope()`), [`renesans/database`](../database/README.md) (все операции БД требуют корутину), [`renesans/dns`](../dns/README.md), `http-client`, `redis` и серверах. Для синхронного запуска корутинной операции из обычного кода используйте `Renesans\Database\CoroutineRunner::run()` или собственный цикл с `async()` + `Loop::run()`.

## Тесты

```bash
make test ARGS="--testsuite=Coroutine"
docker compose exec -T php ./vendor/bin/phpunit packages/coroutine/tests
```
