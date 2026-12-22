# Справочник по бенчмаркам

Подробная методика — в [`benchmarks/README.md`](../../benchmarks/README.md), пороги и их обновление —
в [`benchmarks/THRESHOLDS.md`](../../benchmarks/THRESHOLDS.md).

## Группы и отчёты

| Отчёт в `benchmarks/results/` | Что измеряется |
|-------------------------------|----------------|
| `latest.json` | Микробенчмарки event loop и корутин: `timer`, `timer_cancel`, `defer`, `coroutine`, `tcp_echo`, `pingpong` (Renesans, Revolt, Workerman, OpenSwoole) |
| `servers-latest.json` | Серверы: `http_basic`, `http_framework`, `ws_echo_openswoole`, `ws_echo_renesans`, `tcp_raw` (Renesans, OpenSwoole, Workerman, Amp, ReactPHP, RoadRunner, FrankenPHP) |
| `http-client-latest.json` | `http_client_sequential`, `http_client_blocking`, `http_client_concurrent`, `http_client_h2c_sequential`, `http_client_h2c_concurrent` |
| `http2-latest.json` | `http2_sequential`, `http2_concurrent`, `http2_multiplex`, `http2_push` (h2c) |
| `http-features-latest.json` | `compression_identity/gzip/zstd/brotli`, `cache_miss`, `cache_hit` |
| `packages-latest.json` | Группы (`benchmarks/bin/packages/*.php`): `core`, `database`, `orm`, `mongodb`, `redis_cache`, `search`, `validation_serializer`, `webdav`, `auth`, `auth_production`, `auth_storage`, `csrf`, `oauth2`, `oauth2_redis`, `oauth2_advanced`, `webauthn`, `webauthn_redis`, `two_factor`, `two_factor_redis`, `rate_limit`, `dev_server`, `event_loop`, `runtime_dev_server`, `observability`, `security`, `events`, `scheduler`, `queue`, `filesystem`, `encryption`, `translation`, `features`, `mailer`, `openapi`, `testing`, `quic` |
| `packages-<only>-latest.json` | Частичный отчёт `run-packages.php --only=...` (`config.partial=true`, `config.only`); не затирает `packages-latest.json` |

Частичный запуск дополнительно сохраняет `packages-<only>-run-<timestamp>.json`; полный —
`packages-run-<timestamp>.json`. В отчётах бывают секции `skipped`, `warnings`, `failures`,
`leftover_servers`, `environment` (`php_flags`, `memory_limit`, `opcache_enable_cli`,
`opcache_jit`, `opcache_jit_buffer_size`, `load_average`); недоступный рантайм/сервис помечается
`skipped` с причиной. `run-micro.php` пишет per-case `peak_mb`, `baseline_mb` и `peak_delta_mb`
(пик сбрасывается через `memory_reset_peak_usage()` перед измерительным блоком), медиана при
чётном числе раундов — среднее двух центральных значений (`--self-test`).

## Запуск

```bash
make bench-build
make bench-deps
make bench-quick
make bench-servers-quick
make bench-http-client-quick
make bench-http2-quick
make bench-http-features-quick
make bench-packages-quick
```

Напрямую в benchmark-контейнере (рабочая директория `/app/benchmarks`):

```bash
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-all.php --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-packages.php --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-packages.php --only=database,orm --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-http2.php --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-http-features.php --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-http-client.php --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-servers.php --quick
```

`bin/run-packages.php` требует поднятый основной стек (`make up`) для групп с БД/Redis/поиском.
`bin/run-all.php` поддерживает `--runtimes=...`, `--duration`, `--connections`, `--warmup`,
`--skip-wrk`, `--skip-pingpong`, `--timeout`.

Профиль PHP как в Docker (`opcache.enable_cli=1`, `opcache.jit=tracing`,
`opcache.jit_buffer_size=128M`, `memory_limit=-1`) применяется раннерами к дочерним
benchmark-процессам через `Renesans\Benchmarks\PhpCommand`; переопределение —
`BENCH_PHP_FLAGS`. Прямой `run-micro.php` и in-process HTTP-раннеры (`run-http-client.php`,
`run-http2.php`, `run-http-features.php`) нужно запускать с флагами профиля самим. Пороги
сняты/проверены на профиле `tracing`/128M.

## Пороговые проверки

```bash
php benchmarks/bin/check-thresholds.php
php benchmarks/bin/check-thresholds.php --quick
php benchmarks/bin/check-thresholds.php --file=packages-latest.json,http2-latest.json
php benchmarks/bin/check-thresholds.php --file=benchmarks/results/packages-quic-latest.json --quick
php benchmarks/bin/check-thresholds.php --self-test
php benchmarks/bin/check-thresholds.php --report-dir=benchmarks/results --thresholds=benchmarks/thresholds.json
php benchmarks/bin/check-thresholds.php --json
docker compose exec -T php php benchmarks/bin/check-thresholds.php
```

