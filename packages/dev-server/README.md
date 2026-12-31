# renesans/dev-server

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Dev-супервизор для любого серверного процесса (HTTP, WebSocket, TCP, кастомного) с наблюдением за файлами через Linux inotify и автоматическим перезапуском дочернего процесса.

Пространство имён: `Renesans\DevServer`.

Требования: PHP 8.6 и расширения `ext-inotify`, `ext-pcntl`, `ext-posix` (Linux).

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/dev-server":"0.1.0"}}}'
composer require renesans/dev-server:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\DevServer\DevServer;
use Renesans\DevServer\DevServerOptions;

$server = new DevServer(
    [PHP_BINARY, __DIR__ . '/public/index.php'],
    new DevServerOptions(
        watchPaths: [__DIR__ . '/public', __DIR__ . '/src', __DIR__ . '/config', __DIR__ . '/bootstrap.php'],
        ignorePatterns: ['vendor', 'node_modules', '.git', 'storage', 'var', '.phpunit.cache'],
        extensions: ['php', 'env', 'json', 'xml', 'yaml', 'yml'],
        workingDirectory: __DIR__,
        env: ['HTTP_ADDRESS' => '127.0.0.1:8080'],
    ),
);

exit($server->run());
```

Команда может быть списком аргументов (`[PHP_BINARY, 'server.php']` — запуск напрямую без shell) или строкой (запуск через shell). Пустая команда отклоняется `InvalidArgumentException`.

## API

### DevServerOptions

`final readonly class DevServerOptions` — все параметры необязательны, значения валидируются в конструкторе:

| Параметр | По умолчанию | Назначение |
|----------|--------------|------------|
| `watchPaths` | `[]` | список файлов/каталогов (абсолютные или относительные); пустой список в `DevServer` означает текущий каталог |
| `ignorePatterns` | `['vendor', 'node_modules', '.git', '.phpunit.cache']` | правила игнорирования путей |
| `extensions` | `['php']` | расширения файлов без точки; пустой список — любые файлы |
| `debounceMs` | `150` | окно тишины после последнего изменения перед возвратом батча |
| `restartDelayMs` | `0` | задержка перед перезапуском |
| `stopTimeoutSeconds` | `5.0` | сколько ждать graceful-остановки до `SIGKILL` |
| `signal` | `SIGTERM` | сигнал graceful-остановки дочернего процесса |
| `workingDirectory` | `null` | рабочая директория дочернего процесса (`null` — текущая) |
| `env` | `[]` | дополнительные переменные окружения |
| `inheritEnv` | `true` | наследовать ли окружение родителя (при `false` дочерний процесс получает только `env`) |
| `restartOnStart` | `true` | запускать процесс сразу при `run()` (при `false` — ждать первого изменения/SIGHUP) |
| `clearScreen` | `false` | очищать экран перед перезапуском |
| `verbose` | `false` | зарезервировано для подробного вывода |
| `maxRestarts` | `null` | лимит перезапусков (`null` — без лимита); при достижении `run()` возвращает `1` |
| `restartOnCrash` | `false` | перезапускать упавший процесс автоматически (с учётом `restartDelayMs` и `maxRestarts`) |

### InotifyWatcher

```php
new InotifyWatcher(
    array $paths,
    array $ignorePatterns = [],
    array $extensions = [],
    int $debounceMs = 150,
)
```

Реализует `FileWatcherInterface`:

- `nextBatch(float $timeoutSeconds): ?FileChangeBatch` — ждёт изменений до `$timeoutSeconds`; после первого события собирает их в течение окна `debounceMs` до тишины и возвращает батч. Если событий не было — `null`. Несколько быстрых записей в один файл схлопываются в одно изменение, изменения разных файлов за окно попадают в один батч.
- `close(): void` — закрывает inotify-дескриптор и очищает наблюдения; повторный вызов безопасен. После `close()` `nextBatch()` бросает `LogicException`. Деструктор вызывает `close()`.

Поведение наблюдения:

- Маска событий: `IN_MODIFY | IN_CLOSE_WRITE | IN_CREATE | IN_MOVED_TO | IN_MOVED_FROM | IN_DELETE | IN_ATTRIB | IN_DELETE_SELF | IN_MOVE_SELF` (без `IN_OPEN`/`IN_ACCESS`, чтобы избежать шторма).
- Каталоги обходятся рекурсивно; пути нормализуются через `realpath`, циклы символических ссылок отслеживаются по `realpath` и не приводят к зацикливанию.
- Можно наблюдать как каталоги, так и отдельные файлы (например, `bootstrap.php`).
- При создании/перемещении нового каталога рекурсивно добавляются watch на него и вложенные каталоги, а также возвращается структурное событие `FileChange` с `isDirectory = true`.
- При удалении/перемещении каталога watch-дескрипторы поддерева удаляются (`inotify_rm_watch`), события `IN_IGNORED` очищают внутренние карты.
- Несуществующий путь приводит к `InvalidArgumentException` с понятным сообщением; пустой список путей и некорректный regex также отклоняются.
- Значение `$extensions = []` означает «любые файлы». Каталоги не фильтруются по расширению.
- Недоступность inotify (`inotify_init()`/`inotify_add_watch()`) — `RuntimeException`.

Формат `ignorePatterns` (сопоставление с путём относительно корня наблюдения; сам корень не игнорируется):

- обычный сегмент (`vendor`, `node_modules`, `.git`, `storage`, `var`): точное совпадение с любым компонентом пути; путь с `/` (`src/generated`) — точное совпадение с относительным путём или его префиксом по сегменту;
- glob (`*?[`) — `fnmatch` по относительному пути и по каждому компоненту (`*.log`, `*cache*`, `src/tmp*`); подстроку удобно задавать как `*фрагмент*`;
- regex — паттерн, начинающийся с `/` и содержащий закрывающий `/` (`/^cache\//`, `/\.tmp$/`); валидность проверяется в конструкторе.

### Value objects

- `FileChange`: `string $path`, `FileChangeType $type` (`Added`, `Modified`, `Deleted`), `bool $isDirectory`.
- `FileChangeBatch`: `list<FileChange> $changes`, методы `paths(): list<string>`, `isEmpty()`, `count()`.

### ChildProcess

`ChildProcess` (реализует `ProcessInterface`) запускает команду через `proc_open`:

```php
new ChildProcess(
    string|array $command,
    ?string $workingDirectory = null,
    array $env = [],
    bool $inheritEnv = true,
    mixed $stdout = null,
    mixed $stderr = null,
)
```

- `isRunning()`, `getPid()`, `getExitCode()`, `wait(): int`.
- `sendSignal(int $signal): bool` — отправить сигнал запущенному процессу.
- `stop(float $timeoutSeconds, ?int $signal = null): int` — отправить `SIGTERM` (или `$signal`), неблокирующе ждать выхода до таймаута, при необходимости отправить `SIGKILL`, закрыть дескрипторы; возвращает код выхода.
- `close(): void` — закрыть трубы и процесс (идемпотентно).
- `$stdout`/`$stderr` — `null` означает наследование потоков родителя, либо передайте ресурс потока.
- Деструктор принудительно завершает ещё запущенный процесс, чтобы не оставлять сирот.
- Пустая команда, пустой аргумент, отсутствующая рабочая директория и некорректный поток отклоняются `InvalidArgumentException`.

### DevServer

```php
new DevServer(
    string|array $command,
    DevServerOptions $options,
    ?callable $output = null,
    ?FileWatcherInterface $watcher = null,
    ?callable $processFactory = null,
)
```

- `run(): int` — основной цикл супервизора; возвращает код выхода (0 при штатной остановке, 1 при достижении `maxRestarts`).
- `stop(): void` — запросить остановку из кода (используется в тестах и интеграциях).
- `getRestartCount(): int`, `getPid(): ?int` — счётчик перезапусков и PID текущего дочернего процесса.
- `$output` — callback `function (string $message): void`; по умолчанию строки `[dev-server] ...` пишутся в `STDERR`.
- `$watcher` и `$processFactory` — точки внедрения для тестов: watcher реализует `FileWatcherInterface`, фабрика получает команду и `DevServerOptions` и возвращает `ProcessInterface`.

## Поведение при изменениях и сигналах

1. `run()` создаёт `InotifyWatcher` по `watchPaths` (пустой список = текущий каталог), устанавливает обработчики сигналов и запускает дочерний процесс (если `restartOnStart`).
2. Цикл опрашивает watcher с таймаутом 0.2 c, чтобы своевременно реагировать на сигналы и завершение процесса.
3. При получении батча изменений супервизор печатает `changed: <path> (<type>)` для каждого файла и `restarting...`, затем останавливает старый процесс (`SIGTERM` → ожидание `stopTimeoutSeconds` → `SIGKILL`), запускает новый, увеличивает счётчик и печатает `restart #N (<reason>)`. Батч обрабатывается один раз, повторный запуск в пределах того же цикла исключён.
4. `SIGINT`/`SIGTERM` — graceful-остановка дочернего процесса и выход с кодом `0` (`received signal N, stopping...`, `stopped`).
5. `SIGHUP` — принудительный перезапуск процесса без выхода (`restart #N (SIGHUP)`).
6. Неожиданное завершение дочернего процесса: печатается `process exited with code N`. При `restartOnCrash = true` процесс перезапускается автоматически (с задержкой, лимитом и сообщением `restart #N (crash)`); при `restartOnCrash = false` супервизор ждёт изменений файлов или сигнала (`waiting for file changes...`), после чего запускает процесс как обычный перезапуск.
7. При `maxRestarts` перед очередным перезапуском (по изменению файла, `SIGHUP` или падению) печатается `maximum restarts (N) reached, exiting`, дочерний процесс останавливается, `run()` возвращает `1`.
8. В `finally` закрываются оставшийся процесс, watcher и восстанавливаются предыдущие обработчики сигналов и режим `pcntl_async_signals`. Зомби-процессы не остаются: перед закрытием выполняется `proc_close()` после подтверждения завершения.

## Ограничения

- Только Linux: используется `ext-inotify`; на других ОС пакет не работает.
- PHP-классы и загруженный код не перезагружаются «на горячую» — обновление кода применяется только после перезапуска дочернего процесса.
- Симлинки внутри наблюдаемого дерева не обходятся и не ставятся на watch (включая ссылки за пределы корня); редактирование целей внешних симлинков не отслеживается. Родительские каталоги файловых/корневых watch наблюдаются для переустановки watch после atomic save, удаления и пересоздания; события `IN_Q_OVERFLOW` дают синтетическое изменение и рескан, EINTR при `stream_select` не завершает debounce досрочно. Повторный `run()` создаёт новый watcher после закрытия предыдущего. `stopTimeoutSeconds`/таймауты должны быть конечными; нестроковые элементы команд/путей/env и невалидные glob-диапазоны отклоняются `InvalidArgumentException`.
- Файлы, созданные внутри нового каталога до момента добавления watch, могут не дать отдельного события — само создание каталога уже вызывает событие и перезапуск.
- `SIGKILL`-fallback не выполняется, если процесс завершился сам; при штатной остановке дочерний процесс должен корректно реагировать на `SIGTERM`.

## Примеры для разных серверов

HTTP-сервер (например, точка входа `public/index.php`):

```php
$devServer = new DevServer(
    [PHP_BINARY, __DIR__ . '/public/index.php'],
    new DevServerOptions(
        watchPaths: [__DIR__ . '/public', __DIR__ . '/src', __DIR__ . '/config'],
        extensions: ['php', 'env', 'json'],
        env: ['HTTP_ADDRESS' => '127.0.0.1:8080'],
    ),
);
exit($devServer->run());
```

WebSocket-сервер:

```php
$devServer = new DevServer(
    [PHP_BINARY, __DIR__ . '/bin/websocket-server.php'],
    new DevServerOptions(
        watchPaths: [__DIR__ . '/src', __DIR__ . '/config'],
        ignorePatterns: ['vendor', '.git', 'storage'],
        env: ['WS_ADDRESS' => '127.0.0.1:8081'],
    ),
);
exit($devServer->run());
```

TCP-сервер или произвольная команда:

```php
$devServer = new DevServer(
    'php bin/tcp-server.php --port=9000',
    new DevServerOptions(
        watchPaths: [__DIR__ . '/src', __DIR__ . '/bin'],
        extensions: ['php'],
        debounceMs: 200,
        restartDelayMs: 100,
    ),
);
```

## Тесты

```bash
./vendor/bin/phpunit packages/dev-server/tests
./vendor/bin/phpstan analyse --memory-limit=1G packages/dev-server
```

Тесты `InotifyWatcherTest` используют реальный inotify на временных каталогах, `ChildProcessTest` и `DevServerTest` — короткие процессы `php -r` и временные директории; тесты не оставляют запущенных процессов.
