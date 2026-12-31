LOCAL_UID := $(shell id -u)
LOCAL_GID := $(shell id -g)
DC := LOCAL_UID=$(LOCAL_UID) LOCAL_GID=$(LOCAL_GID) docker compose
BENCH_DC := docker compose -f benchmarks/docker-compose.yml
SERVICE ?=
ARGS ?=

.DEFAULT_GOAL := help

.PHONY: help up down build php logs ps composer test test-skeleton analyse deps-check hygiene size-check version-check version-bump lint cs cs-fix docs-api bench-build bench-up bench-down bench-deps bench bench-quick bench-servers bench-servers-quick bench-http-client bench-http-client-quick bench-http2-client bench-http2-client-quick bench-http2 bench-http2-quick bench-http-features bench-http-features-quick bench-packages bench-packages-quick

help:
	@echo "Доступные цели:"
	@echo "  up          Собрать и запустить контейнеры"
	@echo "  down        Остановить и удалить контейнеры (volumes сохраняются)"
	@echo "  build       Собрать образы"
	@echo "  php         Интерактивный bash в контейнере php"
	@echo "  logs        Логи сервисов (SERVICE=php для одного)"
	@echo "  ps          Список контейнеров"
	@echo "  composer    Выполнить composer (ARGS='install')"
	@echo "  test        Запустить PHPUnit (ARGS='--filter=...')"
	@echo "  test-skeleton Запустить PHPUnit для skeleton"
	@echo "  analyse     Запустить PHPStan (ARGS='packages/...')"
	@echo "  deps-check  Проверить зависимости пакетов (src/tests, require-dev, расширения, циклы, слои)"
	@echo "  hygiene     Проверить гигиену кода (catch/@/eval/unserialize)"
	@echo "  size-check  Проверить размеры пакетов (файлы/LOC/типы, baseline-лимиты)"
	@echo "  version-check Проверить версии релиза (TAG=v0.1.0 или ARGS=--tag=...)"
	@echo "  version-bump  Обновить версии манифестов/README (VERSION=0.2.0, без CHANGELOG)"
	@echo "  lint        Проверить синтаксис всех PHP-файлов (php -l)"
	@echo "  cs          Проверить стиль кода (php-cs-fixer, dry-run)"
	@echo "  cs-fix      Автоформатировать стиль кода (php-cs-fixer)"
	@echo "  docs-api    Сгенерировать API reference (docs/reference/api)"
	@echo "  bench-build Собрать benchmark-образ"
	@echo "  bench-up    Запустить benchmark-контейнер"
	@echo "  bench-down  Остановить benchmark-контейнер"
	@echo "  bench-deps  Установить composer-зависимости для бенчмарков"
	@echo "  bench       Запустить все микробенчмарки"
	@echo "  bench-quick Быстрый прогон микробенчмарков"
	@echo "  bench-servers       Серверные бенчмарки (HTTP, WebSocket, TCP)"
	@echo "  bench-servers-quick Быстрый прогон серверных бенчмарков"
	@echo "  bench-http-client       Бенчмарк Renesans HTTP-клиента"
	@echo "  bench-http-client-quick Быстрый прогон бенчмарка HTTP-клиента"
	@echo "  bench-http2-client      Бенчмарк HTTP/2 (h2c) клиента"
	@echo "  bench-http2-client-quick Быстрый прогон HTTP/2 (h2c) бенчмарка"
	@echo "  bench-http2             Бенчмарк HTTP/2 (h2c) сервера/клиента: sequential, concurrent, multiplex, push"
	@echo "  bench-http2-quick       Быстрый прогон бенчмарка HTTP/2 (h2c)"
	@echo "  bench-http-features     Бенчмарк сжатия (gzip/zstd/brotli) и response cache"
	@echo "  bench-http-features-quick Быстрый прогон бенчмарка сжатия и response cache"
	@echo "  bench-packages       Бенчмарки всех пакетов фреймворка"
	@echo "  bench-packages-quick Быстрый прогон бенчмарков пакетов"

