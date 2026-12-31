# Участие в разработке Renesans

Спасибо за интерес к проекту! Ниже — минимальный процесс, который помогает
держать изменения предсказуемыми и безопасными.

## Архитектурные рамки

- Фреймворк позиционируется как **API-only**: шаблонизатор и рендеринг HTML
  на стороне фреймворка не входят в ядро.
- Деплой поддерживается **только собственным runtime** (`renesans/runtime`).
  Адаптеры для PHP-FPM, RoadRunner и аналогичных внешних рантаймов не
  добавляются.
- Минимальная версия — PHP 8.6 с `declare(strict_types=1)` во всех PHP-файлах.
- Пакеты в `packages/*` должны иметь минимальные явные зависимости и не
  тянуть лишние сторонние библиотеки без обоснования в PR.
- Каждый импорт `Renesans\...` в `packages/<pkg>/src` должен быть объявлен в
  `require` манифеста пакета (кроме самого пакета). Опциональные/динамические
  ссылки оформляются через `suggest` + guard и явный allowlist в
  `scripts/check-package-dependencies.php`.
- Импорты `Renesans\...` в `packages/<pkg>/tests` должны быть объявлены в
  `require` или `require-dev`; пакеты с тестами также объявляют
  `phpunit/phpunit` в `require-dev` и `autoload-dev`. Интеграционный набор
  `http-core`/`http-server` закреплён за `packages/http/tests` (метапакет
  `renesans/http`); тесты `auth-audit` распределены по `packages/auth/tests`,
  `packages/auth-rbac/tests`, `packages/auth-passkeys/tests` и
  `packages/two-factor/tests`, а SQL-адаптеров `auth-storage-*` — за
  `packages/auth-storage/tests`; владение описано в README пакетов.
- Используемые расширения PHP (`ext-pcntl`, `ext-openssl`, `ext-mbstring`,
  `ext-dom`, `ext-xml`, `ext-sqlite3`, `ext-inotify` и т.п.) объявляются в
  `require` для безусловного использования или в `suggest` вместе с
  проверкой доступности для опционального.
- Новые зависимости на прикладной слой (`renesans/application`,
  `renesans/console`) запрещены; baseline слоёв пуст (`layerBaseline = []`),
  единственное исключение — интеграционный `renesans/application-bindings`
  (см. [`docs/architecture/overview.md`](docs/architecture/overview.md)).
- Гигиена кода (`scripts/check-code-hygiene.php`): пустой `catch` и `@`
  требуют обоснования, языковой `eval()` запрещён вне allowlist,
  `unserialize()` обязан задавать `allowed_classes`.
- Размер пакетов контролируется `scripts/check-package-size.php` (файлы/LOC/типы
  в `packages/*/src`, baseline-лимиты крупных пакетов; план декомпозиции и
  правила повышения лимитов — в
  [`docs/architecture/package-decomposition.md`](docs/architecture/package-decomposition.md)).
  Новые пакеты не должны превышать дефолтные лимиты без ADR и явного baseline.
- Новые доменные исключения, которым нужен HTTP-статус, следуют контракту
  `Renesans\Http\Message\HttpExceptionInterface` либо добавляются в allowlist
  `ExceptionMapper` по правилам
  [`docs/architecture/exception-contract.md`](docs/architecture/exception-contract.md)
  (без новых зависимостей `http-core` на доменные пакеты).

## Подготовка окружения

```bash
cp .env.example .env
make up
make composer ARGS="install"
```

Все команды выполняются в контейнере `renesans/php:8.6` (`make php` — shell).

## Процесс изменения

1. Создайте отдельную ветку от актуального `main`.
2. Сделайте небольшое сфокусированное изменение и добавьте тесты.
3. Локально выполните проверки из раздела «Проверки» ниже.
4. Откройте pull request по шаблону `.github/pull_request_template.md`.
5. Опишите мотивацию, влияние на публичный API и риски. Для security-правок
   не раскрывайте детали уязвимости в публичном PR — см. [`SECURITY.md`](SECURITY.md).

## Стиль кода

- PSR-12, отступ 4 пробела, переводы строк LF, UTF-8 без BOM, финальный перевод
  строки в каждом файле (см. `.editorconfig`).
- `declare(strict_types=1);`, строгая типизация, явные типы параметров и
  возвращаемых значений; PHPStan level 8 без baseline.
- Имена классов/интерфейсов — PascalCase, методов/переменных — camelCase,
  констант — UPPER_SNAKE_CASE. Файл содержит один публичный класс/интерфейс.
- Комментарии и сообщения об ошибках — на русском языке, если это публичное
  пользовательское сообщение; технические идентификаторы — на английском.
- Форматирование PHP проверяется `php-cs-fixer` (`composer cs`,
  конфигурация `.php-cs-fixer.dist.php`); не переформатируйте чужие
  несвязанные файлы в рамках одного PR.

## Тесты и проверки

```bash
make test                                  # корневой PHPUnit (пакеты + tests/)
make test ARGS="--testsuite=Auth"          # один набор
make test-skeleton                         # тесты каркаса (skeleton/phpunit.xml)
make analyse                               # PHPStan level 8
make deps-check                            # зависимости src/tests, require-dev, расширения, слои
make lint                                  # php -l по всем PHP-файлам
php scripts/check-code-hygiene.php         # гигиена исходников
make size-check                            # guard размера пакетов (файлы/LOC/типы)
php scripts/check-package-size.php --self-test  # self-test guard размера пакетов
make version-check TAG=v0.1.0              # версии релиза: манифесты, зависимости, README, CHANGELOG
```

