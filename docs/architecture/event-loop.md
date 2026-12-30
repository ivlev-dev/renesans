# Event loop и корутины

Пакеты: [`renesans/event-loop`](https://github.com/ivlev-dev/renesans/blob/main/packages/event-loop/README.md),
[`renesans/coroutine`](https://github.com/ivlev-dev/renesans/blob/main/packages/coroutine/README.md).

## Event loop на Polling API

```mermaid
flowchart TD
    Start["Loop::run()"] --> Tick["Тик цикла"]
    Tick --> Micro["Очередь queue: микрозадачи"]
    Micro --> Poll["Io\\Poll\\Context poll с таймаутом до ближайшего таймера"]
    Poll --> Timers["Созревшие таймеры delay/repeat"]
    Poll --> IO["Readable/Writable watchers потоков"]
    Poll --> Signals["Signal watchers"]
    Timers --> Defer["Очередь defer: конец тика"]
    IO --> Defer
    Signals --> Defer
    Defer --> Check{"Есть работа?"}
    Check -->|да| Tick
    Check -->|нет| Stop["run() завершён"]
    Stop --> Idle["Цикл idle или stop()"]
```

- `EventLoop` создаётся с `Backend::Auto` (нативный Polling API PHP 8.6); `EventLoop::tick()`
  декомпозирован на внутренние методы (257→82 строки) без изменения поведения.
- `Loop` — статический фасад: `get()`, `scoped(EventLoop $loop, callable $callback, mixed ...$args): mixed`,
  `set()`, `reset()` и прокси-методы к циклу текущего контекста.
- `queue()` — микрозадачи до опроса I/O, `defer()` — колбэки конца тика.
- `delay()`/`repeat()` возвращают `Timer` с `cancel()`/`isActive()`; аргументы после колбэка
  передаются в колбэк.
- `onReadable()`/`onWritable()`/`onStream()` возвращают `StreamWatcher`; потоки переводятся в
  неблокирующий режим; повторная регистрация читателя без снятия — `LogicException`.
- `onSignal()` использует `pcntl_async_signals(true)` и внутренний pipe; после отмены последнего
  watcher'а восстанавливается `SIG_DFL`. `ext-pcntl` необязателен (`suggest`): без него сам цикл
  и таймеры/потоки работают, а `onSignal()` бросает `EventLoopException` (`Signal handling requires
  the pcntl extension`).
- `run()` выходит, когда нет таймеров/watcher'ов/колбэков; `runOnce()` выполняет один тик;
  `stop()` прерывает цикл на следующем шаге. Ошибки колбэков уходят в `setErrorHandler()`, иначе
  пробрасываются из `run()`.

## Fiber-локальный контекст цикла и корутины

- `Loop::scoped()` привязывает явный `EventLoop` к текущему контексту выполнения через
  `Internal\LoopContext` (Fiber-локальный стек): `Loop::get()` и все прокси-методы (`queue()`,`
  `defer()`, `delay()`, `onReadable()`, `run()` и т.д.) обращаются к этому циклу. Вложенные
  `Loop::scoped()` перекрывают внешний контекст и восстанавливают его после выхода, в том числе
  при исключении или приостановке Fiber; другие Fiber сохраняют собственный контекст.
- `Loop::set()`/`Loop::reset()` управляют только процессным циклом по умолчанию (fallback), когда
  активного `scoped()`-контекста нет. Это удобно для CLI/точки входа, но не перекрывает активный
  контекст корутины.
- `Coroutine` исполняет пользовательский callback внутри `Loop::scoped($loop, ...)`, поэтому
  внутри корутины `Loop::get()` возвращает именно её цикл, даже если рядом работают корутины на
  других `EventLoop`. Текущая корутина определяется через `Internal\CoroutineContext` (активный
  Fiber + `WeakMap`); статическое поле `Coroutine::$current` удалено. `Coroutine::getCurrent()`/
  `getCurrentId()` возвращают `null` вне корутины (включая чужой Fiber).

```php
<?php

declare(strict_types=1);

use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;

$loop = new EventLoop();

Loop::scoped($loop, static function () use ($loop): void {
    // внутри callback (и его корутин) Loop::get() === $loop
    Loop::delay(0.01, static function (): void {});
    Loop::run();
});

// Вне scoped-контекста снова действует fallback-цикл Loop::set()/reset().
```

## Корутины

```mermaid
classDiagram
    class Future {
      +isPending()
      +isSettled()
      +await(token)
      +then(onFulfilled, onRejected)
      +catch(onRejected)
      +finally(onFinally)
      +map(mapper)
      +all(futures)
      +race(futures)
      +any(futures)
    }
    class Deferred {
      +getFuture()
      +resolve(value)
      +reject(error)
    }
    class Coroutine {
      +getId()
      +isTerminated()
      +cancel(reason)
      +getFuture()
    }
    class CancellationSource {
      +getToken()
      +cancel(reason)
    }
    class Channel {
      +send(value, token)
      +receive(token)
      +close()
    }
    class Mutex {
      +lock(token)
      +unlock()
      +synchronized(callback)
    }
    class TaskGroup {
      +spawn(callback)
      +await(token)
      +cancel(reason)
    }
    Future <.. Deferred : создаёт
    Coroutine --> Future : результат
    CancellationSource --> Future : отмена
    TaskGroup --> Future : порождает
    Channel --> Coroutine : приостанавливает
    Mutex --> Coroutine : приостанавливает
```

`async(callable, ...$args): Future` создаёт корутину и возвращает её результат; ошибка остаётся в
`Future` до `await()`. Каждая корутина выполняется в собственном Fiber с Fiber-локальным контекстом
цикла (`Loop::scoped()`), поэтому несколько корутин на разных `EventLoop` не делят глобальный
мутабельный `Coroutine::$current`; `Coroutine::getCurrent()`/`getCurrentId()` читают контекст
текущего Fiber. `go()` запускает корутину без ожидания результата и возвращает `Coroutine`;
необработанная ошибка уходит в error handler цикла. `async()`/`go()` только ставят старт в очередь,
поэтому нужен запущенный `Loop::run()`.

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

    $both = await(Future::all([$user, $orders]));
    echo json_encode($both, JSON_UNESCAPED_UNICODE) . "\n";
});

Loop::run();
```

## Синхронизация и отмена

- `Channel($capacity = 0)` — рандеву при 0 или буфер; `trySend()`/`tryReceive()` неблокирующие;
  после `close()` ожидающие получают `ChannelClosedException`.
- `Mutex` — нереентерабельная блокировка с FIFO-ожиданием; `Semaphore($permits)` — счётный
  семафор; `WaitGroup` — ожидание завершения группы задач.
- `TaskGroup` — `spawn()`, `await()` (результаты в порядке spawn); первая ошибка отменяет остальных
  и пробрасывается из `await()`.
- `CancellationSource`/`CancellationToken` поддерживаются `delay()`, `await()`, `Channel`, `Mutex`,
  `Semaphore`, `WaitGroup`, `TaskGroup`; `Coroutine::cancel()` отменяет ожидающую корутину.
- `Future::all()` сохраняет ключи и отклоняется первым отклонением; `race()` завершается первым
  завершившимся Future; `any()` возвращает первый успешный или `AggregateException`.

## Как это используется в стеке

- `DI` — асинхронные фабрики, `getAsync()`, `withScope()` и авто-scope на корутину (контекст
  корутины Fiber-локальный; см. `Container::withScope()`).
- `Database`, `Redis`, `HTTP-клиент`, `DNS` — внутри корутины ожидают I/O, не блокируя цикл.
- `HttpServer` и `TcpServer` — каждый handler соединения/HTTP/2-потока выполняется в корутине.
- `HttpKernel`/`Runtime` — graceful shutdown и перезагрузка по сигналам через `onSignal()`
  (при отсутствии `ext-pcntl` `HttpKernel::run()` работает без обработчиков сигналов, а `Runtime`
  требует `pcntl`/`posix`).
- `DevServer` — супервизор опрашивает inotify-батчи с таймаутом, не блокируя обработку сигналов.
