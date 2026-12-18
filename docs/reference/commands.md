# Справочник команд

## Makefile

Цели из корневого `Makefile`:

| Команда | Назначение |
|---------|------------|
| `make up` | Собрать и запустить контейнеры (`php`, БД, Redis, Qdrant, Manticore) |
| `make down` | Остановить и удалить контейнеры (volumes сохраняются) |
| `make build` | Собрать образы `docker compose build` |
| `make php` | Интерактивный bash в контейнере `php` |
| `make logs SERVICE=php` | Логи всех или одного сервиса |
| `make ps` | Список контейнеров |
| `make composer ARGS="install"` | Composer внутри контейнера `php` |
| `make test [ARGS=...]` | PHPUnit (`--testsuite=DI`, `--filter=...`) |
| `make analyse [ARGS=...]` | PHPStan level 8 (`packages/orm/src`) |
| `make bench-build` | Собрать benchmark-образ |
| `make bench-deps` | `composer install` в benchmark-контейнере |
| `make bench-up` / `make bench-down` | Запустить / остановить benchmark-контейнер |
| `make bench` / `make bench-quick` | Микробенчмарки event loop/корутин |
| `make bench-servers` / `make bench-servers-quick` | HTTP/WebSocket/raw TCP серверные бенчмарки |
| `make bench-http-client` / `make bench-http-client-quick` | Бенчмарк HTTP-клиента |
| `make bench-http2-client` / `make bench-http2-client-quick` | Бенчмарк HTTP/2 (h2c) клиента |
| `make bench-http2` / `make bench-http2-quick` | HTTP/2 sequential/concurrent/multiplex/push |
| `make bench-http-features` / `make bench-http-features-quick` | Сжатие gzip/zstd/brotli и response cache |
| `make bench-packages` / `make bench-packages-quick` | Бенчмарки всех пакетов |

## Консоль фреймворка

Корневая консоль `bin/console` и `skeleton/bin/console` используют `ConsoleKernel`. Встроенные
команды:

```bash
php bin/console list
php bin/console help migrate
```

Команды из `config/console.php` / `skeleton/config/console.php`:

| Команда | Опции | Назначение |
|---------|-------|------------|
| `migrate` | `--dry-run`, `--limit=N` | Применить ожидающие миграции (каждая — новая партия) |
| `migrate:rollback` | `--steps=N`, `--dry-run` | Откатить последнюю партию или N последних миграций |
| `migrate:status` | — | Статусы `pending`/`applied`/`missing` |
| `migrate:diff` | `--name=...`, `--dry-run`, `--drop-extra-columns` | Сгенерировать миграцию по diff ORM-схемы и БД |
| `make:migration <name>` | `--path=DIR` | Создать файл миграции `YmdHis_<snake_name>.php` |
| `orm:schema:create` | `--sql` | Создать схему по метаданным ORM |
| `orm:schema:drop` | `--sql` | Удалить схему по метаданным ORM |
| `make:entity <ClassName>` | `--table=`, `--path=`, `--force` | Создать класс сущности |
| `serve` (skeleton) | `--no-watch`, `--prod`, `--watch=DIR`, `--address=HOST:PORT` | HTTP-сервер; по умолчанию dev-режим с inotify |
| `app:hello [name]` (skeleton) | — | Пример пользовательской команды |
| `list`, `help` | — | Встроенные команды консоли |

Примеры:

```bash
docker compose exec -T php php skeleton/bin/console migrate
docker compose exec -T php php skeleton/bin/console migrate:status
docker compose exec -T php php skeleton/bin/console migrate:diff --dry-run
docker compose exec -T php php skeleton/bin/console make:migration add_posts_table
docker compose exec -T php php skeleton/bin/console serve --no-watch
```

## Тесты и анализ

```bash
make test
make test ARGS="--testsuite=Http"
make test ARGS="--filter=itAutowiresNestedDependencies"
make analyse
docker compose exec -T php ./vendor/bin/phpunit -c skeleton/phpunit.xml
```

## Бенчмарки и пороги

```bash
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-all.php --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-packages.php --only=core --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-http2.php --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-servers.php --quick
php benchmarks/bin/check-thresholds.php
php benchmarks/bin/check-thresholds.php --quick
php benchmarks/bin/check-thresholds.php --json
```

Полный синтаксис чекера — в [`benchmarks/THRESHOLDS.md`](../../benchmarks/THRESHOLDS.md).
В CI `.github/workflows/ci.yml` job `thresholds-check` выполняет проверку по сохранённым отчётам
`benchmarks/results/*-latest.json`, а job `benchmarks` (workflow_dispatch/push в `main`) — quick-
прогоны и проверку свежих порогов.
