# Production deployment

Renesans is **API-only** (no template engine), licensed under **MIT**, and supports production
deployment only through its own [`renesans/runtime`](https://github.com/ivlev-dev/renesans/blob/main/packages/runtime/README.md) process
manager — there are no PHP-FPM/RoadRunner adapters. Versioning follows Semantic Versioning; current
line is `0.1.0` (see [CHANGELOG.md](https://github.com/ivlev-dev/renesans/blob/main/CHANGELOG.md)).

## Build and release

1. Pin dependencies (`composer.lock`) and build an image from `docker/php/Dockerfile` (PHP 8.6 CLI
   NTS + extensions) or your own production image.
2. Disable dev mode: do not run `serve`/inotify; start the entry point directly or under
   `Runtime`.
3. Provide configuration via environment variables/container env; never commit secrets. `Application`
   loads `.env` without overriding existing process environment variables, then `config/*.php`.
4. Ensure writable directories for logs/cache/sessions where file stores are used; for multi-worker
   or multi-container deployments use Redis/SQL for sessions, auth tokens, rate limits, queues,
   scheduler locks and cache.
5. Run migrations as a release step (`php bin/console migrate --dry-run`, then `migrate`).
6. After start check `/health/live`, `/health/ready` and metrics; on failure roll back the image and
   migrations if needed (`migrate:rollback`).

## Multi-worker HTTP server (`Runtime`)

`Runtime` is a `pcntl`/`posix` master process: forks workers, waits for readiness via IPC, restarts
crashed workers with exponential backoff, monitors RSS and supports rolling reload. Each worker
creates its own server with `ServerOptions(reusePort: true)` so Linux distributes incoming
connections via `SO_REUSEPORT` (works for HTTP, WebSocket, TCP). Workers receive
`RENESANS_WORKER_ID` and `RENESANS_WORKER_GENERATION`.

`RuntimeOptions`: `workers`, `gracefulTimeout`, `maxRestarts` (default `5`; `null` is rejected),
`restartBackoff`, `maxRestartBackoff`, `restartResetSeconds`, `memoryLimitMb`,
`memoryCheckInterval`, `startupTimeout`, `reloadTimeout` (default `30.0`), `maxReloadAttempts`
(default `3`). A worker factory
must return `Renesans\Runtime\WorkerInterface`; adapters
`Renesans\Application\Runtime\HttpServerWorker`/`TcpServerWorker` live in
`renesans/application` (`renesans/runtime` has no HTTP/TCP dependency). If a factory returns a
server, pass a callable `$workerAdapter` as the 4th `Runtime` constructor argument; alternatively
pass a command/argv. `Runtime` requires `pcntl`/`posix`; `Application`/`HttpKernel` work without
`ext-pcntl` (no signal handlers).

| Signal | Action |
|---|---|
| `SIGTERM`, `SIGINT` | Graceful stop of all workers, wait up to `gracefulTimeout`, then `SIGKILL`; exit code `0` |
| `SIGHUP` | Rolling reload: new workers start and receive traffic, old ones drain |
| `SIGUSR1` | Reload TLS certificates in place without restarting workers |

A repeated `SIGHUP` during reload is queued; a repeated stop signal forces immediate stop. Rolling
reload is bounded by `reloadTimeout` and `maxReloadAttempts`: on deadline/attempt exhaustion it
aborts with an error log while old workers keep serving slots where the new generation failed; if a
new worker cannot bind the port held by an old one, the old worker is stopped gracefully so the slot
is freed and the start is retried. Worker
crash: backoff `restartBackoff * 2^n` capped by `maxRestartBackoff`; after `maxRestarts` the master
stops others and exits with code `1`. If a worker ran longer than `restartResetSeconds`, its restart
counter resets. Exceeding `memoryLimitMb` (RSS from `/proc/<pid>/status`) triggers a graceful worker
restart without penalty backoff. A worker stuck at startup is killed after `startupTimeout`.
`ServerOptions::allowInfiniteTimeouts` defaults to `false` (disabling all read/write/idle timeouts
requires an explicit opt-in); exceeding the read-buffer limit closes the connection, and accept
errors such as `EMFILE`/`ENFILE` use exponential backoff with metrics (`TcpServer` accept counters and
`setAcceptErrorHandler()`).

## TLS reload and graceful shutdown

`TlsOptions` (`localCert`, `localKey`, `passphrase`, `alpnProtocols` `['h2', 'http/1.1']`,
`verifyPeer`, `ciphers`, `handshakeTimeout`). `HttpServer::reloadTlsCertificates()`/`reload()`
re-reads certificates and updates the SSL context without breaking connections. `HttpKernel`
reloads on `SIGHUP`/`SIGUSR1` and honours `http.shutdown_timeout` (default `5.0`). On invalid
certificate files `ServerException` is thrown and the old context stays active.

`HttpKernel::run()` subscribes to `SIGTERM`/`SIGINT`, stops the server with timeout, cancels signal
watchers and calls `Application::shutdown()` in `finally` (reverse shutdown callbacks, disposing
connection pools, Redis clients, log handlers).

## Observability

```php
use Renesans\Observability\AccessLog\AccessLogMiddleware;
use Renesans\Observability\AccessLog\AccessLogOptions;
use Renesans\Observability\Health\HealthRegistry;
use Renesans\Observability\Health\LivenessHandler;
use Renesans\Observability\Health\ReadinessHandler;
use Renesans\Observability\Metrics\MetricsHandler;
use Renesans\Observability\Metrics\MetricsMiddleware;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Tracing\TraceContextPropagator;
use Renesans\Observability\Tracing\TracingMiddleware;
use Renesans\Observability\Tracing\TracerProvider;

$health = new HealthRegistry();
$health->register($databaseHealthCheck);
$metrics = new MetricsRegistry();
$tracer = (new TracerProvider())->getTracer('my-service', '1.0.0');

$router->get('/health/live', new LivenessHandler());
$router->get('/health/ready', new ReadinessHandler($health));
$router->get('/metrics', new MetricsHandler($metrics));

$server->use(new TracingMiddleware($tracer, new TraceContextPropagator()));
$server->use(new AccessLogMiddleware($logger, new AccessLogOptions(trustedProxies: ['10.0.0.0/8'])));
$server->use(new MetricsMiddleware($metrics));
```

Recommended middleware order outside-in: `Tracing → AccessLog → Metrics → SecurityHeaders/Auth/
RateLimit → Router`. Health endpoints (`/health/live`, `/health/ready`, `/metrics`) are excluded from
metrics/access log by default. `ReadinessHandler` returns `503` on `fail` (`200` for `ok`/`degraded`)
and hides check details unless `includeMessages`/`includeDetails` are enabled. `MetricsMiddleware`
records `http_requests_total{method,route,status}` and `http_request_duration_seconds`; validate
Prometheus scraping and OTLP/HTTP export (`POST <endpoint>/v1/traces`) in staging. In `skeleton`,
`GET /health` checks DB + storage, `/health/live` is liveness, `/health/ready` is readiness.

## Mail, files, queues and scheduler

- Mailer: `SmtpTransport` with `SmtpEncryption::StartTls`/`Tls`, AUTH, certificate verification
  (`verifyPeer`/`verifyPeerName`/`caFile`), optional `DkimSigner` (RSA). SMTP `AUTH` over an
  unencrypted connection is rejected by default (`SmtpException` at stage `AUTH`);
  `allowInsecureAuth: true` is an explicit dev opt-in only. No automatic retry — use
  queues or an app-level handler. Never use `LogTransport` in production (it can log email tokens
  when `includeBody` is enabled; body is off by default). Skeleton defaults to `MAIL_MAILER=smtp` in
  production and `memory` otherwise.
- Background tasks: queue `Worker` renews the lease/visibility timeout of long-running jobs via
  `QueueLeaseRenewalInterface` and `Scheduler` bounds task execution with `taskTimeoutSeconds=300`
  (a hung task fails without freezing daemon ticks); use Redis/SQL stores for multi-worker queues,
  rate limits, scheduler locks, sessions/auth tokens.
- Remote stores use verified TLS by default: PostgreSQL/MySQL `verify-full` for remote hosts
  (`disable` only for loopback/Unix; explicit `sslmode=disable`/`allowInsecure=true` is a dev
  opt-out), Redis/MongoDB TLS enabled for remote hosts (`tls: false` dev opt-out). Qdrant/
  Manticore/S3 require HTTPS by default (`allowInsecureHttp: true` is explicit dev opt-in).
- Caches/secrets: `ConfigCache`/`ReflectionCache`/OpenAPI cache use `0700`/`0600`; `ConfigCache`
  stores JSON (`format: 2`), is never included/executed as PHP, rejects symlinks/foreign owners/
  broad permissions, ignores legacy PHP caches (rebuild with `config:cache`) and invalidates on
  `.env` changes; owner verification requires `ext-posix` (without it the cache fails closed;
  the unsafe `allowInsecureMissingPosixFallback(true)` opt-in is non-POSIX/development only).
  Reflection never executes cache as PHP; `LineFormatter` escapes CR/LF/control
  characters. `APP_KEY` (>=32 chars) is required for 2FA TOTP secret encryption.
- Files: `LocalFilesystem` (atomic writes, symlink/root protection, signed URLs via `UrlSigner`) and
  `S3Filesystem` (S3/MinIO, SigV4, presigned GET up to 7 days, `UploadManager` limits/types/name
  sanitization). Issue `temporaryUrl()` for private buckets.
- Encryption/secrets: `Encrypter` (XChaCha20-Poly1305 AEAD, AAD), `KeyRing` rotation/re-encryption,
  `EnvSecrets`/`JsonFileSecrets`/`CompositeSecrets`/`CachedSecrets`; never commit keys, keep old keys
  until data is re-encrypted.
- Background work: `queue:work` and `schedule:work` under systemd/supervisor with
  `Restart=always`, `KillSignal=SIGTERM`; use Redis/SQL stores for multi-worker queues, rate limits,
  scheduler locks, sessions/auth tokens. Queue tables via `QueueSchema`, auth tables via
  `AuthSchema` migrations.

## Security checklist

- `APP_ENV=production`, `APP_DEBUG=false`; secure cookie attributes (`Secure`, `HttpOnly`,
  `SameSite=Lax`; `Cookie::$secure` defaults to `true`, `partitioned` requires `secure`),
  rotate session/CSRF token after login/2FA/passkey (`SessionGuard::login()`/`logout()` do this
  automatically; clients need the new token).
- Passwords Argon2id (defaults; don't lower cost in production); 2FA/passkeys for sensitive
  accounts; API tokens hashed at rest and revocable.
- JWT: asymmetric algorithms/`KeySet` where possible, short TTL; **`exp` is mandatory by default**
  in validation (`requireExpiration: true`), **`alg`/`typ` are pinned by `JwtOptions`**, do not
  disable checks; configure revocation if needed.
- OAuth2: confidential clients for server-side apps; PKCE mandatory for public clients, **`S256` is
  the default and `plain` is rejected unless `allowPlainPkce: true`**; rotate refresh tokens
  atomically via `RefreshTokenStoreInterface::consumeByHash()` with reuse detection; set an explicit
  `introspectionClients` allowlist (introspection is deny-by-default, otherwise `403`);
  `DatabaseTokenStore` requires encryption callbacks (v2, fail-closed without them); use Redis/SQL stores in production
  (`auth-storage-*` adapters). OIDC requires
  HTTPS for issuer/endpoints, `allowedEndpointHosts` for non-issuer hosts, and a non-redirecting/
  IP-pinning HTTP client (no `allowUnsafeRedirectingClient` in production) implementing both
  `NonRedirectingHttpClientInterface` and `AddressFilteringHttpClientInterface`, with
  policy-aware discovery cache (`PolicyAwareDiscoveryCacheInterface`) and JWKS refresh cooldown
  (`refreshCooldownSeconds=30` against kid-storms).
- 2FA/passkeys: `APP_KEY` >=32 chars for TOTP secret encryption at rest and as recovery-code pepper
  (fail-closed without it; run `AuthSchema::upgrade($connection)` for existing databases; old base64
  TOTP secrets require re-enrollment or one-time migration; recovery codes use HMAC `r1$`, legacy
  Argon2 hashes remain verifiable; verification/enrollment throttles throw `TooManyAttemptsException`;
  configure a shared `ThrottleStoreInterface` for multi-worker). `TwoFactorManager::create()` requires an explicit shared `TimeStepStoreInterface`
  (otherwise `InsecureTimeStepStoreException`; `allowInMemoryReplayProtection: true` is tests/
  single-process only); use `RedisTimeStepStore`/`DatabaseTimeStepStore` in production. WebSocket
  Hub stays fail-closed (`allowAnonymous: false`); CORS never combines
  wildcard origins with credentials; webhooks use `webhookId`-bound signatures, replay store,
  `SafeWebhookUrlPolicy` (shared `NetworkPolicy\IpAddressPolicy`; even `allow_private=true` blocks
  metadata/link-local/special ranges, DNS is still checked) + IP pinning, non-blocking retries and
  a safe non-redirecting PSR-18 client.
- QUIC: TLS client verifies certificates by default (system CAs, mandatory `serverName`, opt-out
  only via `insecure: true`); `QuicServer` defaults (Retry, rate-limit, connection limits,
  `maxIdleTimeout=30s`), incoming stream limits, idle timeout/PTO enforcement, coalesced datagrams,
  SAN-only certificate validation with HTTPS-only revocation fetcher; multi-worker 0-RTT requires
  `ServerTicketStore::forMultiWorker()`/`requireSharedReplayCache: true` (in-memory only for a
  single worker).
- Rate limiting on login/API via `RedisRateLimitStore` or `DatabaseRateLimitStore`
  (`renesans/auth-storage-rate-limit`); implicit `memory` store is forbidden in production
  (fail-closed; set a shared store or explicit `rate_limit.allow_implicit_memory`); configure
  `trustedProxies` explicitly for rate limit, access log and security headers;
  `ClientIpRateLimitKeyResolver` lives in `Renesans\RateLimit` (old
  `Renesans\Security\ClientIpRateLimitKeyResolver` is a BC alias).
- `SecurityHeadersMiddleware` with strict CSP/nonce, HSTS for HTTPS (not HTTP unless intentional),
  `TrustedProxies`/`ClientIpResolver`; CSRF protection on all state-changing requests.
- TLS terminated at proxy/edge with HSTS; `reloadTlsCertificates()`/`SIGUSR1` for in-place reload.
- Secrets from env/secret store, not repository; logs redact tokens/passwords (`Logger` masks known
  secret keys); monitor `/health/ready`, Prometheus metrics, traces and error logs.
- CI: tests with coverage gate (`scripts/check-coverage.php --min-total=80 --min-critical=70 --min-branch=40 --min-file-line=1 --min-class-line=1`),
  PHPStan level 8 over all paths including `packages/*/tests`, code-hygiene check
  (`scripts/check-code-hygiene.php`), whole-project
  PHP-CS-Fixer, API-drift check, MkDocs strict and benchmark thresholds
  (`check-thresholds.php --quick`; HTTP client quick run uses `--h2c`).
- 2FA secrets: `APP_KEY` >=32 chars; existing databases run `AuthSchema::upgrade($connection)`
  (creates `auth_remember_token_consumed` and new columns/indexes); `QueueSchema::upgrade()` for
  existing queue tables (`metadata`); `SwaggerUiHandler` pinned `swagger-ui-dist@5.36.0` with SRI.

## Limitations

- Only `renesans/runtime` is supported for production process management; no FPM/RoadRunner/OpenSwoole
  adapters.
- `Runtime` uses `SO_REUSEPORT`; workers share no in-memory state — move sessions/auth/rate
  limits/cache/queues to Redis/SQL.
- File sessions/cache are node-local; multi-node requires Redis/SQL stores.
- No built-in TLS certificate provisioning (ACME) or HTTP→HTTPS redirector.
- OTLP exporter is HTTP JSON only (no gRPC) and tracing is minimal (no auto-instrumentation).
- `minConnections` for pools is not prewarmed; monitor pool timeouts (`PoolTimeoutException`).
- Rollback of migrations is manual and should be tested before release; data migrations need their
  own backup/restore strategy.

See also: [Russian production guide](../guides/production.md), [Observability](../guides/observability-logging.md),
[Queue/scheduler](queue-scheduler.md), [API reference](../reference/api/index.md).
