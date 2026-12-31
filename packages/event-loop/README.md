# renesans/event-loop

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Event loop для PHP 8.6, построенный на нативном Polling API (`Io\Poll\Context`, `Io\Poll\Backend`, `Io\Poll\Watcher`) без C-расширений и `stream_select()`. Поддерживает таймеры, потоки ввода-вывода, сигналы POSIX и две очереди колбэков.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/event-loop":"0.1.0"}}}'
composer require renesans/event-loop:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Требуется PHP `^8.6`. Для работы с сигналами нужно расширение `pcntl`.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\EventLoop\Timer;

$loop = new EventLoop();

$loop->queue(static function (): void {
    echo "микрозадача\n";
});

$loop->defer(static function (): void {
    echo "конец тика\n";
});

$ticks = 0;
$repeat = null;

$repeat = $loop->repeat(0.01, static function () use (&$ticks, &$repeat): void {
    echo 'тик ' . (++$ticks) . "\n";

    if ($ticks === 3 && $repeat instanceof Timer) {
        $repeat->cancel();
    }
});

$loop->delay(0.05, static function (string $tag): void {
    echo "задержка: {$tag}\n";
}, 'DONE');

$loop->run();
```

`delay()` и `repeat()` дополнительно передают в колбэк все аргументы после колбэка. Задержка и интервал принимаются как `int` (секунды), `float` (секунды с долями) или `Time\Duration`. Отрицательные значения и нулевой интервал `repeat()` отклоняются с `InvalidArgumentException`.

## Основные классы

- [`EventLoop`](src/EventLoop.php) — самостоятельный экземпляр цикла; конструктор `__construct(Backend $backend = Backend::Auto, ?callable $clock = null, ?callable $sleeper = null, ?PollWaiter $pollWaiter = null, int $maxTimers = 100000, int $maxStreamWatchers = 100000, int $maxQueuedCallbacks = 2000000, int $timerBatchLimit = 1024)`.
- [`Loop`](src/Loop.php) — статический фасад: `get()`, `scoped(EventLoop, callable, ...$args)`, `set(EventLoop)`, `reset()` и прокси-методы (`queue()`, `defer()`, `delay()`, `repeat()`, `onReadable()`, `onWritable()`, `onStream()`, `onSignal()`, `run()`, `runOnce()`, `stop()`, `isRunning()`).
- [`Timer`](src/Timer.php) — возвращается из `delay()`/`repeat()`, методы `cancel()`, `isActive()`.
- [`StreamWatcher`](src/StreamWatcher.php) — возвращается из `onReadable()`/`onWritable()`/`onStream()`, методы `cancel()`, `isActive()`, `getStream()`, `isReadable()`, `isWritable()`, `isOneShot()`.
- [`SignalWatcher`](src/SignalWatcher.php) — возвращается из `onSignal()`, методы `cancel()`, `isActive()`, `getSignals()`.

## API цикла

| Метод | Назначение |
|-------|------------|
| `queue(callable $cb, ...$args)` | Микрозадача: выполняется в начале тика до опроса I/O и таймеров. |
| `defer(callable $cb, ...$args)` | Колбэк конца тика: выполняется после обработки I/O и таймеров. |
| `delay(Duration\|int\|float $d, callable $cb, ...$args): Timer` | Однократный таймер. |
| `repeat(Duration\|int\|float $i, callable $cb, ...$args): Timer` | Периодический таймер с положительным интервалом. |
| `onReadable($stream, callable $cb, bool $oneShot = false): StreamWatcher` | Ожидание читаемости потока; колбэк получает `($stream, StreamWatcher)`. |
| `onWritable($stream, callable $cb, bool $oneShot = false): StreamWatcher` | Ожидание готовности потока к записи. |
| `onStream($stream, ?callable $onReadable, ?callable $onWritable, bool $oneShot = false): StreamWatcher` | Регистрация обоих направлений на потоке. |
| `onSignal(int\|array $signals, callable $cb): SignalWatcher` | Обработка сигналов; колбэк получает `(int $signal, SignalWatcher)`. |
| `run(): void` | Крутит цикл, пока есть работа (таймеры, watcher'ы, колбэки). |
| `runOnce(?Duration $timeout = null): bool` | Выполняет один тик, возвращает `true`, если была выполнена работа. |
| `stop(): void` | Останавливает цикл после текущего шага; оставшиеся таймеры не срабатывают. |
| `isRunning(): bool` | Запущен ли цикл. |
| `isIdle(): bool` | Нет ли таймеров, watcher'ов и колбэков. |
| `getBackend(): Backend` | Используемый backend Polling API. |
| `getPollFailureCount(): int`, `getConsecutivePollFailures(): int`, `getPollBackoffCount(): int` | Диагностика ошибок ожидания poll и backoff. |
| `setErrorHandler(?callable $handler): void` | Обработчик `Throwable`, которые не были обработаны (например, из `go()` или исключений в колбэках). |

## Особенности поведения

- `run()` и `runOnce()` бросают `LoopAlreadyRunningException`, если вызваны повторно из работающего цикла. Исключения из колбэков передаются error handler; если он не задан, исключение пробрасывается из `run()`.
- Потоки переводятся в неблокирующий режим. Повторная регистрация `onReadable()` на тот же поток без снятия предыдущего читающего колбэка бросает `LogicException`; `onReadable()` и `onWritable()` на один поток возвращают общий `StreamWatcher`.
- При `oneShot = true` watcher автоматически снимается после первого срабатывания. При ошибке, hang-up или закрытии потока watcher также снимается.
- Сигналы используют процессный реестр с единым обработчиком и pipe на каждый цикл: один сигнал доставляется всем зарегистрированным `EventLoop`. Прежние `pcntl`-обработчики и состояние `pcntl_async_signals()` восстанавливаются после снятия последнего watcher'а сигнала; `SIGKILL`/`SIGSTOP` отклоняются. Ошибки poll с `ERROR_INTERRUPTED` (EINTR) не считаются сбоем. `delay()`/`repeat()` отклоняют `NAN`/`INF`/переполнение. Активные таймеры, watcher'ы и очереди ограничены параметрами конструктора; `LimitExceededException` сигнализирует о переполнении. Колбэки исполняются в контексте своего цикла (`Loop::get()` возвращает диспетчерский `EventLoop`).
- Статический фасад `Loop` лениво создаёт цикл по умолчанию. Это удобный fallback для кода вне контекста; если запускаете несколько независимых сценариев в одном процессе, используйте `Loop::scoped($loop, $callback, ...$args)` или `Loop::reset()` между ними.
- `Loop::scoped()` привязывает явный цикл к текущему контексту выполнения (Fiber-локально для кода внутри Fiber): `Loop::get()` и прокси-методы фасада возвращают этот цикл. Вложенные вызовы перекрывают внешний контекст и восстанавливают его после выхода, в том числе при исключении или приостановке Fiber. Другие Fiber сохраняют собственный контекст.
- `Loop::set()`/`Loop::reset()` управляют только процессным циклом по умолчанию и не перекрывают активный `Loop::scoped()`-контекст. Внутри корутин `renesans/coroutine` `Loop::get()` возвращает цикл этой корутины.

## Интеграция

На этом пакете построены [`renesans/coroutine`](../coroutine/README.md), серверы, DNS-клиент, БД-драйверы и `HttpKernel` из [`renesans/application`](../application/README.md). `renesans/coroutine` использует `EventLoop` для «спящих» корутин и ожидания потоков, а приложение — для graceful shutdown по сигналам.

## Тесты

```bash
make test ARGS="--testsuite=EventLoop"
# или внутри контейнера php:
docker compose exec -T php ./vendor/bin/phpunit packages/event-loop/tests
```
