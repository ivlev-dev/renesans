# Dev- и production-рантайм

Пакеты: [`renesans/dev-server`](https://github.com/ivlev-dev/renesans/blob/main/packages/dev-server/README.md),
[`renesans/runtime`](https://github.com/ivlev-dev/renesans/blob/main/packages/runtime/README.md),
[`renesans/application`](https://github.com/ivlev-dev/renesans/blob/main/packages/application/README.md),
[`renesans/server`](https://github.com/ivlev-dev/renesans/blob/main/packages/server/README.md).

## Dev-режим: супервизор и inotify

```mermaid
sequenceDiagram
    participant Dev as serve command
    participant Supervisor as DevServer
    participant Watcher as InotifyWatcher
    participant Child as ChildProcess php public/index.php

    Dev->>Supervisor: new DevServer(command, options)
    Dev->>Supervisor: run()
    Supervisor->>Watcher: new InotifyWatcher(watchPaths, ignore, extensions, debounceMs)
    Supervisor->>Child: start command
    loop until signal or stop
        Supervisor->>Watcher: nextBatch(0.2s)
        alt file change batch
            Watcher-->>Supervisor: FileChangeBatch
            Supervisor->>Child: stop(SIGTERM, stopTimeoutSeconds)
            Child-->>Supervisor: exit or SIGKILL fallback
            Supervisor->>Child: start new process
            Supervisor->>Supervisor: restartCount++
        else child exited unexpectedly
            Supervisor->>Supervisor: waiting for file changes or restartOnCrash
        end
    end
    Dev->>Supervisor: SIGINT or SIGTERM
    Supervisor->>Child: SIGTERM then SIGKILL fallback
    Supervisor->>Watcher: close()
    Supervisor-->>Dev: exit code 0
```

`InotifyWatcher` рекурсивно наблюдает каталоги и файлы, добавляет watch при создании каталогов,
снимает при удалении, фильтрует события по `ignorePatterns` и `extensions`, схлопывает изменения в
`FileChangeBatch` после окна тишины `debounceMs`. `ChildProcess` использует `proc_open`, не оставляет
зомби-процессов и принудительно завершает процесс в деструкторе. `SIGHUP` перезапускает процесс без
выхода; `maxRestarts` ограничивает число перезапусков.

## Production: многопроцессный Runtime

```mermaid
flowchart TD
    Master["Runtime master process"] --> Fork["foreach worker slot: fork + IPC socket pair"]
    Fork --> Worker1["Worker 1: HttpServer + EventLoop"]
    Fork --> Worker2["Worker 2: HttpServer + EventLoop"]
    Fork --> WorkerN["Worker N: HttpServer + EventLoop"]
    Worker1 --> Port["0.0.0.0:8080 with SO_REUSEPORT"]
    Worker2 --> Port
    WorkerN --> Port
    Master --> Signals["pcntl signal handlers"]
    Signals -->|SIGTERM/SIGINT| Graceful["graceful stop workers, waitpid, exit 0"]
    Signals -->|SIGHUP| Rolling["start new generation, wait READY, SIGTERM old"]
    Signals -->|SIGUSR1| ReloadTLS["send SIGUSR1 to ready workers"]
    ReloadTLS --> ReloadCall["Renesans\\Application\\Runtime\\HttpServerWorker::reload() -> reloadTlsCertificates()"]
    Master --> Monitor["RSS /proc/<pid>/status every memoryCheckInterval"]
    Monitor -->|exceeds memoryLimitMb| RestartMem["SIGTERM worker, new worker without backoff penalty"]
    Monitor -->|worker crashed| Backoff["restart slot with exponential backoff"]
    Backoff -->|maxRestarts exceeded| Fail["stop all, exit 1"]
    Worker1 --> Ready["IPC READY message"]
    Ready --> Master
```

- Фабрика воркера возвращает `Renesans\Runtime\WorkerInterface`; адаптеры
  `Renesans\Application\Runtime\HttpServerWorker`/`TcpServerWorker` живут в `renesans/application`
  (сам `renesans/runtime` не зависит от HTTP/TCP-серверов). Если фабрика возвращает сервер,
  передайте 4-м аргументом конструктора `Runtime` callable `$workerAdapter`, оборачивающий
  результат в `WorkerInterface`. Альтернативно можно передать команду воркера (строку или argv;
  воркер получает `RENESANS_WORKER_ID` и `RENESANS_WORKER_GENERATION`).
- Масштабирование по соединениям — несколько серверов на одном порту с `ServerOptions(reusePort: true)`:
  Linux распределяет TCP-соединения через `SO_REUSEPORT`; отдельный accept-процесс не нужен.
- Rolling reload (`SIGHUP`): новые воркеры поднимаются и подтверждают готовность, только затем
  старым отправляется `SIGTERM`; запросы не теряются. Повторный `SIGHUP` во время reload ставится в очередь.
  Reload ограничен `reloadTimeout` (30 с по умолчанию) и `maxReloadAttempts` (3): при превышении
  дедлайна/попыток reload прерывается с записью ошибки, старые воркеры продолжают обслуживать
  слоты; если новый воркер не может занять порт, старый мягко останавливается и запуск повторяется.
- Перезапуск упавшего воркера — экспоненциальный backoff (`restartBackoff * 2^n`, предел
  `maxRestartBackoff`), сброс счётчика после `restartResetSeconds`; при исчерпании `maxRestarts`
  (по умолчанию `5`; `null` отклоняется) мастер останавливает остальных и выходит с кодом `1`.
- `startupTimeout`: зависший на старте воркер убивается и перезапускается.
- `memoryLimitMb`: превышение RSS воркера ведёт к мягкому перезапуску слота без штрафного backoff.
- TLS reload без рестарта (`SIGUSR1`): `HttpServer::reloadTlsCertificates()` перечитывает
  сертификат/ключ/passphrase/ciphers/ALPN и обновляет SSL-контекст listen-сокета; старые соединения
  не рвутся, новые handshake используют новый сертификат. Ошибка файлов оставляет старый контекст.

## Взаимодействие с Application и HttpKernel

- `HttpKernel` поднимает `HttpServer` по конфигурации `http.*`, слушает `SIGTERM`/`SIGINT`
  (при наличии `ext-pcntl`; `application` не требует его обязательно), останавливает сервер с
  `http.shutdown_timeout` и вызывает `Application::shutdown()`.
- В одиночном процессе `HttpKernel` удобен для простых деплоев; `Runtime` добавляет мульти-воркеры,
  rolling reload, контроль памяти и TLS reload.
- `Application::shutdown()` освобождает ресурсы DI-контейнера: пулы БД/Redis, логгеры, кэш-клиенты.

В [`skeleton`](https://github.com/ivlev-dev/renesans/blob/main/skeleton/README.md) команда `serve` оборачивает эту схему: запускает
`public/index.php` с `InotifyWatcher`/`DevServer` по умолчанию и поддерживает `--no-watch`/`--prod`,
`--watch=DIR`, `--address=HOST:PORT`. Для production `renesans/runtime` содержит примеры unit
systemd и Dockerfile/docker-compose в [`packages/runtime/examples/`](https://github.com/ivlev-dev/renesans/blob/main/packages/runtime/examples/README.md).

См. также [гайд Dev-режим](../guides/dev-mode.md) и [Production deployment](../guides/production.md).