Покрытие проверяется через PCOV:
`docker compose exec -T php php -d pcov.enabled=1 -d pcov.directory=/app ./vendor/bin/phpunit --coverage-clover=coverage.xml`
и `php scripts/check-coverage.php --coverage=coverage.xml --min-total=80 --min-critical=70 --min-branch=40 --min-file-line=1 --min-class-line=1`.
Per-file/per-class floor не учитывает bootstrap-алиасы (`packages/*/src/aliases.php`) и
subprocess-only entrypoint'ы (`Runtime.php`, `WorkerProcess.php`, `application/src/Runtime/*Worker.php`,
`sqlite_worker.php`), покрытие которых не собирается в родительском процессе PCOV.

Без Docker (если PHP 8.6 и зависимости установлены на хосте):

```bash
composer install
composer validate --strict
composer audit --locked
composer deps:check
vendor/bin/phpunit --colors=never
vendor/bin/phpunit -c skeleton/phpunit.xml --colors=never
vendor/bin/phpstan analyse --memory-limit=1G --no-progress
composer cs
```

При изменении производительности запустите быстрые бенчмарки и проверьте
пороги: см. [`benchmarks/THRESHOLDS.md`](benchmarks/THRESHOLDS.md).

## Версионирование и релизы

- Используется SemVer 2.0. Текущая линия — `0.1.x`, обратная совместимость до
  `1.0.0` не гарантируется, но breaking changes фиксируются в `CHANGELOG.md`.
- В `composer.json` пакетов поле `version` не указывается (рекомендация
  Composer): в монорепозитории версия для path-репозиториев задаётся в
  `repositories[].options.versions` в корневом `composer.json`,
  `skeleton/composer.json` и `benchmarks/composer.json`, а для внешних
  потребителей — git-тегами монорепозитория `vX.Y.Z` (допускаются
  pre-release/build по SemVer 2.0: `v0.1.0-rc.1`, `v0.1.0+build.5`,
  `v0.1.0-rc.1+build.5`). Отдельной публикации в Packagist нет: релиз — это
  git-тег монорепозитория и GitHub Release.
- Единая проверка/синхронизация версий — `scripts/check-release-version.php`
  (чистый PHP, без Composer-зависимостей):
  - `php scripts/check-release-version.php --tag=v0.1.0` (или
    `make version-check TAG=v0.1.0`) — read-only проверка с кодом выхода `1`
    при нарушениях. Версия в манифестах равна тегу без ведущего `v` (для
    `v0.1.0-rc.1` — `0.1.0-rc.1`); проверяются `options.versions` трёх
    манифестов, все внутренние зависимости `renesans/*` в
    `require`/`require-dev` (constraint `^<version>` или точный `<version>`,
    для `v0.1.0-rc.1` — `^0.1.0-rc.1` или `0.1.0-rc.1`), баннеры
    `git-тег монорепозитория` с `v<version>` в `packages/*/README.md` и
    раздел `## [<version>]` в `CHANGELOG.md`.
  - `php scripts/check-release-version.php --set=0.2.0` (или
    `make version-bump VERSION=0.2.0`) — бамп: обновляет `options.versions`,
    внутренние constraint'ы (сохраняя `^` или точное закрепление) и баннеры
    README, после чего запускает проверку. `--tag=... --write` делает то же
    для версии из тега. Скрипт не создаёт раздел `CHANGELOG.md`: без него
    файлы всё равно обновляются, но код выхода остаётся `1` — добавьте
    раздел и повторите read-only проверку.
- При выпуске версии синхронно обновляются: `CHANGELOG.md` (раздел
  `## [<version>]`), версии через скрипт (манифесты, зависимости, README
  пакетов) и git-тег `v<version>`. Тег ставится только на коммит с зелёным CI
  workflow `ci.yml` (push в `main` или `workflow_dispatch` CI).
- Workflow `release.yml` (push SemVer-тега или `workflow_dispatch` с `tag`)
  проверяет структуру пакетов (`LICENSE`, `CHANGELOG.md`, `README.md`,
  `composer.json`), вызывает `scripts/check-release-version.php --tag=...`,
  требует успешный запуск CI `ci.yml` на SHA коммита тега (если запуск ещё
  выполняется, ждёт до 10 минут; появление запуска после push тега — до
  2 минут; иначе падает с понятной ошибкой), валидирует composer-манифесты
  (`composer validate --strict`) и создаёт GitHub Release с `--verify-tag`.
  Packagist/split не используются.
- `composer.lock` и `benchmarks/composer.lock` обновляются через Composer
  (`composer update --lock` / `composer require`), вручную не правятся.

## Коммиты и pull request

- Один логический коммит на задачу; сообщения в формате
  [Conventional Commits](https://www.conventionalcommits.org/ru/v1.0.0/) на
  русском языке: `feat: ...`, `fix: ...`, `refactor: ...`, `test: ...`,
  `docs: ...`, `chore: ...`.
- В PR укажите: что изменено, зачем, как проверено (команды и результат),
  обратная совместимость, риски. Приложите вывод тестов/линтера при наличии.
- Участвуя в проекте, вы соглашаетесь с [`CODE_OF_CONDUCT.md`](CODE_OF_CONDUCT.md).
  Отправляя вклад, вы соглашаетесь лицензировать его по MIT License.

## Лицензия

Проект распространяется по лицензии MIT (см. [`LICENSE`](LICENSE)).
