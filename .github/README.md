# CI

Workflow описан в `.github/workflows/ci.yml` и запускается на `push`, `pull_request` и вручную через `workflow_dispatch`.

## Jobs

- `composer-validate` — `composer validate --strict` для `composer.json`, `skeleton/composer.json`, всех `packages/*/composer.json` и `benchmarks/composer.json` в образе `composer:2`, `composer audit --locked` для root и `benchmarks`, а также `php -l` по `src`, `packages`, `skeleton/src`, `skeleton/tests`, `tests` и `benchmarks` (кроме `vendor`) в образе `php:8.6-cli`.
- `tests` — сборка образа `renesans/php:8.6` из `docker/php/Dockerfile` (Buildx, кеш `type=gha`), создание `.env` из `.env.example` с уникальными паролями `POSTGRES_PASSWORD`/`MYSQL_PASSWORD`/`MYSQL_ROOT_PASSWORD`/`MONGO_PASSWORD`/`REDIS_PASSWORD` (`openssl rand -hex 32`, без вывода значений в лог), запуск всего стека `docker compose up -d --wait`, дополнительная проверка готовности Qdrant (`6333/readyz`) и Manticore (`9306`, `9308`), `composer install` в контейнере `php`, прогон корневого PHPUnit с PCOV и `--coverage-clover=coverage.xml` (артефакт `coverage-xml`), затем `./vendor/bin/phpunit -c skeleton/phpunit.xml --colors=never`. При падении выводятся `docker compose ps` и логи сервисов.
- `static-analysis` — тот же образ PHP из кеша, `composer install` через `docker run`, `./vendor/bin/phpstan analyse --memory-limit=1G --no-progress` по `phpstan.neon` (`src`, `packages`, `skeleton/src`, `tests`, `benchmarks/src`) и `php-cs-fixer fix --dry-run --diff --path-mode=intersection skeleton/src benchmarks/src`.
- `thresholds-check` — на каждый push/PR и `workflow_dispatch`: собирает основной и benchmark-образы, создаёт `.env` тем же шагом с уникальными секретами (нужен и для `docker compose up`, и для benchmark-контейнера через `env_file: ../.env`), поднимает сервисы, выполняет quick-прогоны всех групп бенчмарков и затем `check-thresholds.php --quick` по свежим отчётам; отчёты загружаются артефактом `benchmark-reports` (включая случай падения).

## Особенности

- Проект использует `COMPOSE_PROJECT_NAME=renesans`, чтобы имена сети и томов были предсказуемыми.
- `UID`/`GID` контейнера берутся у пользователя runner, чтобы файлы `vendor` и кешей не создавались с чужими правами.
- `docker-compose.yml` требует обязательные `POSTGRES_PASSWORD`, `MYSQL_PASSWORD`, `MYSQL_ROOT_PASSWORD`, `MONGO_PASSWORD`, `REDIS_PASSWORD` (подстановка `${VAR:?}`), а Redis запускается с `requirepass`; jobs `tests` и `thresholds-check` перед `docker compose up` создают `.env` из `.env.example` и заполняют эти переменные случайными значениями.
- Сервисы `postgres`, `mysql`, `mongo`, `redis`, `qdrant` и `manticore` имеют healthcheck в `docker-compose.yml` и ожидаются через `docker compose up --wait`; workflow дополнительно проверяет готовность Qdrant (`/readyz`) и Manticore (`9306`, `9308`) из контейнера `php` по именам сервисов (порты наружу не публикуются).
- PHPStan и PHP-CS-Fixer установлены в `require-dev` корневого `composer.json`; CI вызывает их напрямую через `vendor/bin/` (аналогично `make analyse` / `composer cs`).
- Кешируются `vendor` (по `composer.lock` и `composer.json`) и слои Docker-образа PHP.
- PCOV устанавливается в `docker/php/Dockerfile` через PIE (`vitaliyboyko/pcov:2.1.4`, форк с поддержкой PHP 8.6) и по умолчанию выключен (`pcov.enabled=0`); включается только в шаге покрытия.
- PSR-12 проверяется PHP-CS-Fixer только для чистых каталогов `skeleton/src` и `benchmarks/src`: в существующих пакетах есть исторический долг форматирования; полный список ошибок можно получить локально через `composer cs`.
