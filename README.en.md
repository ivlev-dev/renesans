# Renesans

[![CI](https://github.com/ivlev-dev/renesans/actions/workflows/ci.yml/badge.svg)](https://github.com/ivlev-dev/renesans/actions/workflows/ci.yml)
[![Release](https://img.shields.io/badge/release-v0.1.0-blue)](https://github.com/ivlev-dev/renesans/releases)
[![PHP](https://img.shields.io/badge/PHP-8.6-777BB4?logo=php&logoColor=white)](https://www.php.net/)

[Renesans](https://github.com/ivlev-dev/renesans) is an asynchronous backend framework for
**PHP 8.6**, distributed as a monorepo of Composer packages `renesans/*`.

- **License:** [MIT](LICENSE)
- **Architecture:** **API-only** — no template engine
- **Production runtime:** only the built-in [`renesans/runtime`](packages/runtime/README.md) — no
  PHP-FPM/RoadRunner adapters
- **Versioning:** Semantic Versioning; current package line `0.1.0` (released 2026-12-31),
  post-release changes in `[Unreleased]` ([CHANGELOG.md](CHANGELOG.md)); **76 packages**

Russian documentation: [README.md](README.md) · [docs/index.md](docs/index.md).

## Key features

- **Event loop & coroutines** — native PHP 8.6 Polling API (`Io\Poll\*`), Fiber coroutines
  (`async`/`await`, `Channel`, `Mutex`, `Semaphore`, `TaskGroup`, cancellation). Current coroutine
  and loop are Fiber-local (`Loop::scoped()`, `CoroutineContext`/`LoopContext`); `Loop::set()`/
  `reset()` only manage the process-wide fallback loop.
- **HTTP/1.1, HTTP/2 & QUIC** — `renesans/http` compatibility metapackage installing
  `renesans/http-core` (router, PSR-15 middleware, CORS, compression, cache, static files, SSE,
  versioning, serialization/errors) and `renesans/http-server` (`HttpServer`, HTTP/1.1/HTTP/2
  transport, upgrade/push/WebTransport hook), both sharing namespace `Renesans\Http\`; own TCP/TLS
  transport, keep-alive, pipelining, chunked/streaming bodies, gzip/deflate/zstd/brotli, TLS/ALPN,
  h2c, server push; shared HTTP/2 connection layer (`Renesans\Http2\Connection\*`); PSR-18 HTTP
  client with `addressFilter` IP pinning and TLS 1.2+ floor (TE+CL responses rejected, HTTP/2
  forbids connection-specific headers/`TE` except `te: trailers`);
  HTTP/1.1 rejects `TE` in HTTP/1.0 and TE+CL, verifies response `Content-Length`; HTTP/2 validates
  connection-specific/TE/Content-Length/pseudo headers and logs errors via optional PSR-3 logger;
  Router normalizes paths (`%2F` → `/`, dot-segments collapsed) and bounds its method cache;
  WebSocket RFC 6455; QUIC v1 / TLS 1.3 / HTTP/3 / WebTransport-h3 / WebTransport over HTTP/2
  with hardened defaults (TLS verification via system CAs with mandatory `serverName`, opt-out
  only via `insecure: true`; Retry, per-IP rate limit, connection limits, `maxIdleTimeout=30s`,
  incoming stream limits, enforced idle timeout/PTO limit, coalesced datagrams/PN>2³²,
  frame-level enforcement, 3× anti-amplification, SAN-only validation, HTTPS-only/global-unicast
  revocation fetcher with all-A/AAAA validation and IP pinning, HTTP/3 accepts only authenticated
  0-RTT early streams, 0-RTT replay-cache contract for multi-worker).
- **Data** — connection pool, own PostgreSQL/MySQL/SQLite wire drivers (no PDO), MongoDB/ODM,
  RESP3 Redis client, PSR-6/PSR-16 cache, DataMapper ORM, migrations, queues
  (`InMemory`/`Redis`/`Database`) with workers/dead-letter and lease renewal for long jobs, cron
  scheduler with distributed locks and `taskTimeoutSeconds=300` task timeout, atomic tag indexes
  with `withLock` (Mutex/`flock`/Redis lock), local and S3/MinIO storage with SigV4 and signed
  URLs. Migrations recompute pending under lock (`fresh()`/`wipe()` locked too); ORM flushes roll
  back UoW state on failure, batch eager to-one without N+1 and store `BackedEnum` as backing
  values; MongoDB-ODM criteria use an operator allowlist (`$where`/`$expr` rejected); pool closes
  pinned connections and isolates protocol errors. Remote DB/Redis/MongoDB connections use
  verified TLS by default (loopback remains plaintext; explicit dev opt-out); Qdrant/Manticore/S3
  require HTTPS by default. `ConfigCache`/`ReflectionCache`/OpenAPI caches use `0700`/`0600`;
  `ConfigCache` stores JSON (`format: 2`) and is never included/required as PHP (symlink/foreign
  owner/broad permissions rejected, legacy PHP caches ignored/rebuild with `config:cache`);
  owner verification requires `ext-posix` — without it the cache fails closed (`store()`/
  `compile()`/`load()` throw `ConfigException`, `isFresh()` is `false`, `loadIfFresh()` is `null`)
  unless the explicit unsafe opt-in `ConfigCache::allowInsecureMissingPosixFallback(true)` is set
  (falls back to `getmyuid()`, development/non-POSIX only);
  `ReflectionCache`/OpenAPI use `allowed_classes=false`/JSON without PHP execution; all check
  `.env`/config freshness.
- **Auth & security** — Argon2id passwords, sessions/cookies/CSRF, session/JWT/API guards,
  Gate/policies (`renesans/auth-rbac`: `Renesans\Auth\Rbac\*`, BC alias `Renesans\Auth\Gate`),
  shared contracts (`renesans/auth-contracts`: `Renesans\Auth\Contracts\{UserInterface,AuthException,
  AuthorizationException}`, BC aliases), remember-me (atomic consume + tombstone reuse detection),
  password reset/email verification (anti-enumeration timing alignment: same `save()` +
  one `deleteByTokenHash()` sequence for known/unknown users), OAuth2 server/client (PAR,
  device grant, DPoP, JAR/JARM; atomic refresh rotation via
  `RefreshTokenStoreInterface::consumeByHash()`, introspection deny-by-default via explicit
  `introspectionClients` allowlist otherwise `403`), OIDC RP/provider (HTTPS-only issuer/endpoints,
  `allowedEndpointHosts`, non-redirecting/IP-pinning transport via
  `NonRedirectingHttpClientInterface` + `AddressFilteringHttpClientInterface`/`withAddressFilter()`
  and `EndpointAddressPolicy`, all `3xx` rejected, marker-only clients rejected unless
  `allowUnsafeRedirectingClient` is set, policy-aware discovery cache
  `PolicyAwareDiscoveryCacheInterface`/`getForPolicy()` revalidated against current options with
  poisoned entries deleted, and re-wrapping the transport never widens its policy; JWKS
  force-refresh throttled by `refreshCooldownSeconds=30`; `DatabaseTokenStore` requires callbacks
  and encrypts token JSON AEAD v2 (fail-closed without them; plaintext only with explicit
  `allowPlaintext: true`), legacy v1 read/upgraded on save),
  WebAuthn/passkeys (`renesans/auth-passkeys`,
  `Renesans\Auth\Passkeys\*`),
  TOTP/HOTP 2FA (secrets
  encrypted at rest via callbacks/AAD, fail-closed without `APP_KEY`; recovery codes use HMAC-SHA256
  `r1$` with pepper, legacy Argon2 still verifiable; verification/enrollment throttles throw
  `TooManyAttemptsException`; `TwoFactorManager::create()` without a shared `TimeStepStoreInterface`
  throws `InsecureTimeStepStoreException`, in-memory replay is an explicit opt-in for tests/single
  process; legacy base64 TOTP secrets require re-enrollment or one-time migration),
  rate limiting (`Renesans\RateLimit\ClientIpRateLimitKeyResolver`; implicit memory store forbidden
  in production via fail-closed provider, shared store or `allow_implicit_memory: true`), auth
  audit (`renesans/auth-audit`), SMTP `AUTH` rejected without TLS unless `allowInsecureAuth: true`,
  SQL adapters split into `renesans/auth-storage-*` (BC aliases for old FQCN), security
  headers/CSP and trusted proxies. Shared SSRF/IP policy lives in `renesans/network-policy`
  (`Renesans\NetworkPolicy\IpAddressPolicy`, global unicast allowlist) and is used by QUIC
  `FetchUrlPolicy`, OIDC `EndpointAddressPolicy` and `SafeWebhookUrlPolicy`. CORS rejects wildcard
  origins + credentials; WebSocket Hub is fail-closed (`allowAnonymous: false`); webhooks bind
  `webhookId` to the HMAC signature, require replay store/safe PSR-18 client
  (`SafeWebhookHttpClientInterface`/`HttpClient` with pinning, redirects rejected), use
  non-blocking retries (coroutine `delay`/deferred `nextAttemptAt`), retry transient
  `WebhookDnsResolutionException`, and even `allow_private=true` keeps metadata/link-local/special
  ranges blocked with DNS validation; JWT validation pins `alg`/`typ`.
- **Platform** — Application/DI/Config/Console/Logger, `renesans/application-bindings` (all
  ServiceProviders `Renesans\Bindings\<Domain>`, `ConsoleKernel`, commands), events dispatcher,
  mailer (MIME/SMTP/TLS/DKIM), translation/pluralization, feature flags, XChaCha20-Poly1305
  encryption and secrets, OpenAPI 3.1 generation (Swagger UI pinned `5.36.0` + SRI), health/
  readiness/Prometheus/OTel-compatible tracing/access log, WebDAV Class 2, dev supervisor with
  inotify, multi-worker production runtime (`WorkerInterface`, `Renesans\Application\Runtime\*`
  adapters; `maxRestarts=5` default with `null` rejected, `reloadTimeout=30`/`maxReloadAttempts=3`,
  `ServerOptions::allowInfiniteTimeouts=false`, read-buffer limit closes connections and accept
  errors back off). Dependency layer baseline is empty: `application-bindings` is the only integration
  package depending on `application`/`console`, and Redis is optional (`suggest`) in 16 packages.
  Packages are not published separately to Packagist: consume them via the monorepo path repository
  (`packages/*`) or a monorepo git tag (`v0.1.0`); packages with tests declare `phpunit/phpunit` and
  test dependencies in `require-dev`.
  Shared SSRF address policy is provided by `renesans/network-policy` (`IpAddressPolicy`).

## Requirements

- Docker and Docker Compose v2 (`docker compose`) — recommended; `make`;
- or PHP 8.6 CLI NTS with `pcntl`, `posix`, `openssl`, `sodium`, `sqlite3`, `inotify`,
  `mbstring`, `curl`, `zip`, `intl`, `gd` and Composer 2.

## Quickstart

```bash
cp .env.example .env
make up
make composer ARGS="install"

cp skeleton/.env.example skeleton/.env
# set APP_KEY (>=32 chars) in skeleton/.env for 2FA secret encryption (fail-closed without it)
docker compose exec -T php php skeleton/bin/console migrate
docker compose exec -T php php skeleton/bin/console serve
```

Check the API:

```bash
curl -i http://127.0.0.1:8080/health
curl -i http://127.0.0.1:8080/health/live
curl -i http://127.0.0.1:8080/health/ready
```

The skeleton is a working JSON auth API on SQLite: registration/login, email verification, password
reset, 2FA (TOTP), passkeys (WebAuthn), API tokens, sessions, CSRF, rate limiting, security headers
(`CspBuilder::strict()`, `X-Frame-Options`, `nosniff`, HSTS for HTTPS only, removal of
`Server`/`X-Powered-By`) and health endpoints `/health`, `/health/live`, `/health/ready`.

## Documentation

English guides maintain partial parity with the canonical Russian docs (key auth/cache/console/
queue/installation/production pages are updated). Full set: [docs/index.md](docs/index.md).

- English guides: [docs/en/index.md](docs/en/index.md)
  - [Quickstart](docs/en/quickstart.md)
  - [Installation](docs/en/installation.md)
  - [Configuration and environment](docs/en/configuration.md)
  - [HTTP server, routing, middleware](docs/en/http-server.md)
  - [Dependency injection](docs/en/di.md)
  - [Database, ORM, migrations](docs/en/database.md)
  - [Authentication and security](docs/en/auth-security.md)
  - [Cache and Redis](docs/en/cache-redis.md)
  - [Queues and scheduler](docs/en/queue-scheduler.md)
  - [Testing](docs/en/testing.md)
  - [Production deployment](docs/en/production.md)
  - [Console and CLI](docs/en/console.md)
- Generated API reference: [docs/reference/api/index.md](docs/reference/api/index.md)
  (`php scripts/generate-api-reference.php` or `make docs-api`)
- Russian guides: [docs/index.md](docs/index.md); package READMEs: `packages/*/README.md`
- Skeleton details: [skeleton/README.md](skeleton/README.md)

Packages are not published separately to Packagist; use the monorepo path repository
(`packages/*` in root `composer.json`) or a monorepo tag (`v0.1.0`). Every package ships `LICENSE`
(MIT) and a `CHANGELOG.md` linking to the root `CHANGELOG.md`.

## Tests and static analysis

```bash
make test
make test-skeleton
make analyse
make lint
make cs
make docs-api
php scripts/check-package-dependencies.php
php scripts/check-code-hygiene.php
```

`scripts/check-code-hygiene.php` scans `packages/*/src`: empty `catch` requires a justification
comment, `@` suppression requires a comment on the same/previous line, language `eval()` is
forbidden outside the explicit allowlist (`packages/orm/src/Internal/ProxyGenerator.php`), and
`unserialize()` must limit `allowed_classes` (never `allowed_classes => true`). Temporary
allowlists for `catch`/`@` are gone. It runs in the CI `static-analysis` job.

`renesans/testing` no longer requires PHPUnit at runtime; PHPUnit helpers live in
`renesans/testing-phpunit` (`Renesans\Testing\PhpUnit\*`, BC aliases preserved). Integration
tests use `Renesans\Testing\ServiceAvailability` with `RENESANS_TEST_REQUIRE_SERVICES=1`
(CI), `RENESANS_TEST_SKIP_SERVICES`, `RENESANS_REQUIRE_EXTENSIONS=1`, `CI=true`. For isolated
coroutine/HTTP scenarios use `new EventLoop()` with `Loop::scoped($loop, fn () => ...)` (inside a
coroutine `Loop::get()` returns its own loop); keep `Loop::set()`/`reset()` for the process
fallback. CI runs
`composer validate --strict`, `deps:check` (including test imports/`require-dev`),
`composer audit --locked` (root/benchmarks/skeleton), `php -l`, PHPUnit + PCOV and
`scripts/check-coverage.php --min-total=80 --min-critical=70 --min-branch=40 --min-file-line=1 --min-class-line=1` (critical packages:
http-core, http-server, http2, quic, jwt, auth, security, oauth2-server, oidc, webauthn,
two-factor, redis, database/database-*, websocket, webhooks, application-bindings, auth-audit,
auth-storage/auth-storage-*, testing-phpunit), skeleton tests, PHPStan level 8 without baseline
over all `phpstan.neon` paths (`src`, `packages` including `packages/*/tests`, `skeleton/src`, root
`tests`, `benchmarks/src`), code-hygiene check, API drift check, PHP-CS-Fixer whole-project
dry-run, MkDocs `build --strict` with link validation, `security` job (composer audit, CodeQL,
gitleaks, Trivy) and `thresholds-check`. Benchmarks: `run-packages.php
--only=...` writes partial `packages-<only>-latest.json` without overwriting the full report;
`run-micro.php --self-test` checks even/odd median; QUIC quick uses 3 rounds vs 5 full;
`quick_min_ops_per_sec` exists for `latest.json`/`servers-latest.json`; OpenSwoole may be skipped;
JIT parity uses `opcache.jit=tracing` + 128M buffer. Hot-path optimizations include bounded HPACK
Huffman cache/native table, dynamic router index, CORS preflight cache, CSP parse cache, session
clock reuse, non-seekable upload buffering and lower `TimerQueue` allocations.

See [docs/en/testing.md](docs/en/testing.md) and CI workflow `.github/workflows/ci.yml`.

## Important defaults

- **JWT:** validation requires `exp` by default (`requireExpiration: true`); `alg` and `typ` are
  pinned by `JwtOptions` (`typ: null` disables the `typ` check explicitly); `none`/algorithm
  mismatch are rejected.
- **OAuth2 PKCE:** public clients must use PKCE; only `S256` is allowed by default, `plain`
  requires explicit `allowPlainPkce: true`; refresh rotation is atomic via
  `RefreshTokenStoreInterface::consumeByHash()`; introspection is deny-by-default (explicit
  `introspectionClients` allowlist, otherwise `403`); `DatabaseTokenStore` requires encryption
  callbacks (AEAD v2, fail-closed; plaintext only with explicit `allowPlaintext: true`).
- **Fail-closed stores:** the rate-limit provider forbids an implicit `memory` store in production
  (`rate_limit.allow_implicit_memory: true` is an explicit opt-in, or configure a shared store);
  `TwoFactorManager::create()` without an explicit `TimeStepStoreInterface` throws
  `InsecureTimeStepStoreException` (`allowInMemoryReplayProtection: true` is tests/single-process
  only); SMTP `AUTH` without TLS is rejected unless `allowInsecureAuth: true`.
- **OIDC:** HTTPS-only issuer/endpoints; `http://` only for loopback with explicit
  `allowInsecureHttp: true` (dev); endpoint hosts must match the issuer host or be listed in
  `allowedEndpointHosts`; the HTTP transport disables redirects, pins resolved addresses to global
  unicast (loopback only with `allowInsecureHttp`), rejects arbitrary PSR-18 clients unless they
  implement both `NonRedirectingHttpClientInterface` and `AddressFilteringHttpClientInterface`
  (`withAddressFilter()` applies `EndpointAddressPolicy`), rejects all `3xx` responses, and
  revalidates cached/injected metadata under the caller's current policy (poisoned entries are
  deleted; `PolicyAwareDiscoveryCacheInterface::getForPolicy()` is used by `DiscoveryClient`);
  re-wrapping an existing transport never widens the policy; unknown-`kid` JWKS refresh is
  throttled by `refreshCooldownSeconds=30` against kid-storms.
- **Skeleton:** `SecurityHeadersMiddleware` is enabled and `/health`, `/health/live`,
  `/health/ready` are wired; `APP_KEY` (>=32 chars) is required for 2FA encryption; production
  defaults to `MAIL_MAILER=smtp` (never `log` for production); the runtime default is
  `maxRestarts=5`, rolling reload bounds `reloadTimeout=30`/`maxReloadAttempts=3`.
- **Namespaces/BC:** ServiceProviders, `ConsoleKernel`, commands and `about`/`route:list`/`make:*`
  moved to `renesans/application-bindings` (`Renesans\Bindings\...`); old ServiceProvider FQCNs
  remain BC aliases via `autoload.files` when `application-bindings` is installed (commands and
  `ConsoleKernel` have no aliases), and `Renesans\Security\ClientIpRateLimitKeyResolver` remains a
  BC alias of the `Renesans\RateLimit` class; Runtime adapters are
  `Renesans\Application\Runtime\*`; old auth SQL stores work as BC aliases when the matching
  `auth-storage-*` adapter is installed; old `Passkey*` names are BC aliases for
  `Renesans\Auth\Passkeys\*`. `Renesans\Auth\Gate` is a BC alias of `Renesans\Auth\Rbac\Gate` and
  old `Renesans\Auth\{UserInterface,AuthException,AuthorizationException}` are BC aliases of
  `Renesans\Auth\Contracts\*` (auth-contracts/auth-rbac are pulled transitively by
  `renesans/auth`). For existing SQL databases run idempotent `AuthSchema::upgrade($connection)`
  (creates missing `auth_remember_token_consumed`, `dpop_jkt`/`jwks`/`require_pushed_authorization_requests`/
  `email`/`validator_hash` columns and unique indexes; duplicate `user_id` rows are preserved with a
  warning unless `deduplicateUniqueIndexes: true`) and `QueueSchema::upgrade()`/`create()` (`metadata`
  column/indexes). Breaking defaults: `Cookie::$secure=true`/`CookieSigner` v2,
  `ApiTokenOptions::$defaultTtl=30 days`, `ClientIpResolver::HEADER_STRICT`,
  `ResponseCacheOptions::$requireExplicitCacheability=true`, `StaticFileHandlerOptions::$nosniff=true`,
  `HttpServerOptions::$maxMultipartFieldBytes=1 MiB`, `OpenApiValidationOptions::$allowUndocumentedRoutes=false`,
  `HandlerRegistry` class instantiation off, `RedisStore` namespace/`cache.prefix=renesans:cache:`,
  `Key::derive()` HKDF salt (see `packages/encryption/README.md` migration).
- **Version:** current line `0.1.0`, MIT license.

## License

Renesans is open-source software licensed under the [MIT License](LICENSE).
