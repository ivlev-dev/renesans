# Примеры эксплуатации `renesans/runtime`

## Запуск

```bash
RENESANS_ADDRESS=0.0.0.0:8080 \
RENESANS_WORKERS=4 \
RENESANS_GRACEFUL_TIMEOUT=10 \
RENESANS_MEMORY_LIMIT_MB=256 \
php packages/runtime/examples/serve.php
```

`serve.php` создаёт мастер `Runtime` с фабрикой `HttpServerWorker`. Каждый воркер поднимает собственный `HttpServer` на одном адресе с `ServerOptions(reusePort: true)`; ядро Linux распределяет входящие соединения между процессами. Воркеры само-перезапускаются при падении (с backoff и лимитом `RENESANS_MAX_RESTARTS`) и при превышении `RENESANS_MEMORY_LIMIT_MB`.

Переменные окружения примера:

- `RENESANS_ADDRESS` — адрес прослушивания (`0.0.0.0:8080`).
- `RENESANS_WORKERS` — число воркеров (`4`).
- `RENESANS_GRACEFUL_TIMEOUT` — таймаут мягкой остановки в секундах (`10`), после него воркер получает `SIGKILL`.
- `RENESANS_MAX_CONNECTIONS`, `RENESANS_READ_TIMEOUT`, `RENESANS_WRITE_TIMEOUT`, `RENESANS_IDLE_TIMEOUT` — лимиты и таймауты `ServerOptions` каждого воркера.
- `RENESANS_MEMORY_LIMIT_MB`, `RENESANS_MEMORY_CHECK_INTERVAL` — лимит RSS воркера и период проверки.
- `RENESANS_MAX_RESTARTS`, `RENESANS_RESTART_BACKOFF`, `RENESANS_MAX_RESTART_BACKOFF`, `RENESANS_RESTART_RESET_SECONDS`, `RENESANS_STARTUP_TIMEOUT` — политика перезапусков.
- `RENESANS_TLS_CERT`, `RENESANS_TLS_KEY`, `RENESANS_TLS_PASSPHRASE` — опциональный TLS.

## Graceful stop

`SIGTERM` или `SIGINT` мастеру: мастер рассылает `SIGTERM` всем воркерам, ждёт завершения активных запросов до `gracefulTimeout`, затем добивает оставшиеся `SIGKILL` и пожинает все PID через `waitpid`. Воркеры закрывают listen-сокеты, дожидаются соединений и вызывают `$app->shutdown()` (в `HttpKernel`).

## Rolling reload

`SIGHUP` мастеру: мастер поднимает воркеры нового поколения, дожидается их готовности (в factory-режиме — сигнал `READY` по IPC-пайпу; в режиме команды — после запуска команды), затем мягко останавливает старые воркеры. Старые продолжают обслуживать запросы, пока новые не готовы; повторный `SIGHUP` во время reload ставится в очередь.

```bash
systemctl reload renesans
# или
kill -HUP "$(cat /run/renesans.pid)"
```

## Перезагрузка TLS без рестарта

- `SIGUSR1` мастеру: мастер рассылает `SIGUSR1` готовым воркерам; `HttpServerWorker`/`TcpServerWorker` вызывают `reloadTlsCertificates()`, перечитывают `local_cert`/`local_key`/`passphrase` из путей `TlsOptions` и обновляют SSL-контекст listen-сокета через `stream_context_set_option`. Новые TLS handshake используют новый сертификат, существующие соединения не рвутся.
- Напрямую в коде: `$httpServer->reloadTlsCertificates()` или `$httpServer->reload()`; можно передать новые `TlsOptions`.
- `SIGHUP`/`SIGUSR1` непосредственно воркеру `HttpServerWorker`/`TcpServerWorker` также перечитывает сертификаты; `HttpKernel` обрабатывает `SIGHUP`/`SIGUSR1` так же.

```bash
kill -USR1 <master-pid>
```

Невалидные/нечитаемые файлы при reload не ломают работающий сервер: метод бросает `ServerException`, старый сертификат остаётся активным.

## systemd

Готовый unit: `packages/runtime/examples/systemd/renesans.service`.

```bash
sudo cp packages/runtime/examples/systemd/renesans.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now renesans
sudo systemctl reload renesans        # SIGHUP -> rolling reload
sudo systemctl stop renesans          # SIGTERM -> graceful stop
```

Unit использует `Type=simple`, `Restart=always`, `KillSignal=SIGTERM`, `KillMode=mixed`, `TimeoutStopSec=15`, `ExecReload=/bin/kill -HUP $MAINPID` и `LimitNOFILE=65536`. Переменные можно переопределить в `/etc/renesans/runtime.env`.

## Docker

Файлы: `packages/runtime/examples/docker/Dockerfile` и `docker-compose.yml`.

```bash
docker build -f packages/runtime/examples/docker/Dockerfile -t renesans/runtime:8.6 .
docker run --rm -p 8080:8080 -e RENESANS_WORKERS=4 renesans/runtime:8.6
docker compose -f packages/runtime/examples/docker/docker-compose.yml up --build
docker compose -f packages/runtime/examples/docker/docker-compose.yml kill -s HUP web     # rolling reload
docker compose -f packages/runtime/examples/docker/docker-compose.yml kill -s USR1 web    # TLS reload
docker compose -f packages/runtime/examples/docker/docker-compose.yml stop web           # graceful stop
```

Образ ставит `STOPSIGNAL SIGTERM`; compose задаёт `stop_grace_period: 15s`, что больше `RENESANS_GRACEFUL_TIMEOUT`. Для TLS добавьте в сервис `RENESANS_TLS_CERT`/`RENESANS_TLS_KEY` (и при необходимости `RENESANS_TLS_PASSPHRASE`) и смонтируйте сертификат с ключом; после замены файлов отправьте `kill -USR1` мастеру (или `docker compose ... kill -s USR1 web`).