Частичный отчёт `packages-<only>-latest.json` при явной передаче через `--file` проверяется по
порогам `packages-latest.json`, но только для групп из `config.only`; остальные группы не
считаются отсутствующими. `--self-test` прогоняет встроенные сценарии (partial, quick,
`allow_skipped`, `allow_missing`, failures).

Статусы: `PASS`, `WARN` (`warn_only`), `MISSING` (разрешённые `allow_missing`/`allow_skipped`
отсутствующие или пропущенные записи), `FAIL`. Код возврата `0`, если нет `FAIL`, иначе `1`.

Контролируемые группы порогов (`benchmarks/thresholds.json`):

- event loop/корутины (`latest.json`);
- `core` (reflection, DI, config, application, console, logger, state-machine, HTTP/2, DNS, WebSocket,
  PSR-7, HTTP router/middleware/parse/serialize);
- `database` (компилятор параметров, SQLite; PostgreSQL/MySQL — с `allow_skipped`/`allow_missing`);
- `orm` (метаданные, SQLite find/persist/update/query builder/транзакции; PostgreSQL/MySQL — с
  `allow_skipped`/`allow_missing`);
- `mongodb` (BSON; драйвер/ODM — с `allow_skipped`/`allow_missing`);
- `redis_cache` (RESP, memory/file cache, item TTL, key validation; Redis-записи — с
  `allow_skipped`/`allow_missing`);
- `search` (Qdrant, Manticore — с `allow_skipped`/`allow_missing`);
- `validation_serializer`;
- `webdav`;
- `auth` (password, cookie, session, JWT, Gate, SessionGuard);
- `auth_production` (API-токены, passkey login — in-process записи; Redis-записи не порогируются);
- `auth_storage` (SQLite-сценарии; PostgreSQL/MySQL не порогируются без сервисов);
- `csrf` (middleware, token manager, hidden input, session middleware);
- `oauth2` (OAuth2 server/client, OIDC client/provider — все записи группы);
- `oauth2_advanced` (6 in-process записей с `allow_missing`/`allow_skipped`; группа требует
  `REDIS_PASSWORD`/Redis для остальных записей);
- `webauthn`;
- `two_factor`;
- `rate_limit` (in-memory и middleware; Redis-запись — с `allow_skipped`/`allow_missing`);
- `dev_server` (watcher-записи допускают `skipped`/`missing`);
- `event_loop` (TimerQueue schedule/cancel/drain);
- `runtime_dev_server` (options/validate/path filter/batch/child process; watcher-записи
  допускают `skipped`/`missing`);
- `observability` (metrics, tracing, access log, OTLP, health);
- `security` (headers/CSP/PermissionsPolicy, Forwarded, TrustedProxies, ClientIpResolver);
- `events` (EventDispatcher);
- `scheduler` (cron parse/matches/nextRun, runDue, daemon — in-process; Redis-запись не
  порогируется без сервиса);
- `queue` (in-memory/SQLite; Redis/PostgreSQL/MySQL не порогируются без сервисов);
- `filesystem` (Local/S3/SigV4/UrlSigner/UploadManager);
- `encryption` (XChaCha20, KeyRing, Secrets);
- `translation` (каталоги, плюрализация, ChoiceSelector);
- `features` (feature flags/store);
- `mailer` (MIME/DKIM/SMTP fake server, transports);
- `openapi` (schema/generator/validator);
- `testing` (TestClient, fake HTTP, mailer tester, assertions);
- `quic` (все 30 записей `quic`/`http3`/`webtransport`, лимит памяти 64 MiB);
- HTTP/2, HTTP-функции (сжатие и response cache), HTTP-клиент, серверы (Renesans-записи).

Чисто сервисные группы `oauth2_redis`, `webauthn_redis`, `two_factor_redis` без
`REDIS_PASSWORD`/Redis пропускаются целиком (одна запись `skipped`) и сознательно не входят в
`thresholds.json`. Сервисные записи смешанных групп, не имеющие порога, и отсутствующие
сервисные записи не дают `FAIL`: для порогированных сервисных записей включены
`allow_skipped`/`allow_missing` (`MISSING`), измеренные значения при доступном сервисе
проверяются. Полное описание методики, калибровки и ограничений — в
`benchmarks/THRESHOLDS.md`; при обновлении ориентируйтесь на минимум нескольких прогонов и
`environment.load_average`, не калибруйте пороги вслепую по шумному хосту.

В CI `.github/workflows/ci.yml` job `thresholds-check` на каждый push/PR и `workflow_dispatch`
поднимает сервисы и benchmark-образ, выполняет quick-прогоны всех групп и проверяет
`check-thresholds.php --quick` по свежим отчётам; отчёты сохраняются артефактом
`benchmark-reports`.
