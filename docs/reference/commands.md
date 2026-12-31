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
| `make analyse [ARGS=...]` | PHPStan level 8 (по `phpstan.neon`; можно передать пути в `ARGS`, например `packages/orm/src`) |
| `make deps-check` | Проверка зависимостей пакетов (`scripts/check-package-dependencies.php`) |
| `make version-check TAG=v0.1.0` | Проверка версий релиза (`scripts/check-release-version.php --tag=...`: `options.versions`, зависимости `renesans/*`, баннеры README, раздел CHANGELOG) |
| `make version-bump VERSION=0.2.0` | Обновить версии в манифестах и баннерах `packages/*/README.md` (`scripts/check-release-version.php --set=... --write`; `CHANGELOG.md` не создаёт) |
| `make cs` / `make cs-fix` | PHP-CS-Fixer PSR-12 по всему проекту (`--dry-run` / исправление) |
| `make docs-api` | Перегенерация API reference (`scripts/generate-api-reference.php`) |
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

Корневая консоль `bin/console` и `skeleton/bin/console` используют
`Renesans\Bindings\Console\ConsoleKernel` из `renesans/application-bindings` (там же живут
ServiceProvider'ы `Renesans\Bindings\<Domain>` и прикладные команды). Встроенные
команды:

```bash
php bin/console list
php bin/console help migrate
```

Команды из `config/console.php` / `skeleton/config/console.php`:

| Команда | Опции | Назначение |
|---------|-------|------------|
| `migrate` | `--dry-run`, `--limit=N`, `--force` | Применить ожидающие миграции (каждая — новая партия) |
| `migrate:rollback` | `--steps=N`, `--dry-run` | Откатить последнюю партию или N последних миграций |
| `migrate:status` | — | Статусы `pending`/`applied`/`missing` |
| `migrate:install` | — | Создать журнал миграций без применения |
| `migrate:fresh` | `--force` | Очистить все таблицы/представления и выполнить миграции заново |
| `migrate:reset` | `--force` | Откатить все применённые миграции |
| `migrate:refresh` | `--force` | `reset` + `migrate` |
| `migrate:diff` | `--name=...`, `--dry-run`, `--drop-extra-columns` | Сгенерировать миграцию по diff ORM-схемы и БД |
| `make:migration <name>` | `--path=DIR` | Создать файл миграции `YmdHis_<snake_name>.php` |
| `db:seed`, `migrate:seed` | `--class=...`, `--force` | Запустить сиды (`SeederRunner`, зависимости/циклы) |
| `make:seeder <Name>` | `--path=DIR`, `--force` | Создать класс сида |
| `orm:schema:create` | `--sql` | Создать схему по метаданным ORM |
| `orm:schema:drop` | `--sql` | Удалить схему по метаданным ORM |
| `make:entity <ClassName>` | `--table=`, `--path=`, `--force` | Создать класс сущности |
| `about` | — | PHP/SAPI/ОС, окружение, версия Renesans, пакеты, провайдеры, расширения, статус config-кэша (без секретов) |
| `route:list` | `--method=`, `--path=`, `--name=` | Таблица маршрутов Router (метод, путь, имя, handler) |
| `config:cache`, `config:clear` | `--path=DIR` | Скомпилировать/удалить кэш конфигурации (`ConfigCache`) |
| `make:controller <Name>` | `--namespace=`, `--path=`, `--force`, `--dry-run` | Сгенерировать контроллер |
| `make:provider <Name>` | те же опции | Сгенерировать ServiceProvider |
| `make:middleware <Name>` | те же опции | Сгенерировать PSR-15 middleware |
| `make:test <Name>` | те же опции | Сгенерировать PHPUnit-тест |
| `make:request <Name>` | те же опции | Сгенерировать DTO/запрос |
| `make:command <Name>` | те же опции | Сгенерировать консольную команду |
| `queue:work` | `--connection=`, `--queue=`, `--once`, `--stop-when-empty`, `--max-jobs=`, `--max-time=`, `--max-memory=`, `--sleep=` | Воркер очереди с graceful `SIGTERM`/`SIGINT` (добавляется `QueueServiceProvider`) |
| `queue:failed` | `--connection=`, `--queue=`, `--limit=` | Список failed/dead-letter задач очереди |
| `queue:retry <id\|all>` | `--connection=`, `--queue=` | Повторить failed-задачу по id или все |
| `queue:flush` | `--connection=`, `--queue=` | Очистить failed-хранилище очереди |
| `schedule:run` | — | Однократный запуск due-задач (`Scheduler::runDue()`), код `1` при ошибке задачи |
| `schedule:work` | `--max-iterations=`, `--max-runtime=`, `--no-immediate` | Демон планировщика: сон до следующей due-минуты, graceful shutdown по сигналам |
| `schedule:list` | — | Зарегистрированные задачи и их следующие запуски |
| `serve` (skeleton) | `--no-watch`, `--prod`, `--watch=DIR`, `--address=HOST:PORT` | HTTP-сервер; по умолчанию dev-режим с inotify |
| `app:hello [name]` (skeleton) | — | Пример пользовательской команды |
| `list`, `help` | — | Встроенные команды консоли |

`queue:*` и `schedule:*` регистрируются автоматически при подключении
`Renesans\Bindings\Queue\QueueServiceProvider` /
`Renesans\Bindings\Scheduler\SchedulerServiceProvider` (добавляются в `console.commands` без
дублей). `ext-pcntl` для `queue:work`/`schedule:work` опционален (`suggest`): без него сигналы
не перехватываются, graceful shutdown недоступен.
Подробности, конфигурация и systemd/supervisor — в
[`docs/guides/queue-scheduler.md`](../guides/queue-scheduler.md).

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
make deps-check
docker compose exec -T php ./vendor/bin/phpunit -c skeleton/phpunit.xml
```

`make deps-check` (или `composer deps:check`) сверяет ссылки `Renesans\...` в `packages/*/src`
с `require`/`suggest` манифестов, проверяет `ext-*` для критичных расширений, ищет циклы в графе
`require` и не пропускает новые зависимости на `renesans/application`/`renesans/console`.
Baseline слоёв пуст: единственный интеграционный пакет с такими зависимостями —
`renesans/application-bindings`; `renesans/redis` подключён через `suggest` в 16 пакетах; тестовые
импорты пакетов Renesans должны быть объявлены в `require`/`require-dev` (у пакетов с тестами
также `phpunit/phpunit` в `require-dev` и `autoload-dev`). Тот же скрипт выполняется в CI job
`composer-validate`.

Проверка API reference и покрытия:

```bash
php scripts/generate-api-reference.php      # или make docs-api; CI проверяет отсутствие drift
php scripts/check-coverage.php --coverage=coverage.xml --min-total=80 --min-critical=70 --min-branch=40 --min-file-line=1 --min-class-line=1
php scripts/check-package-dependencies.php
php scripts/check-code-hygiene.php          # пустой catch/@ с обоснованием, eval allowlist, unserialize
php scripts/check-release-version.php --tag=v0.1.0
php scripts/check-release-version.php --set=0.2.0  # бамп версий в манифестах/README (без CHANGELOG)
```

`scripts/check-code-hygiene.php` проверяет `packages/*/src`: пустой `catch` только с
комментарием-обоснованием, `@`-подавление только с комментарием на той же/предыдущей строке,
языковой `eval()` запрещён вне allowlist (`packages/orm/src/Internal/ProxyGenerator.php`),
`unserialize()` обязан указывать `allowed_classes` и не может использовать
`allowed_classes => true`; временных allowlist для `catch`/`@` нет (только `eval` в
`ProxyGenerator.php`), возвращает `0` при отсутствии нарушений и `1` при их наличии.

CI `docs` собирает MkDocs в strict-режиме (`mkdocs build --strict --config-file docs/mkdocs.yml`)
с проверкой ссылок (`validation.links.not_found: warn`), `static-analysis` запускает PHPStan
level 8 без baseline (включая `packages/*/tests`), проверку гигиены кода, API-drift и
PHP-CS-Fixer для всего проекта, `tests` — PHPUnit + coverage-гейт (строки и ветвления) +
skeleton-тесты, `security` — `composer audit`, CodeQL/Trivy secret/vuln-сканирование.

## Бенчмарки и пороги

```bash
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-all.php --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-packages.php --only=core --quick
# --only=... пишет частичный packages-<only>-latest.json, не перезаписывая packages-latest.json
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-http2.php --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-http-features.php --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-http-client.php --h2c --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-servers.php --quick
php benchmarks/bin/run-micro.php --self-test
php benchmarks/bin/check-thresholds.php
php benchmarks/bin/check-thresholds.php --quick
php benchmarks/bin/check-thresholds.php --json
```

Полный синтаксис чекера — в [`benchmarks/THRESHOLDS.md`](https://github.com/ivlev-dev/renesans/blob/main/benchmarks/THRESHOLDS.md).
В CI `.github/workflows/ci.yml` job `thresholds-check` выполняет quick-прогоны всех групп
бенчмарков (включая HTTP-клиент с `--h2c`) и проверяет свежие отчёты
`benchmarks/results/*-latest.json` через `check-thresholds.php --quick`; `run-packages.php --only=...`
пишет частичный `packages-<only>-latest.json` и не перезаписывает `packages-latest.json`.