up: build
	$(DC) up -d

down:
	$(DC) down

build:
	$(DC) build

php:
	$(DC) exec php bash

logs:
	$(DC) logs -f $(SERVICE)

ps:
	$(DC) ps

composer:
	$(DC) exec php composer $(ARGS)

test:
	@$(DC) exec php test -x vendor/bin/phpunit || (echo "PHPUnit не установлен. Выполните: make composer ARGS='install'" && exit 1)
	$(DC) exec php ./vendor/bin/phpunit $(ARGS)

analyse:
	$(DC) exec php ./vendor/bin/phpstan analyse --memory-limit=1G $(ARGS)

deps-check:
	$(DC) exec php php scripts/check-package-dependencies.php

hygiene:
	$(DC) exec php php scripts/check-code-hygiene.php

size-check:
	$(DC) exec php php scripts/check-package-size.php

version-check:
	@$(DC) exec php php scripts/check-release-version.php $(if $(TAG),--tag=$(TAG)) $(ARGS)

version-bump:
	@test -n "$(VERSION)" || (echo "Укажите версию: make version-bump VERSION=0.2.0" && exit 1)
	$(DC) exec php php scripts/check-release-version.php --set="$(VERSION)" --write

test-skeleton:
	@$(DC) exec php test -x vendor/bin/phpunit || (echo "PHPUnit не установлен. Выполните: make composer ARGS='install'" && exit 1)
	$(DC) exec php ./vendor/bin/phpunit -c skeleton/phpunit.xml $(ARGS)

lint:
	@$(DC) exec php sh -c 'set -e; find src packages skeleton/src skeleton/tests tests benchmarks -type f -name "*.php" -not -path "*/vendor/*" -print0 | xargs -0 -r -n1 -P"$$(nproc)" sh -c '\''php -l "$$1" >/dev/null || php -l "$$1"'\'' _' && echo "Синтаксис PHP OK"

cs:
	$(DC) exec php ./vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.dist.php --dry-run --diff $(ARGS)

cs-fix:
	$(DC) exec php ./vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.dist.php $(ARGS)

docs-api:
	$(DC) exec php php scripts/generate-api-reference.php

bench-build:
	$(BENCH_DC) build

bench-up:
	$(BENCH_DC) up -d

bench-down:
	$(BENCH_DC) down

bench-deps:
	$(BENCH_DC) run --rm bench composer install

bench:
	$(BENCH_DC) run --rm bench php bin/run-all.php

bench-quick:
	$(BENCH_DC) run --rm bench php bin/run-all.php --quick

bench-servers:
	$(BENCH_DC) run --rm bench php bin/run-servers.php

bench-servers-quick:
	$(BENCH_DC) run --rm bench php bin/run-servers.php --quick

bench-http-client:
	$(BENCH_DC) run --rm bench php bin/run-http-client.php

bench-http-client-quick:
	$(BENCH_DC) run --rm bench php bin/run-http-client.php --quick

bench-http2-client:
	$(BENCH_DC) run --rm bench php bin/run-http-client.php --h2c

bench-http2-client-quick:
	$(BENCH_DC) run --rm bench php bin/run-http-client.php --h2c --quick

bench-http2:
	$(BENCH_DC) run --rm bench php bin/run-http2.php

bench-http2-quick:
	$(BENCH_DC) run --rm bench php bin/run-http2.php --quick

bench-http-features:
	$(BENCH_DC) run --rm bench php bin/run-http-features.php

bench-http-features-quick:
	$(BENCH_DC) run --rm bench php bin/run-http-features.php --quick

bench-packages:
	$(BENCH_DC) run --rm bench php bin/run-packages.php

bench-packages-quick:
	$(BENCH_DC) run --rm bench php bin/run-packages.php --quick
