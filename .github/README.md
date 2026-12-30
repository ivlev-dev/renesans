# CI и релизы

Workflow описан в `.github/workflows/ci.yml` и запускается на `push`, `pull_request` и вручную через `workflow_dispatch`. Релизы описаны в `.github/workflows/release.yml` и запускаются по тегу `vX.Y.Z` или вручную.

## Jobs CI

- `composer-validate` — `composer validate --strict` для `composer.json`, `skeleton/composer.json`, всех `packages/*/composer.json` и `benchmarks/composer.json` в образе `composer:2`, `composer audit --locked` для root, `benchmarks` и `skeleton` (lock skeleton генерируется при отсутствии), `scripts/check-package-dependencies.php` (импорты `src` и `tests`, `require`/`require-dev`, расширения, циклы, слои) и `php -l` по `src`, `packages`, `skeleton/src`, `skeleton/tests`, `tests` и `benchmarks` (кроме `vendor`) в образе `php:8.6-cli`.
- `tests` — сборка образа `renesans/php:8.6` из `docker/php/Dockerfile` (Buildx, кеш `type=gha`), создание `.env` из `.env.example` с уникальными паролями `POSTGRES_PASSWORD`/`MYSQL_PASSWORD`/`MYSQL_ROOT_PASSWORD`/`MONGO_PASSWORD`/`REDIS_PASSWORD` (`openssl rand -hex 32`, без вывода значений в лог), запуск всего стека `docker compose up -d --wait`, дополнительная проверка готовности Qdrant (`6333/readyz`) и Manticore (`9306`, `9308`), `composer install` в контейнере `php`, прогон корневого PHPUnit с PCOV и `--coverage-clover=coverage.xml`, coverage-гейт `scripts/check-coverage.php --coverage=coverage.xml --min-total=80 --min-critical=70 --min-branch=40 --min-file-line=1 --min-class-line=1` (вывод дублируется в `$GITHUB_STEP_SUMMARY`, артефакт `coverage-xml` содержит `coverage.xml` и `coverage-summary.txt`), затем `./vendor/bin/phpunit -c skeleton/phpunit.xml --colors=never`. При падении выводятся `docker compose ps` и логи сервисов.
- `static-analysis` — тот же образ PHP из кеша, `composer install` через `docker run`, `./vendor/bin/phpstan analyse --memory-limit=1G --no-progress` по `phpstan.neon` (`src`, `packages`, `skeleton/src`, `tests`, `benchmarks/src`, level 8 без baseline), проверка гигиены `php scripts/check-code-hygiene.php` (пустой `catch`/`@` с обоснованием, `eval` только по allowlist, `unserialize` с `allowed_classes`), проверка drift API reference (`scripts/generate-api-reference.php` + `git status --porcelain -- docs/reference/api`) и `php-cs-fixer fix --dry-run --diff --using-cache=no` для всего проекта (PSR-12, проходит на текущем HEAD).
- `docs` — `mkdocs build --strict --config-file docs/mkdocs.yml` с включённой проверкой внутренних ссылок (`validation.links.not_found: warn`, `anchors: warn`, `absolute_links: warn`, `unrecognized_links: warn`).
- `security` — `gitleaks` (SARIF-отчёт, неблокирующий), `Trivy` fs-сканирование `vuln,secret,misconfig` HIGH/CRITICAL с SARIF-отчётом (неблокирующее) и загрузка артефакта `security-reports`. Блокирующим security-гейтом остаётся `composer audit` в `composer-validate`.
- `codeql` — CodeQL PHP SAST (`github/codeql-action/init` + `analyze`, SARIF загружается в Code Scanning; шаги не блокируют workflow при недоступности GHAS).
- `thresholds-check` — на каждый push/PR и `workflow_dispatch`: собирает основной и benchmark-образы, создаёт `.env` тем же шагом с уникальными секретами (нужен и для `docker compose up`, и для benchmark-контейнера через `env_file: ../.env`), поднимает сервисы, выполняет quick-прогоны всех групп бенчмарков и затем `check-thresholds.php --quick` по свежим отчётам (вывод и пороги пишутся в `$GITHUB_STEP_SUMMARY`); отчёты загружаются артефактом `benchmark-reports` (включая случай падения).

## Security и supply-chain

- GitHub Actions закреплены по commit SHA (с указанием тега в комментарии), Docker-образы PHP/Composer/PIE и сервисов `docker-compose.yml` — по digest.
- `composer audit --locked` выполняется для root, `benchmarks` и `skeleton`.
- `.github/dependabot.yml` обновляет Composer, GitHub Actions и Docker-образы.

## Релизная политика (monorepo-only)

- Пакеты не публикуются отдельно в Packagist и не выполняют split в отдельные репозитории: версия задаётся git-тегом монорепозитория `vX.Y.Z` и `repositories[].options.versions` в корневом `skeleton`/`benchmarks` манифестах.
- Workflow `release.yml` проверяет формат SemVer-тега, наличие `LICENSE`/`CHANGELOG.md`/`README.md` во всех пакетах, синхронизацию версий во всех трёх манифестах, раздел `## [X.Y.Z]` в `CHANGELOG.md`, `composer validate --strict` и создаёт GitHub Release через `gh release create --verify-tag` с явной monorepo-политикой подключения через path-репозиторий или git-тег.
- В каждом пакете есть `LICENSE` (MIT) и краткий `CHANGELOG.md` со ссылкой на корневой журнал.

## Особенности

- Проект использует `COMPOSE_PROJECT_NAME=renesans`, чтобы имена сети и томов были предсказуемыми.
- `UID`/`GID` контейнера берутся у пользователя runner, чтобы файлы `vendor` и кешей не создавались с чужими правами.
- `docker-compose.yml` требует обязательные `POSTGRES_PASSWORD`, `MYSQL_PASSWORD`, `MYSQL_ROOT_PASSWORD`, `MONGO_PASSWORD`, `REDIS_PASSWORD` (подстановка `${VAR:?}`), а Redis запускается с `requirepass`; jobs `tests` и `thresholds-check` перед `docker compose up` создают `.env` из `.env.example` и заполняют эти переменные случайными значениями.
- Сервисы `postgres`, `mysql`, `mongo`, `redis`, `qdrant` и `manticore` имеют healthcheck в `docker-compose.yml` и ожидаются через `docker compose up --wait`; workflow дополнительно проверяет готовность Qdrant (`/readyz`) и Manticore (`9306`, `9308`) из контейнера `php` по именам сервисов (порты наружу не публикуются).
- PHPStan и PHP-CS-Fixer установлены в `require-dev` корневого `composer.json`; CI вызывает их напрямую через `vendor/bin/` (аналогично `make analyse` / `composer cs`).
- Кешируются `vendor` (по `composer.lock` и `composer.json`) и слои Docker-образа PHP.
- PCOV устанавливается в `docker/php/Dockerfile` через PIE (`vitaliyboyko/pcov:2.1.4`, форк с поддержкой PHP 8.6) и по умолчанию выключен (`pcov.enabled=0`); включается только в шаге покрытия; ветвления измеряются только при наличии `conditionals` в Clover (иначе порог ветвлений пропускается).
- PHP-CS-Fixer проверяет весь проект (`.`, включая `packages`, `tests`, `skeleton`, `benchmarks`), а не только `skeleton/src`/`benchmarks/src`.
