# Тестирование и статический анализ

## PHPUnit

Корневой `phpunit.xml` содержит набор `Root` (корневые `tests/` + проверка версии PHP и расширений)
и по одному набору на пакет; включены `failOnWarning` и `failOnRisky`.

```bash
make composer ARGS="install"
make test                                  # весь набор
make test ARGS="--testsuite=DI"            # один пакет
make test ARGS="--testsuite=OAuth2Server"
make test ARGS="--filter=itAutowiresNestedDependencies"

docker compose exec -T php ./vendor/bin/phpunit packages/http/tests
docker compose exec -T php ./vendor/bin/phpunit -c skeleton/phpunit.xml
```

Интеграционные тесты Redis/БД используют сервисы `redis`, `postgres`, `mysql`, `mongo`, `qdrant`,
`manticore` из `docker-compose.yml` (переменные `REDIS_HOST`, `REDIS_PORT`, `REDIS_DB` и т.п.).
Единый контракт готовности — `Renesans\Testing\ServiceAvailability`
(`requireRedis()`/`requireMongo()`/`requireQdrant()`/`requireManticore()`/`requireTcpService()`):

- недоступный сервис по умолчанию даёт `markTestSkipped` с диагностикой endpoint'а;
- `RENESANS_TEST_SKIP_SERVICES=1|all|<список>` принудительно пропускает сервисные тесты;
- `RENESANS_TEST_REQUIRE_SERVICES=1|all|<список>` (или `allowSkip=false`) запрещает skip и валит
  тест с понятной ошибкой; CI выставляет `RENESANS_TEST_REQUIRE_SERVICES=1`, `CI=true`,
  `RENESANS_REQUIRE_EXTENSIONS=1`;
- `RENESANS_REQUIRE_EXTENSIONS=1` (или `CI`) требует обязательные расширения окружения;
- `PasswordHasher`/`PasswordAlgorithm::isAvailable()` probes Argon2i и пропускает соответствующие
  тесты, если сборка PHP его не поддерживает; дефолт остаётся Argon2id.

## PHPStan

```bash
make analyse
make analyse ARGS="packages/orm/src"
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/oauth2-server packages/oidc
```

Уровень 8, baseline отсутствует; анализируются `src`, `packages` (включая `packages/*/tests`
всех 76 пакетов), `skeleton/src`, корневые `tests` и `benchmarks/src`; ошибки исправляются, а не
заносятся в baseline. Тесты пакетов включены в PHPStan job CI (`static-analysis`) и проверяются
наравне с `src`. Код должен
соответствовать `strict_types=1`, PSR-12 и строгой типизации.

