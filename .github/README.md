# CI

Workflow описан в `.github/workflows/ci.yml` и запускается на `push`, `pull_request` и вручную через `workflow_dispatch`.

## Jobs

- `composer-validate` — `composer validate --strict` в образе `composer:2` и проверка синтаксиса всех PHP-файлов (`src`, `packages`, `tests`, `benchmarks/src`) через `php -l` в образе `php:8.6-cli`.
- `tests` — сборка образа `renesans/php:8.6` из `docker/php/Dockerfile` (Buildx, кеш `type=gha`), запуск всего стека `docker compose up -d --wait`, ожидание готовности Qdrant (`6333/readyz`) и Manticore (`9306`, `9308`), `composer install` в контейнере `php` и полный прогон `./vendor/bin/phpunit --colors=never`. При падении выводятся `docker compose ps` и логи сервисов.
- `static-analysis` — тот же образ PHP из кеша, `composer install` через `docker run` и `./vendor/bin/phpstan analyse --memory-limit=1G --no-progress` по `phpstan.neon`.

## Особенности

- Проект использует `COMPOSE_PROJECT_NAME=renesans`, чтобы имена сети и томов были предсказуемыми.
- `UID`/`GID` контейнера берутся у пользователя runner, чтобы файлы `vendor` и кешей не создавались с чужими правами.
- Сервисы `postgres`, `mysql`, `mongo`, `redis` имеют healthcheck в `docker-compose.yml` и ожидаются через `docker compose up --wait`. У `qdrant` и `manticore` healthcheck нет, поэтому workflow отдельно ждёт их TCP/HTTP-готовности из контейнера `php` по именам сервисов (порты наружу не публикуются).
- Анализ запускается напрямую через `vendor/bin/phpstan`, поэтому не зависит от появления цели `make analyse` / composer-скрипта `analyse`; после добавления цели её можно подключить вместо прямой команды. Если `phpstan` отсутствует в `composer.json`, job `static-analysis` упадёт до добавления зависимости в `require-dev`.
- Кешируются `vendor` (по `composer.lock` и `composer.json`) и слои Docker-образа PHP.
