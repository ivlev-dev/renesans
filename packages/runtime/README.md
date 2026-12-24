# `renesans/runtime`

Production process manager для Renesans: мульти-воркерный мастер-процесс на `pcntl`/`posix`, graceful shutdown, rolling reload и перезагрузка TLS-сертификатов без рестарта. Пакет не зависит от конкретных серверов: фабрика возвращает `WorkerInterface`, а адаптеры `HttpServerWorker`/`TcpServerWorker` живут в [`renesans/application`](../application/README.md) (`Renesans\Application\Runtime`).

## Состав пакета

- [`Runtime`](src/Runtime.php) — мастер-процесс: `fork` воркеров, IPC готовности через `stream_socket_pair`, отслеживание PID/статусов, рестарты с backoff и лимитом, memory limit по `VmRSS` (`/proc/<pid>/status`), обработка сигналов, `waitpid` без зомби, восстановление обработчиков сигналов в `finally`.
- [`RuntimeOptions`](src/RuntimeOptions.php) — неизменяемая конфигурация: `workers` (>=1), `gracefulTimeout`, `maxRestarts` (по умолчанию `5`, `null` отклоняется), `restartBackoff`, `maxRestartBackoff`, `restartResetSeconds`, `memoryLimitMb`, `memoryCheckInterval`, `startupTimeout`, `reloadTimeout` (по умолчанию `30.0`), `maxReloadAttempts` (по умолчанию `3`).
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

Вместо фабрики можно передать команду воркера: строку (`/bin/sh -c`) или список argv (прямой `pcntl_exec` без shell). Воркер получает окружение `RENESANS_WORKER_ID` и `RENESANS_WORKER_GENERATION`. Фабрика должна вернуть `WorkerInterface`; если она возвращает сервер (`HttpServer`/`TcpServer`), передайте четвёртым аргументом `Runtime` callable-адаптер `callable(mixed): WorkerInterface` (например, оборачивающий в `Renesans\Application\Runtime\HttpServerWorker`/`TcpServerWorker`).

Для нескольких HTTP/WebSocket/TCP воркеров на одном порту каждый воркер создаёт свой сервер с `ServerOptions(reusePort: true)`: Linux распределяет входящие соединения по `SO_REUSEPORT`. Это работает для HTTP, WebSocket upgrade и произвольного TCP; не требуется общий accept-процесс.

## Сигналы мастера

- `SIGTERM`, `SIGINT` — graceful stop: всем воркерам `SIGTERM`, ожидание до `gracefulTimeout`, затем `SIGKILL` оставшимся, `waitpid` всех детей, код возврата `0`.
- `SIGHUP` — rolling reload: поднимаются воркеры нового поколения; старые получают `SIGTERM` только после готовности новых (factory-режим — `READY` по IPC, командный режим — после запуска команды с коротким окном перекрытия) и мягко завершаются. Запросы не теряются. Повторный `SIGHUP` во время reload ставится в очередь. Reload ограничен `reloadTimeout` и `maxReloadAttempts`: при исчерпании дедлайна или попыток он прерывается с записью ошибки, а старые воркеры продолжают обслуживать слоты, где новое поколение не поднялось. Если новый воркер не может занять порт из-за старого (например, без `SO_REUSEPORT`), старый воркер мягко останавливается, чтобы освободить слот, и запуск нового повторяется.
- `SIGUSR1` — перезагрузка TLS in-place: всем готовым воркерам отправляется `SIGUSR1`; адаптеры вызывают `reloadTlsCertificates()`.

## Перезапуски и лимиты

- Падение воркера: перезапуск слота с экспоненциальным backoff (`restartBackoff * 2^n`, ограничение `maxRestartBackoff`). После `maxRestarts` мастер мягко останавливает остальных и завершается с кодом `1`. Если воркер проработал дольше `restartResetSeconds`, счётчик рестартов слота сбрасывается. `maxRestarts` по умолчанию равен `5`; неограниченные рестарты больше не поддерживаются, `null` отклоняется валидацией.
- `memoryLimitMb`: мастер периодически читает RSS воркера; при превышении отправляет `SIGTERM`, после выхода поднимает новый воркер слота без штрафного backoff.
- `startupTimeout`: зависший на старте воркер убивается и перезапускается. Во время reload таймаут нового поколения сначала освобождает слот от старого воркера и даёт новому дополнительное окно в пределах `reloadTimeout`.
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
