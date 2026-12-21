# Production deployment

Renesans is **API-only** (no template engine), licensed under **MIT**, and supports production
deployment only through its own [`renesans/runtime`](../../packages/runtime/README.md) process
manager — there are no PHP-FPM/RoadRunner adapters. Versioning follows Semantic Versioning; current
line is `0.1.0` (see [CHANGELOG.md](../../CHANGELOG.md)).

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

`RuntimeOptions`: `workers`, `gracefulTimeout`, `maxRestarts`, `restartBackoff`,
`maxRestartBackoff`, `memoryLimitMb`, `memoryCheckInterval`, `startupTimeout`. A worker can be a
factory returning `HttpServerWorker`/`TcpServerWorker` or a command/argv.

| Signal | Action |
|---|---|
| `SIGTERM`, `SIGINT` | Graceful stop of all workers, wait up to `gracefulTimeout`, then `SIGKILL`; exit code `0` |
| `SIGHUP` | Rolling reload: new workers start and receive traffic, old ones drain |
| `SIGUSR1` | Reload TLS certificates in place without restarting workers |

A repeated `SIGHUP` during reload is queued; a repeated stop signal forces immediate stop. Worker
crash: backoff `restartBackoff * 2^n` capped by `maxRestartBackoff`; after `maxRestarts` the master
stops others and exits with code `1`. If a worker ran longer than `restartResetSeconds`, its restart
counter resets. Exceeding `memoryLimitMb` (RSS from `/proc/<pid>/status`) triggers a graceful worker
restart without penalty backoff. A worker stuck at startup is killed after `startupTimeout`.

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
  (`verifyPeer`/`verifyPeerName`/`caFile`), optional `DkimSigner` (RSA). No automatic retry — use
  queues or an app-level handler. Never use `LogTransport` in production (it can log email tokens
  when `includeBody` is enabled; body is off by default). Skeleton defaults to `MAIL_MAILER=smtp` in
  production and `memory` otherwise.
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
  `SameSite=Lax`), rotate session/CSRF token after login/2FA/passkey.
- Passwords Argon2id (defaults; don't lower cost in production); 2FA/passkeys for sensitive
  accounts; API tokens hashed at rest and revocable.
- JWT: asymmetric algorithms/`KeySet` where possible, short TTL; **`exp` is mandatory by default**
  in validation (`requireExpiration: true`), do not disable it; configure revocation if needed.
- OAuth2: confidential clients for server-side apps; PKCE mandatory for public clients, **`S256` is
  the default and `plain` is rejected unless `allowPlainPkce: true`**; rotate refresh tokens with
  reuse detection; use Redis/SQL stores in production.
- Rate limiting on login/API via `RedisRateLimitStore` or `DatabaseRateLimitStore`; configure
  `trustedProxies` explicitly for rate limit, access log and security headers.
- `SecurityHeadersMiddleware` with strict CSP/nonce, HSTS for HTTPS (not HTTP unless intentional),
  `TrustedProxies`/`ClientIpResolver`; CSRF protection on all state-changing requests.
- TLS terminated at proxy/edge with HSTS; `reloadTlsCertificates()`/`SIGUSR1` for in-place reload.
- Secrets from env/secret store, not repository; logs redact tokens/passwords (`Logger` masks known
  secret keys); monitor `/health/ready`, Prometheus metrics, traces and error logs.
- CI: tests, static analysis, style, benchmark thresholds (`check-thresholds.php --quick`).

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
