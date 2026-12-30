# Testing and static analysis

## PHPUnit

Root `phpunit.xml` has suite `Root` (root `tests/` plus PHP version/extension check) and one suite
per package; `failOnWarning` and `failOnRisky` are enabled.

```bash
make composer ARGS="install"
make test                                  # all root suites
make test ARGS="--testsuite=DI"            # one package
make test ARGS="--filter=itAutowiresNestedDependencies"
make test-skeleton                         # PHPUnit -c skeleton/phpunit.xml

docker compose exec -T php ./vendor/bin/phpunit packages/http/tests
docker compose exec -T php ./vendor/bin/phpunit -c skeleton/phpunit.xml
```

Redis/Postgres/MySQL/Mongo/Qdrant/Manticore integration tests use services from
`docker-compose.yml` (variables `REDIS_HOST`, `REDIS_PORT`, `REDIS_DB`, etc.) and
`Renesans\Testing\ServiceAvailability`: unreachable services are skipped by default with a clear
diagnostic; `RENESANS_TEST_SKIP_SERVICES=1|all|<list>` forces skip; in CI
`RENESANS_TEST_REQUIRE_SERVICES=1`, `RENESANS_REQUIRE_EXTENSIONS=1`, `CI=true` make missing
services/extensions fail. Protocol/TLS tests often use local fake sockets/pairs and run without
services. Every test boots a fresh `EventLoop`/container state; call `Loop::reset()` between
coroutine scenarios. `PasswordAlgorithm::isAvailable()` probes Argon2i and skips its tests when the
PHP build lacks it (default remains Argon2id).

## Static analysis and style

```bash
make analyse
make analyse ARGS="packages/orm/src"
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/oauth2-server packages/oidc
make cs
make cs-fix
```

PHPStan level 8, strict types, no baseline; analyzed paths: `src`, `packages` (including
`packages/*/tests` of all 76 packages), `skeleton/src`, root `tests`, `benchmarks/src`. Package
tests are part of the CI PHPStan job (`static-analysis`) on the same terms as `src`.
Style is checked
with PHP-CS-Fixer (`@PSR12` config `.php-cs-fixer.dist.php`); CI runs a whole-project
`php-cs-fixer fix --dry-run --diff`, not only skeleton/benchmarks. All code must use
`declare(strict_types=1)`.

CI (`.github/workflows/ci.yml`) runs `composer validate --strict` for root, skeleton, all packages
and benchmarks, `scripts/check-package-dependencies.php` (`deps:check`, empty layer baseline),
`composer audit --locked`, `php -l`, PHPUnit with PCOV coverage + `scripts/check-coverage.php
--min-total=80 --min-critical=70 --min-branch=40 --min-file-line=1 --min-class-line=1` (per-file/per-class floors skip bootstrap aliases and subprocess-only entrypoints; critical packages: http-core, http-server, http2, quic, jwt,
auth, security, application-bindings, auth-audit, auth-storage/auth-storage-*, testing-phpunit),
skeleton
tests, PHPStan level 8, code-hygiene check (`scripts/check-code-hygiene.php`), API-reference drift check
(`generate-api-reference.php` must leave `docs/reference/api` unchanged), whole-project PHP-CS-Fixer
dry-run, MkDocs `build --strict`, and quick benchmark threshold checks
(`run-http-client.php --h2c --quick` plus `check-thresholds.php --quick`).

## Code hygiene

```bash
php scripts/check-code-hygiene.php
```

The script scans `packages/*/src` (exit code 0 = clean, 1 = violations) and enforces:

- an empty `catch` requires a justification comment (meaningful text of at least 8 characters
  inside the block or on the line above);
- `@` error suppression requires a justification comment on the same or previous line;
- language `eval()` is forbidden except for the explicit narrow allowlist
  (`packages/orm/src/Internal/ProxyGenerator.php` for ORM proxy generation);
- `unserialize()` must pass `allowed_classes` and must never use `allowed_classes => true`.

Temporary allowlists for `catch`/`@` are gone: violations are fixed by handling errors, logging
or safe wrappers without `@`; the only allowlist left is `eval` in `ProxyGenerator.php`.

CI runs this check in the `static-analysis` job after PHPStan. It complements, but does not
replace, code review and static analysis.

## Testing HTTP handlers without sockets

PSR-7 `ServerRequest`/`Response` from `renesans/http-message` allow in-process handler/middleware
tests:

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

For coroutine/event loop tests use `new EventLoop()` and `Loop::scoped($loop, fn () => ...)`
(inside a coroutine `Loop::get()` returns its own loop; the current coroutine is tracked in the
Fiber-local `Internal\CoroutineContext`, not in a static field). `Loop::set()`/`Loop::reset()` only
manage the process-wide fallback loop; use `Loop::reset()` between scenarios or a dedicated
`Loop::scoped()`. Also use `CoroutineRunner::run()` for DB, `InMemory*` stores
(`InMemoryUserProvider`, `InMemorySessionStore`, `InMemoryRateLimitStore`, `InMemoryTwoFactorStore`,
`InMemoryCredentialStore`, `InMemoryChallengeStore`), `MemoryTransport`/`FakeMailer` for
`renesans/mailer`, and injectable `clock` (`fn (): int`) for deterministic time.

```php
<?php

declare(strict_types=1);

use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use function Renesans\Coroutine\async;

$loop = new EventLoop();
Loop::scoped($loop, static function () use ($loop): void {
    async(static function (): void {
        // Loop::get() === $loop even if another scenario runs on a different EventLoop
    });
    $loop->run();
});
```

## Package `renesans/testing`

