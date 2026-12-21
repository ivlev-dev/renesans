# Renesans

[Renesans](https://github.com/renesans/framework) is an asynchronous backend framework for
**PHP 8.6**, distributed as a monorepo of Composer packages `renesans/*`.

- **License:** [MIT](LICENSE)
- **Architecture:** **API-only** — no template engine
- **Production runtime:** only the built-in [`renesans/runtime`](packages/runtime/README.md) — no
  PHP-FPM/RoadRunner adapters
- **Versioning:** Semantic Versioning; current package line `0.1.0` ([CHANGELOG.md](CHANGELOG.md))

Russian documentation: [README.md](README.md) · [docs/index.md](docs/index.md).

## Key features

- **Event loop & coroutines** — native PHP 8.6 Polling API (`Io\Poll\*`), Fiber coroutines
  (`async`/`await`, `Channel`, `Mutex`, `Semaphore`, `TaskGroup`, cancellation).
- **HTTP/1.1 & HTTP/2** — own TCP/TLS transport, keep-alive, pipelining, chunked/streaming bodies,
  PSR-15 middleware, `Router`, static files with precompressed sidecars, gzip/deflate/zstd/brotli,
  response cache, TLS/ALPN, h2c, server push; PSR-18 HTTP client; WebSocket RFC 6455.
- **Data** — connection pool, own PostgreSQL/MySQL/SQLite wire drivers (no PDO), MongoDB/ODM,
  RESP3 Redis client, PSR-6/PSR-16 cache, DataMapper ORM, migrations, queues
  (`InMemory`/`Redis`/`Database`) with workers/dead-letter, cron scheduler with distributed locks,
  local and S3/MinIO storage with SigV4 and signed URLs.
- **Auth & security** — Argon2id passwords, sessions/cookies/CSRF, session/JWT/API guards,
  Gate/policies, remember-me, password reset/email verification, OAuth2 server/client (PAR, device
  grant, DPoP, JAR/JARM), OIDC RP/provider, WebAuthn/passkeys, TOTP/HOTP 2FA, rate limiting,
  Redis/SQL auth stores, security headers/CSP and trusted proxies.
- **Platform** — Application/DI/Config/Console/Logger, events dispatcher, mailer
  (MIME/SMTP/TLS/DKIM), translation/pluralization, feature flags, XChaCha20-Poly1305 encryption and
  secrets, OpenAPI 3.1 generation, health/readiness/Prometheus/OTel-compatible tracing/access log,
  WebDAV Class 2, dev supervisor with inotify, multi-worker production runtime.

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

## Tests and static analysis

```bash
make test
make test-skeleton
make analyse
make lint
make cs
php scripts/generate-api-reference.php
```

See [docs/en/testing.md](docs/en/testing.md) and CI workflow `.github/workflows/ci.yml`.

## Important defaults

- **JWT:** validation requires `exp` by default (`requireExpiration: true`); tokens without `exp`
  are rejected unless explicitly relaxed with `requireExpiration: false`.
- **OAuth2 PKCE:** public clients must use PKCE; only `S256` is allowed by default, `plain` requires
  explicit `allowPlainPkce: true`.
- **Skeleton:** `SecurityHeadersMiddleware` is enabled and `/health`, `/health/live`,
  `/health/ready` are wired; production defaults to `MAIL_MAILER=smtp` (never `log` for production).
- **Version:** current line `0.1.0`, MIT license.

## License

Renesans is open-source software licensed under the [MIT License](LICENSE).
