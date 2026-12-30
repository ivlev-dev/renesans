# `renesans/runtime`

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Production process manager для Renesans: мульти-воркерный мастер-процесс на `pcntl`/`posix`, graceful shutdown, rolling reload и перезагрузка TLS-сертификатов без рестарта. Пакет не зависит от конкретных серверов: фабрика возвращает `WorkerInterface`, а адаптеры `HttpServerWorker`/`TcpServerWorker` живут в [`renesans/application`](../application/README.md) (`Renesans\Application\Runtime`).

## Состав пакета

- [`Runtime`](src/Runtime.php) — мастер-процесс: `fork` воркеров, IPC готовности через `stream_socket_pair`, отслеживание PID/статусов, рестарты с backoff и лимитом, memory limit по `VmRSS` (`/proc/<pid>/status`), обработка сигналов, `waitpid` без зомби, восстановление обработчиков сигналов в `finally`.
- [`RuntimeOptions`](src/RuntimeOptions.php) — неизменяемая конфигурация: `workers` (>=1), `gracefulTimeout`, `maxRestarts` (по умолчанию `5`, `null` отклоняется), `restartBackoff`, `maxRestartBackoff`, `restartResetSeconds`, `memoryLimitMb`, `memoryCheckInterval`, `startupTimeout`, `reloadTimeout` (по умолчанию `30.0`), `maxReloadAttempts` (по умолчанию `3`), `commandReadyFallback` (по умолчанию `null` — выключен; явный opt-in fallback готовности legacy-команд в секундах).
- [`WorkerInterface`](src/WorkerInterface.php) — контракт воркера: `start()`, `run()`, `stop(?float $timeout)`, `reload()`.
- `Renesans\Application\Runtime\HttpServerWorker` и `TcpServerWorker` (в [`renesans/application`](../application/README.md)) — адаптеры серверов: поднимают сервер, ставят обработчики сигналов через `EventLoop`, мягко останавливают сервер и цикл, перезагружают TLS по `SIGHUP`/`SIGUSR1`, поддерживают повторный сигнал как форс-стоп.
- [`WorkerProcess`](src/WorkerProcess.php), [`WorkerStatus`](src/WorkerStatus.php) — состояние дочернего процесса в мастере (id слота, pid, поколение, статус, дедлайн остановки, RSS).
- `examples/` — `serve.php`, systemd unit, Dockerfile/docker-compose и [`README`](examples/README.md).

## Запуск

```php
use Renesans\Runtime\Runtime;
use Renesans\Runtime\RuntimeOptions;

$runtime = new Runtime(
    static function (int $workerId): WorkerInterface {
        // создать HttpServer/TcpServer на адресе с ServerOptions(reusePort: true)
        // и вернуть HttpServerWorker/TcpServerWorker
        return new HttpServerWorker($server, $loop, 10.0);
    },
    new RuntimeOptions(workers: 4, gracefulTimeout: 10.0),
    $logger, // PSR-3 LoggerInterface или callable(string $level, string $message, array $context): void
    null, // необязательный callable(mixed): WorkerInterface — адаптер результата фабрики
);

exit($runtime->run());
```

Вместо фабрики можно передать команду воркера: строку (`/bin/sh -c`) или список argv (прямой `pcntl_exec` без shell). Воркер получает окружение `RENESANS_WORKER_ID`, `RENESANS_WORKER_GENERATION` и `RENESANS_READY_FILE` — путь файла, создание которого подтверждает реальную готовность приложения (содержимое `ERR <текст>` сообщает об ошибке старта). Также готовность command-воркера подтверждается строкой `READY` в stdout или `ERR <текст>` в stdout/stderr, либо появлением у процесса/его потомков слушающего TCP/IPv6 или Unix-сокета (`/proc/net/tcp*`, `/proc/net/unix`). Без подтверждения воркер остаётся `Starting` до `startupTimeout`, затем убивается и перезапускается (или завершает startup с ошибкой); фиксированного временного fallback по умолчанию нет. Для legacy-команд без readiness-протокола/сокета можно явно включить `RuntimeOptions(commandReadyFallback: <секунды>)` — тогда через указанное время воркер помечается `Ready` с предупреждением в лог (`command worker marked ready without confirmation`). Фабрика должна вернуть `WorkerInterface`; если она возвращает сервер (`HttpServer`/`TcpServer`), передайте четвёртым аргументом `Runtime` callable-адаптер `callable(mixed): WorkerInterface` (например, оборачивающий в `Renesans\Application\Runtime\HttpServerWorker`/`TcpServerWorker`).

