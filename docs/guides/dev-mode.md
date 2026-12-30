# Dev-режим: команда serve и inotify

Пакет: [`renesans/dev-server`](https://github.com/ivlev-dev/renesans/blob/main/packages/dev-server/README.md). Команда `serve` в
[`skeleton`](https://github.com/ivlev-dev/renesans/blob/main/skeleton/README.md) запускает `public/index.php` через супервизор и
перезапускает его при изменении файлов.

## Запуск через skeleton

```bash
docker compose exec -T php php skeleton/bin/console serve
docker compose exec -T php php skeleton/bin/console serve --address=127.0.0.1:8090
docker compose exec -T php php skeleton/bin/console serve --watch=../shared --watch=storage/public
docker compose exec -T php php skeleton/bin/console serve --no-watch
docker compose exec -T php php skeleton/bin/console serve --prod
```

По умолчанию наблюдает `bootstrap.php`, `public`, `src`, `config`, `migrations`; игнорирует
`vendor`, `node_modules`, `.git`, `storage`, `var`, `.phpunit.cache`; отслеживает расширения
`php`, `env`, `json`, `xml`, `yaml`, `yml`. `--no-watch` (и синоним `--prod`) запускает сервер без
наблюдателя и пробрасывает `SIGINT`/`SIGTERM` дочернему процессу. В `skeleton` по `serve`
поднимается весь пример приложения, включая JSON API аутентификации (2FA, passkeys, API-токены,
CSRF/rate limit) и письма через `MAIL_MAILER=memory|smtp|null|log` (для dev по умолчанию `memory`,
`log` только для локальной отладки и не подходит для production) — подробности в
[`skeleton/README.md`](https://github.com/ivlev-dev/renesans/blob/main/skeleton/README.md). В production используйте не `serve`, а точку
входа напрямую или [`renesans/runtime`](https://github.com/ivlev-dev/renesans/blob/main/packages/runtime/README.md).

## Свой супервизор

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
        debounceMs: 150,
        stopTimeoutSeconds: 5.0,
        workingDirectory: __DIR__,
        env: ['HTTP_ADDRESS' => '127.0.0.1:8080'],
    ),
);

exit($server->run());
```

`DevServerOptions` также поддерживает `restartDelayMs`, `signal` (по умолчанию `SIGTERM`),
`inheritEnv`, `restartOnStart`, `clearScreen`, `maxRestarts`, `restartOnCrash`.
`DevServer` принимает необязательные `$output`, `FileWatcherInterface` и фабрику процессов — это
точки внедрения для тестов.

## Как работает inotify

- `InotifyWatcher` рекурсивно подписывается на каталоги и отдельные файлы, маска событий:
  `IN_MODIFY`, `IN_CLOSE_WRITE`, `IN_CREATE`, `IN_MOVED_TO`, `IN_MOVED_FROM`, `IN_DELETE`, `IN_ATTRIB`,
  `IN_DELETE_SELF`, `IN_MOVE_SELF` (без `IN_OPEN`/`IN_ACCESS`).
- События собираются с debounce в `FileChangeBatch`; несколько записей одного файла схлопываются.
- `nextBatch(float $timeoutSeconds): ?FileChangeBatch` возвращает `null` при отсутствии событий;
  после `close()` бросает `LogicException`.
- `ignorePatterns`: сегмент (`vendor`), путь с `/` (`src/generated`), glob (`*.log`, `src/tmp*`) или
  regex (`/^cache\//`, `/\.tmp$/`).
- Создание нового каталога добавляет watch рекурсивно и порождает структурное событие;
  удаление каталога снимает watch'и поддерева.
- Несуществующий путь и некорректный regex отклоняются `InvalidArgumentException`; недоступность
  inotify — `RuntimeException`.

## Поведение супервизора

1. При изменении файлов `DevServer` печатает `changed: <path> (<type>)`, останавливает старый
   процесс по `SIGTERM`, ждёт `stopTimeoutSeconds`, при необходимости шлёт `SIGKILL`, запускает
   новый и печатает `restart #N (file change)`.
2. `SIGINT`/`SIGTERM` — graceful stop и выход с кодом `0`; `SIGHUP` — перезапуск без выхода.
3. Если дочерний процесс завершился сам, супервизор печатает код выхода и ждёт изменений или
   сигнала; при `restartOnCrash: true` перезапускает автоматически с backoff/лимитом.
4. При достижении `maxRestarts` возвращает `1`.

## Ограничения

- Только Linux (`ext-inotify`, `ext-pcntl`, `ext-posix`); на других ОС используйте `--no-watch`.
- PHP-классы не перезагружаются «на горячую»: изменения применяются после перезапуска процесса.
- Изменения в игнорируемых путях (`vendor/`, `storage/`, `var/`) перезапуск не вызывают.
- `ChildProcess` не оставляет зомби-процессов и закрывает дескрипторы в деструкторе.

См. также [`packages/dev-server/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/dev-server/README.md).

## Страницы ошибок, профайлер и maintenance

Полное руководство — [`dev-tools.md`](dev-tools.md):

- dev/production error renderer (`HtmlErrorRenderer`/`JsonErrorRenderer`) с маскированием
  секретов и стектрейсом только в debug;
- `ProfilerMiddleware`/`ProfilerHandler`/`DebugToolbarRenderer`: `X-Debug-Token`, toolbar в
  HTML-ответах, JSON профиля `/_profiler/{token}` (в production no-op);
- `MaintenanceMiddleware`/`MaintenanceMode`: `503` + `Retry-After`, bypass по IP/секрету/
  health-путям, флаг-файл/резолвер.