Dev package ([README](https://github.com/ivlev-dev/renesans/blob/main/packages/testing/README.md)) with in-process client and fakes — no real
sockets/servers/network. The base package has **no PHPUnit runtime dependency**; PHPUnit assertions
helpers (`ResponseAssertions`, `MailerTester`, `FakeMailer`, `FakeHttpClient`) live in
[`renesans/testing-phpunit`](https://github.com/ivlev-dev/renesans/blob/main/packages/testing-phpunit/README.md) under
`Renesans\Testing\PhpUnit\*` (old `Renesans\Testing\*` names are BC aliases when installed):

- `TestClient`/`HttpTestClient` (`fromHandler`, `fromRouter`, `fromApplication`) and `TestResponse`
  — `get/post/put/patch/delete/json/postJson`, cookie jar, `withServerParam`,
  `withCsrf('/auth/csrf', 'X-CSRF-Token', true)`, `withAuth($kit)`/`loginAs()`, `RequestBuilder`;
- `AuthTestKit`, `SessionTestHelper`, `UserFactory`, `TestUser` — ready auth stack
  (`SessionGuard`, `PasswordAuthenticator`, `RememberMeManager`, `Gate`, `AuthManager`) on in-memory
  stores;
- `MailerTester`/`FakeMailer` (from `testing-phpunit`) — wrapper around `Mailer` + `MemoryTransport`
  with assertions `assertSentTo`/`assertSentCount`, link extraction `extractLinks()`/`link()`, token
  extraction `extractTokens()`/`token()`;
- `FakeHttpClient` (from `testing-phpunit`) — PSR-18 client with routes `on()`, queue `queue()`,
  request log `requests()`/`assertSent()` for OAuth2/OIDC, S3, webhooks, outbound requests;
- `TestClock` — controllable time (`set`/`advance`/`rewind`, `toClosure()`) for sessions, JWT, 2FA,
  rate limit, remember-me;
- `JwtTestHelper` — `JwtManager` with `HmacKey` and `TestClock`: `token()`, `expiredToken()`,
  `decode()`;
- `ResponseAssertions` (from `testing-phpunit`) — PHPUnit assertions for status, headers and JSON
  body;
- `ServiceAvailability` — shared readiness/skip contract (`RENESANS_TEST_REQUIRE_SERVICES`,
  `RENESANS_TEST_SKIP_SERVICES`).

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

`TestClient` does not follow redirects and does not parse multipart automatically (use
`RequestBuilder::withMultipart()`/`withFile()`); `MailerTester` searches `Message::$textBody`/
`$htmlBody`. Install the base package as
`composer require --dev renesans/testing:^0.1.0` and PHPUnit helpers separately as
`composer require --dev renesans/testing-phpunit:^0.1.0` (PHPUnit 12/13). `skeleton` tests use the
real middleware pipeline from `config/http.php` and container
(`RequestId → SecurityHeaders → Session → RateLimit → Auth → Csrf → Router`) and temporary SQLite
DB/session dirs.

## End-to-end flow (HTTP → auth → email → assertion)

1. Application/router: `TestClient::fromRouter($router)` for handlers or
   `TestClient::fromApplication($app)`/real skeleton pipeline for full flows.
2. Isolated stores/time: `AuthTestKit`/`SessionTestHelper`, `InMemory*` stores and `TestClock`.
3. Mail/external calls: `MailerTester`/`FakeMailer` around `MemoryTransport`; `FakeHttpClient` for
   OAuth2/OIDC/S3/webhooks.

```php
// Sketch: register → read token from MemoryTransport → verify email
$client = TestClient::fromApplication($app);
$client->withCsrf('/auth/csrf', 'X-CSRF-Token', true);
$response = $client->postJson('/auth/register', [
    'name' => 'Alice',
    'email' => 'alice@example.com',
    'password' => 'Secret123',
]);
$response->status(); // 201
$text = $transport->last()?->textBody ?? '';
```

For real `HttpServer` (`renesans/http-server`) integration tests run inside coroutines/EventLoop,
wrap scenarios in `Loop::scoped($loop, ...)` (handlers/middleware see the server loop via
`Loop::get()`), and always call `$server->stop()` in `finally` to release sockets. Router/middleware
tests without sockets only need `renesans/http-core`.

## Documentation/API checks

```bash
php scripts/generate-api-reference.php   # local PHP 8.6
make docs-api                            # inside Docker container
```

The generator scans `packages/*/src`, uses Composer autoload + Reflection, skips `...\Internal`
namespaces and `@internal` members, and writes `docs/reference/api/index.md` plus per-package pages.
Validate `docs/mkdocs.yml` YAML and relative links separately before committing docs changes.

## Limitations

- No browser/E2E tests in this repo; visual/UI testing is not applicable (API-only).
- External service integration tests are skipped locally when services are down (use
  `RENESANS_TEST_REQUIRE_SERVICES=1` to fail instead); CI runs them with Docker services. Run
  `make test` locally with `make up` to cover drivers/stores.
- PHPStan level 8 covers `packages/*/tests` too; there is no baseline, so fix types instead of
  adding ignores.
- Benchmark thresholds depend on machine/environment; local runs are informational, CI compares
  report metadata (`config.quick`/`config.mode`) against `thresholds.json` v2 (required
  `quick_min_ops_per_sec` for `latest.json`/`servers-latest.json`; `--quick` is a legacy override
  for old reports; `--require-services`/`CI_REQUIRE_BENCH_SERVICES=1` fail on skipped/missing; JIT
  parity with `opcache.jit=tracing`/`128M`); `run-packages.php --only=`
  writes partial reports without overwriting `packages-latest.json`, `run-micro.php --self-test`
  checks even/odd median, QUIC quick uses 3 rounds vs 5 full, OpenSwoole may be skipped.

See also: [Russian testing guide](../guides/testing.md), [Skeleton](https://github.com/ivlev-dev/renesans/blob/main/skeleton/README.md).
