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
- Используемые расширения PHP (`ext-pcntl`, `ext-openssl`, `ext-mbstring`,
  `ext-dom`, `ext-xml`, `ext-sqlite3`, `ext-inotify` и т.п.) объявляются в
  `require` для безусловного использования или в `suggest` вместе с
  проверкой доступности для опционального.
- Новые зависимости на прикладной слой (`renesans/application`,
  `renesans/console`) запрещены; существующие нарушения зафиксированы в
  baseline скрипта проверки зависимостей и перечислены в
  [`docs/architecture/overview.md`](docs/architecture/overview.md).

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
make deps-check                            # зависимости packages/*/composer.json
make lint                                  # php -l по всем PHP-файлам
```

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

- Используется SemVer. Текущая линия — `0.1.x`, обратная совместимость до
  `1.0.0` не гарантируется, но breaking changes фиксируются в `CHANGELOG.md`.
- В `composer.json` пакетов поле `version` не указывается (рекомендация
  Composer): в монорепозитории версия для path-репозиториев задаётся в
  `repositories[].options.versions` в корневом `composer.json`,
  `skeleton/composer.json` и `benchmarks/composer.json`, а для внешних
  потребителей — git-тегами вида `v0.1.0` (пакеты публикуются/подключаются
  по тегам монорепозитория).
- При выпуске версии синхронно обновляются: `CHANGELOG.md`, версии в
  `options.versions` всех трёх манифестов и git-тег.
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
