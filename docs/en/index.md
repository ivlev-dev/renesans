# Renesans — English Documentation

Renesans is an asynchronous backend framework for **PHP 8.6**, distributed as a monorepo of
Composer packages `renesans/*`. It includes a native event loop on PHP 8.6's polling API,
Fiber coroutines, its own TCP/TLS transport, HTTP/1.1 and HTTP/2 servers and client, WebSocket,
coroutine drivers for PostgreSQL/MySQL/SQLite/MongoDB/Redis, an ORM with migrations, a full auth
stack (sessions, JWT, API tokens, OAuth2/OIDC, WebAuthn/passkeys, 2FA, rate limiting), WebDAV,
an OpenAPI 3.1 generator, observability, a dev supervisor and a production process manager.

## Project properties

- **License:** [MIT](https://github.com/ivlev-dev/renesans/blob/main/LICENSE).
- **Architecture:** **API-only** — there is no template engine.
- **Runtime:** only the built-in [`renesans/runtime`](https://github.com/ivlev-dev/renesans/blob/main/packages/runtime/README.md) is supported
  for production deployment; PHP-FPM/RoadRunner adapters are intentionally not provided.
- **Versioning:** [Semantic Versioning](https://semver.org/); current package line is `0.1.0`
  (released 2026-12-31), post-release changes are in `[Unreleased]` (see [CHANGELOG.md](https://github.com/ivlev-dev/renesans/blob/main/CHANGELOG.md)). Package
  manifests omit `version`; versions are resolved by Composer. There are **76 packages** including
  `renesans/application-bindings`, `auth-contracts`, `auth-rbac`, `auth-audit`, `auth-passkeys`,
  `auth-storage-*` adapters, `http-core`/`http-server`, `testing-phpunit` and `network-policy`
  (shared SSRF `IpAddressPolicy`).
- **Requirements:** PHP 8.6 CLI NTS with `openssl`, `sodium`, `sqlite3`, `inotify` and other
  extensions listed in [`docker/php/Dockerfile`](https://github.com/ivlev-dev/renesans/blob/main/docker/php/Dockerfile); Docker and Docker
  Compose v2 for the bundled development environment. `pcntl` is optional (`suggest`) for
  `application`/`console`/`event-loop` (signal handlers/`onSignal()` need it; `Runtime`,
  `queue:work`, `schedule:work` require it for graceful signals).

## English guides

- [Quickstart](quickstart.md)
- [Installation](installation.md)
- [Configuration and environment](configuration.md)
- [HTTP server, routing and middleware](http-server.md)
- [Dependency injection](di.md)
- [Database, ORM and migrations](database.md)
- [Authentication and security](auth-security.md)
- [Cache and Redis](cache-redis.md)
- [Queues and scheduler](queue-scheduler.md)
- [Testing and static analysis](testing.md)
- [Production deployment](production.md)
- [Console and CLI](console.md)

## More documentation

English pages maintain **partial parity** with the canonical Russian documentation (the key
auth/cache/console/queue/installation/production guides are updated; new package tables, API
reference and detailed architecture live in the Russian set):

- [Russian documentation index](../index.md)
- [Packages reference (namespace and purpose)](../reference/packages.md)
- [Generated API reference](../reference/api/index.md) — public classes, interfaces, enums, traits,
  methods, properties, constants and PHPDoc summaries extracted from `packages/*/src`
- [Skeleton application](https://github.com/ivlev-dev/renesans/blob/main/skeleton/README.md) — working JSON auth API example with SQLite,
  ORM, migrations, security headers, `/health`, `/health/live`, `/health/ready`
- Package READMEs in [`packages/*/README.md`](https://github.com/ivlev-dev/renesans/tree/main/packages) (Russian)