Стиль проверяется PHP-CS-Fixer (конфигурация [`.php-cs-fixer.dist.php`](https://github.com/ivlev-dev/renesans/blob/main/.php-cs-fixer.dist.php),
`@PSR12`): `composer cs` — проверка всего репозитория, `composer cs:fix` (или `make cs-fix` в Docker)
— автоисправление. CI (`static-analysis`) запускает `php-cs-fixer fix --dry-run --diff` для всего
проекта (а не только `skeleton/src`/`benchmarks/src`), а также проверяет drift API reference:
после `php scripts/generate-api-reference.php` каталог `docs/reference/api` должен оставаться
неизменённым (достаточно `git status --porcelain -- docs/reference/api`).

## Гигиена кода

```bash
php scripts/check-code-hygiene.php
```

Скрипт проверяет `packages/*/src` (код 0 — нарушений нет, 1 — найдены нарушения) по правилам:

- пустой `catch` допустим только с комментарием-обоснованием (смысловой текст не короче 8
  символов внутри блока или строкой выше);
- подавление ошибок через `@` допустимо только с комментарием-обоснованием на той же или
  предыдущей строке;
- языковой `eval()` запрещён, кроме явного узкого allowlist
  (`packages/orm/src/Internal/ProxyGenerator.php` — генерация proxy-классов ORM);
- `unserialize()` обязан указывать `allowed_classes` и не может использовать
  `allowed_classes => true`.

Временных allowlist для `catch`/`@` нет: нарушения устраняются обработкой ошибок,
логированием или безопасными обёртками без `@`; единственный allowlist — `eval` в
`ProxyGenerator.php`.

Шаг «Проверить гигиену кода» выполняется в CI job `static-analysis` после PHPStan. Это не
замена ревью/статическому анализу, а защита от необоснованных подавлений и небезопасной
десериализации.

## Тестирование HTTP-обработчиков

`renesans/http-message` предоставляет PSR-7 `ServerRequest`/`Response`, поэтому handler, middleware,
router, CSRF, session, auth и WebAuthn можно тестировать без сокета:

```php
<?php

declare(strict_types=1);

use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\MiddlewareDispatcher;

$handler = static fn ($request) => new Response(200, [], 'ok');
$dispatcher = (new MiddlewareDispatcher($handler))->withMiddleware($middleware);

$request = new ServerRequest(
    'POST',
    'https://example.com/login',
    ['Content-Type' => 'application/x-www-form-urlencoded'],
    '_token=abc',
);

$response = $dispatcher->handle($request);
```

Для тестов с корутинами и event loop используйте `new EventLoop()` и `Loop::scoped($loop, fn () =>
...)` (внутри корутины `Loop::get()` возвращает её собственный цикл; текущая корутина хранится в
Fiber-локальном `Internal\CoroutineContext`, а не в статическом поле). `Loop::set()`/`Loop::reset()`
управляют только процессным fallback-циклом — между сценариями достаточно `Loop::reset()` или
отдельного `Loop::scoped()`. Пример:

```php
<?php

declare(strict_types=1);

use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use function Renesans\Coroutine\async;

$loop = new EventLoop();
Loop::scoped($loop, static function () use ($loop): void {
    async(static function (): void {
        // Loop::get() === $loop, даже если параллельно идут сценарии на другом EventLoop
    });
    $loop->run();
});
```

Также используйте `CoroutineRunner::run()` для БД, `InMemory*` хранилища
(`InMemoryUserProvider`, `InMemorySessionStore`, `InMemoryRateLimitStore`,
`InMemoryTwoFactorStore`, `InMemoryCredentialStore`, `InMemoryChallengeStore`), `MemoryTransport`
или `FakeMailer` для `renesans/mailer`, инъекцию `clock` (`fn (): int`) для детерминированного
времени.

## Пакет `renesans/testing`

[`renesans/testing`](https://github.com/ivlev-dev/renesans/blob/main/packages/testing/README.md) — dev-пакет с in-process клиентом и фейками
без реальных сокетов, серверов и сети. Базовый пакет **не требует PHPUnit в runtime**; PHPUnit-
хелперы (`ResponseAssertions`, `MailerTester`, `FakeMailer`, `FakeHttpClient`) вынесены в
[`renesans/testing-phpunit`](https://github.com/ivlev-dev/renesans/blob/main/packages/testing-phpunit/README.md) (namespace
`Renesans\Testing\PhpUnit`), старые имена `Renesans\Testing\*` работают как BC-алиасы при
установленном `testing-phpunit`:

- `TestClient`/`HttpTestClient` (`fromHandler`, `fromRouter`, `fromApplication`) и `TestResponse` —
  запросы `get`/`post`/`put`/`patch`/`delete`/`json`/`postJson`, cookie jar, `withServerParam`,
  `withCsrf('/auth/csrf', 'X-CSRF-Token', true)`, `withAuth($kit)`/`loginAs()`, `RequestBuilder`;
- `AuthTestKit`, `SessionTestHelper`, `UserFactory`, `TestUser` — готовый стек `SessionGuard`,
  `PasswordAuthenticator`, `RememberMeManager`, `Gate` и `AuthManager` на in-memory хранилищах;
- `MailerTester`/`FakeMailer` (из `testing-phpunit`) — обёртка `Mailer` + `MemoryTransport` с
  assertions `assertSentTo`/`assertSentCount`, извлечением ссылок `extractLinks()`/`link()` и
  токенов `extractTokens()`/`token()` из писем;
- `FakeHttpClient` (из `testing-phpunit`) — PSR-18 клиент с маршрутами `on()`, очередью `queue()`,
  журналом `requests()`/`assertSent()` для OAuth2/OIDC, S3, webhook и исходящих запросов;
- `TestClock` — управляемое время (`set`/`advance`/`rewind`, `toClosure()`) для сессий, JWT, 2FA,
  rate limit и remember-me;
- `JwtTestHelper` — `JwtManager` с `HmacKey` и `TestClock`: `token()`, `expiredToken()`, `decode()`;
- `ResponseAssertions` (из `testing-phpunit`) — общие PHPUnit-проверки статуса, заголовков и
  JSON-тела ответа;
- `ServiceAvailability` — единый readiness/skip-контракт интеграционных тестов (см. выше).

```php
<?php

declare(strict_types=1);

use Renesans\Http\Message\Response;
use Renesans\Http\Router;
use Renesans\Testing\TestClient;

$router = new Router();
$router->get('/health', static fn () => new Response(
    200,
    ['Content-Type' => 'application/json'],
    '{"status":"ok"}',
));

$response = TestClient::fromRouter($router)->get('/health');

$response->status();        // 200
$response->json('status');  // 'ok'
```

`TestClient` не выполняет редиректы и не парсит multipart автоматически (для upload используйте
`RequestBuilder::withMultipart()`/`withFile()`), а `MailerTester` ищет ссылки/токены в
`Message::$textBody`/`$htmlBody`. Базовый `renesans/testing` подключается как
`composer require --dev renesans/testing:^0.1.0`, PHPUnit-хелперы — отдельно
`composer require --dev renesans/testing-phpunit:^0.1.0` (требует `phpunit/phpunit` `^12.0 || ^13.0`;
совместимость с PHPUnit 12/13). Для интеграционных тестов `skeleton` использует настоящий
middleware pipeline из конфигурации и тесты `-c skeleton/phpunit.xml`.

## Сквозной сценарий: HTTP → auth → письмо → проверка

Типичный тест API-потока (регистрация/сброс пароля/2FA) собирается из трёх частей:

1. **Приложение/роутер** — `TestClient::fromRouter($router)` для юнит-теста handler-ов или
   `TestClient::fromApplication($app)` (либо реальный `skeleton`-pipeline) для сквозного теста.
2. **Изолированные хранилища и время** — `SessionTestHelper`/`AuthTestKit`, `InMemory*`-хранилища
   (`InMemoryUserProvider`, `InMemorySessionStore`, `InMemoryRateLimitStore`,
   `InMemoryTwoFactorStore`, `InMemoryCredentialStore`, `InMemoryChallengeStore`) и `TestClock`
   (`set`/`advance`/`rewind`, `toClosure()`), подключаемый в `SessionOptions`/`JwtOptions`/
   `RememberMeOptions`/`TwoFactor` и т.п.
3. **Почта и внешние вызовы** — `MailerTester`/`FakeMailer` вокруг `MemoryTransport` для
   `assertSentTo()`/`assertSentCount()`, извлечения ссылок `extractLinks()`/`extractTokens()`;
   `FakeHttpClient` для OAuth2/OIDC/S3/webhook (маршруты `on()`, очередь `queue()`, журнал
   `requests()`, `assertSent()`).

Для CSRF-защищённых запросов `TestClient` умеет получить токен и подставить заголовок:
`withCsrf('/auth/csrf', 'X-CSRF-Token', true)`; авторизация — `withAuth($kit)`/`loginAs()`.
`ResponseAssertions` проверяет статус, заголовки (`Set-Cookie`, `X-Request-Id`, security-заголовки)
и JSON-тело, включая отсутствие раскрытия существования пользователя.

Пример сценария с письмом:

```php
<?php

declare(strict_types=1);

use Renesans\Mailer\Address;
use Renesans\Mailer\Mailer;
use Renesans\Mailer\Transport\MemoryTransport;
use Renesans\Testing\TestClient;

$transport = new MemoryTransport();
$mailer = new Mailer($transport, new Address('no-reply@example.com', 'App'));

// ... зарегистрировать Mailer в контейнере/вызывать сервис, использующий его ...
$client = TestClient::fromApplication($app); // или fromRouter($router)
$client->withCsrf('/auth/csrf', 'X-CSRF-Token', true);

$response = $client->postJson('/auth/register', [
    'name' => 'Alice',
    'email' => 'alice@example.com',
    'password' => 'Secret123',
]);
$response->status(); // 201
$transport->last()?->textBody; // текст письма (в реальном тесте используйте MailerTester::extractTokens())
```

Для интеграционных тестов с реальным HTTP-сервером (`HttpServer` из `renesans/http-server`) и
корутинами используйте `tests/IntegrationTestCase`-подобную обвязку: поднимайте `EventLoop`,
оборачивайте сценарий в `Loop::scoped($loop, ...)` (внутри handler'а/middleware `Loop::get()`
указывает на цикл сервера), вызывайте `CoroutineRunner::run()` для БД и завершайте сервер
`stop()` в `finally`, чтобы не оставлять висящих сокетов. Для тестов router/middleware без сокета
достаточно `renesans/http-core`.

## Проверка документации и API reference

Новые публичные классы должны попасть в `docs/reference/api/`:

```bash
php scripts/generate-api-reference.php   # локальный PHP 8.6
make docs-api                            # в Docker-контейнере php
```

Генератор не включает namespace `...\Internal` и члены с `@internal`. Для документации также
проверяйте YAML `docs/mkdocs.yml` и относительные ссылки (скрипт проверки путей/якорей) перед
коммитом; MkDocs-сборка не входит в `make test`, поэтому ошибки ссылок ловятся отдельно.

## Бенчмарки и пороги

```bash
make bench-packages-quick
make bench-http2-quick
make bench-http-features-quick
make bench-http-client-quick
make bench-servers-quick
php benchmarks/bin/check-thresholds.php --quick
```

Пороги (`thresholds.json` v2) требуют `min_ops_per_sec`/`quick_min_ops_per_sec`; режим
`quick`/`full` берётся из метаданных отчёта (`config.quick`/`config.mode`), `--quick` —
legacy-override для старых отчётов. `--require-services`/`CI_REQUIRE_BENCH_SERVICES=1` делают
skipped/missing ошибкой. Подробнее — в [`benchmarks/THRESHOLDS.md`](https://github.com/ivlev-dev/renesans/blob/main/benchmarks/THRESHOLDS.md) и
[`docs/reference/benchmarks.md`](../reference/benchmarks.md).

## CI

`.github/workflows/ci.yml` выполняет:

- `composer-validate` — `composer validate --strict` для корня, `skeleton`, всех `packages/*/composer.json`
  и `benchmarks/composer.json`, `php scripts/check-package-dependencies.php` (`deps:check`),
  `composer audit --locked` (root и benchmarks) и `php -l` по `src`, `packages`, `skeleton/src`,
  `skeleton/tests`, `tests` и `benchmarks`;
- `tests` — PHPUnit корневого `phpunit.xml` с сервисами Postgres/MySQL/Mongo/Redis/Qdrant/Manticore
  (`CI=true`, `RENESANS_REQUIRE_EXTENSIONS=1`, `RENESANS_TEST_REQUIRE_SERVICES=1`; локально
  `RENESANS_TEST_SKIP_SERVICES=1|all|<list>` принудительно пропускает сервисные тесты) и покрытием
  PCOV (`coverage.xml`), затем coverage-гейт
  `php scripts/check-coverage.php --coverage=coverage.xml --min-total=80 --min-critical=70 --min-branch=40 --min-file-line=1 --min-class-line=1`
  (per-file/per-class floor не учитывает bootstrap-алиасы `packages/*/src/aliases.php` и
  subprocess-only entrypoint'ы `Runtime.php`/`WorkerProcess.php`/`application/src/Runtime/*Worker.php`/`sqlite_worker.php`;
  критичные пакеты: `http-core`, `http-server`, `http2`, `quic`, `jwt`, `auth`, `security`,
  `oauth2-server`, `oidc`, `webauthn`, `two-factor`, `redis`, `database`/`database-*`,
  `websocket`, `webhooks`, `application-bindings`, `auth-audit`,
  `auth-storage`/`auth-storage-*`, `testing-phpunit` — минимум 70% строк каждый, общее
  покрытие — не ниже 80%, ветвления — 40% при наличии branch-данных), затем
  PHPUnit `-c skeleton/phpunit.xml`;
- `static-analysis` — PHPStan level 8 (`phpstan.neon`, все пути включая `packages/*/tests`,
  без baseline), проверка гигиены кода (`scripts/check-code-hygiene.php`: пустой `catch`/`@`
  запрещены без обоснования, временных allowlist нет, `eval` только по allowlist
  `ProxyGenerator`, `unserialize` с `allowed_classes`), drift API reference
  (`generate-api-reference.php` → `docs/reference/api` без изменений) и PHP-CS-Fixer
  `fix --dry-run --diff` для всего проекта;
- `docs` — `mkdocs build --strict --config-file docs/mkdocs.yml` (ошибки ссылок/навигации валят job);
- `thresholds-check` — на каждый push/PR: сборка основного и benchmark-образов, подъём сервисов,
  quick-прогоны всех групп (`run-http2.php --quick`, `run-http-features.php --quick`,
  `run-http-client.php --h2c --quick`, `run-servers.php --quick`, `run-all.php --quick`,
  `run-packages.php --quick`) и проверка `check-thresholds.php --quick` по свежим отчётам; отчёты
  сохраняются артефактом `benchmark-reports` (в git `benchmarks/results/` не хранится).

## Фабрики сущностей и сиды в тестах

- `Renesans\Testing\Factory\Factory<T>`: `make($attrs = [])`, `create($attrs = [])` (персист через
  `EntityManager`), `count($n)`/`times($n)`, `state(array|callable)`, `sequence(callable|array)`,
  `makeMany()/createMany()`, авто-заполнение колонок `#[Column]` (включая `#[Embedded]` и
  generated id), связи (объекты/фабрики/замыкания, to-many коллекции). `Fake` — детерминируемый
  seedable генератор без Faker (`int`, `float`, `bool`, `string`, `name`, `email`, `date`,
  `dateTime`, `uuid`, `word`, `sentence`, `text`, `randomElement/choice/pick`).
- `FactoryRegistry` регистрирует entity → фабрика/класс/замыкание. `SeederInterface`/`Seeder`,
  `SeederRegistry`, `SeederRunner` (`db:seed`, `migrate:seed`, `make:seeder`) — в
  `packages/migrations`; для тестов используйте `InMemoryQueueDriver`, SQLite и
  `RecordingConnection`/фейки.
- Новые/актуальные наборы: `Validation` (121+), `OpenApi` (72), `Webhooks` (130), `Http` (240+),
  `WebSocket` (144+), `Observability` (154+), `Auth` (136 unit + Redis skip), `Features` (50),
  `Mailer` (135), `Migrations` (72), `Testing` (69), `Scheduler` (74), `Queue` (94), `ORM`
  (92), `Redis`/`MongoDB` (unit + TLS/fake-серверы, интеграционные skip без серверов).
- **Config cache:** `config:cache` создаёт JSON-кэш (`storage/cache/config.php`, `format: 2`, без
  исполнения PHP; старые PHP-кэши игнорируются и требуют пересборки); `skeleton/bootstrap.php`
  подхватывает свежий кэш по SHA-256 исходных `config/*.php` и `.env`. В CI/локально после
  изменения конфигов запускайте `config:cache`/`config:clear` или удаляйте файл.
- `make deps-check` проверяет корректность зависимостей пакетов; `composer audit` — уязвимости.