Для нескольких HTTP/WebSocket/TCP воркеров на одном порту каждый воркер создаёт свой сервер с `ServerOptions(reusePort: true)`: Linux распределяет входящие соединения по `SO_REUSEPORT`. Это работает для HTTP, WebSocket upgrade и произвольного TCP; не требуется общий accept-процесс.

## Сигналы мастера

- `SIGTERM`, `SIGINT` — graceful stop: всем воркерам `SIGTERM`, ожидание до `gracefulTimeout`, затем `SIGKILL` оставшимся, `waitpid` всех детей, код возврата `0`.
- `SIGHUP` — rolling reload: поднимаются воркеры нового поколения; старые получают `SIGTERM` только после готовности новых (factory-режим — `READY` по IPC; командный режим — supervisor запускает команду отдельным дочерним процессом и подтверждает готовность по `RENESANS_READY_FILE`, появлению TCP/IPv6/Unix-листенера или строке `READY`/`ERR ...`; deprecated legacy fallback отключён по умолчанию и доступен только явным `RuntimeOptions::$commandReadyFallback`) и мягко завершаются. Запросы не теряются; если новый воркер завис на старте, старый продолжает обслуживать слот до готовности нового или аборта reload. Повторный `SIGHUP` во время reload ставится в очередь. Reload ограничен `reloadTimeout` и `maxReloadAttempts`; попытки считаются per-slot: при исчерпании попыток одного слота он сохраняет старый воркер, остальные слоты продолжают reload; если не поднялся ни один слот — reload абортируется с записью ошибки. Если новый воркер не может занять порт из-за старого (ошибка bind/`Address already in use` приходит из command-воркера через `ERR` IPC), старый воркер мягко останавливается, чтобы освободить слот, и запуск нового повторяется.
- `SIGUSR1` — перезагрузка TLS in-place: всем готовым воркерам отправляется `SIGUSR1`; адаптеры вызывают `reloadTlsCertificates()`.

## Перезапуски и лимиты

- Падение воркера: перезапуск слота с экспоненциальным backoff (`restartBackoff * 2^n`, ограничение `maxRestartBackoff`). После `maxRestarts` мастер мягко останавливает остальных и завершается с кодом `1`. Если воркер проработал дольше `restartResetSeconds`, счётчик рестартов слота сбрасывается. `maxRestarts` по умолчанию равен `5`; неограниченные рестарты больше не поддерживаются, `null` отклоняется валидацией.
- `memoryLimitMb`: мастер периодически читает RSS воркера; при превышении отправляет `SIGTERM`, после выхода поднимает новый воркер слота без штрафного backoff.
- `startupTimeout`: зависший на старте воркер (не подтвердивший готовность) убивается и перезапускается. Во время reload по таймауту startup убивается только новый воркер; старый продолжает обслуживать слот до готовности нового, ошибки port-conflict или аборта reload по `reloadTimeout`/`maxReloadAttempts`. Воркеры запускаются в отдельной сессии/process group; сигналы отправляются группе, поэтому потомки command/фабрики также завершаются. IPC-строки ограничены 64 KiB и чтение pipe — fair-батчем; переполнение завершает воркер. Команда, не сумевшая выполнить `pcntl_exec`/упавшая до готовности, репортирует `ERR` и не объявляется `READY`.
- `ServerOptions`: `maxConnections` (лишние соединения принимаются и закрываются; счётчик — `getConnectionCount()`), `readTimeout`, `writeTimeout`, `idleTimeout` (fallback для чтения/записи, если соответствующий таймаут `0.0`), `reusePort`, `tls`.

## TLS reload без рестарта

`HttpServer::reloadTlsCertificates(?TlsOptions $tls = null)` (алиас `reload()`) делегирует в `TcpServer`. Сервер перечитывает `local_cert`/`local_key`/`passphrase`/`ciphers`/ALPN из `TlsOptions`, валидирует файлы и обновляет SSL-опции listen-сокета через `stream_context_set_option`. Listen-сокет не пересоздаётся: новые TLS handshake получают новый сертификат, уже установленные соединения продолжают работу. При ошибке файлов бросается `ServerException`, старый контекст остаётся активным. `HttpKernel` также перечитывает сертификаты по `SIGHUP`/`SIGUSR1` и поддерживает `http.shutdown_timeout` (по умолчанию `5.0`).

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Runtime
docker compose exec -T php ./vendor/bin/phpunit --testsuite EventLoop
docker compose exec -T php ./vendor/bin/phpunit --testsuite Server
docker compose exec -T php ./vendor/bin/phpunit --testsuite Http
```
