# Справочник по бенчмаркам

Подробная методика — в [`benchmarks/README.md`](https://github.com/ivlev-dev/renesans/blob/main/benchmarks/README.md), пороги и их обновление —
в [`benchmarks/THRESHOLDS.md`](https://github.com/ivlev-dev/renesans/blob/main/benchmarks/THRESHOLDS.md).

## Группы и отчёты

| Отчёт в `benchmarks/results/` | Что измеряется |
|-------------------------------|----------------|
| `latest.json` | Микробенчмарки event loop и корутин: `timer`, `timer_cancel`, `defer`, `coroutine`, `tcp_echo`, `pingpong` (Renesans, Revolt, Workerman, OpenSwoole) |
| `servers-latest.json` | Серверы: `http_basic`, `http_framework` (две честные группы `framework_stack`/`comparable_framework`: полный PSR-15/Amp router и минимальная проверка пути у остальных), `ws_echo_openswoole` (внешний клиент, `client_independent=true`), `ws_echo_renesans` (собственный клиент, отдельный сценарий), `tcp_raw` (Renesans, OpenSwoole, Workerman, Amp, ReactPHP, RoadRunner, FrankenPHP; FrankenPHP исключается при GLIBC/profile mismatch) |
| `http-client-latest.json` | `http_client_sequential`, `http_client_blocking`, `http_client_concurrent`, `http_client_h2c_sequential/concurrent`, TLS-сценарии `http_client_tls_sequential/concurrent`, `http_client_h2_tls_sequential/concurrent`, конкуренты `http_client_curl_multi_*`, `http_client_openswoole_concurrent` (`--competitors`) |
| `http2-latest.json` | `http2_sequential`, `http2_concurrent`, `http2_multiplex`, `http2_push` (h2c; push входит в тайминг), TLS/ALPN-группа `http2_tls_sequential`, `http2_tls_concurrent`, `http2_multiplex_tls` (`--tls`) |
| `http-features-latest.json` | `compression_identity/gzip/zstd/brotli`, `cache_miss`, `cache_hit` |
| `packages-latest.json` | Группы (`benchmarks/bin/packages/*.php`): `core`, `database`, `orm`, `mongodb`, `redis_cache`, `search`, `validation_serializer`, `webdav`, `auth`, `auth_production`, `auth_storage`, `csrf`, `oauth2`, `oauth2_redis`, `oauth2_advanced`, `webauthn`, `webauthn_redis`, `two_factor`, `two_factor_redis`, `rate_limit`, `dev_server`, `event_loop`, `runtime_dev_server`, `observability`, `security`, `events`, `scheduler`, `queue`, `filesystem`, `encryption`, `translation`, `features`, `mailer`, `openapi`, `testing`, `quic`, `webhooks` |
| `packages-<only>-latest.json` | Частичный отчёт `run-packages.php --only=...` (`config.partial=true`, `config.only`); не затирает `packages-latest.json` |

Отчёты пишутся атомарно (`Report`: tempnam + rename под `flock`) с `run_id`, `git_commit`, `host`,
`started_at`, `finished_at`, `mode` (`quick`/`full`), `config.mode`/`config.quick`, `environment`
(`php_version`, `sapi`, фактический `zts`, `cpu_count`, `cpu_model`, `kernel`,
`load_average_start/end`, `load_per_cpu`, `noisy`, фактический `opcache` с `opcache_jit_on`,
`php_flags`, `memory_limit`, версии конкурентов/расширений) и манифестом
`*-latest.manifest.json`. Частичный запуск сохраняет `packages-<only>-run-<run_id>.json`; полный —
`packages-run-<run_id>.json`. В отчётах бывают секции `skipped`, `warnings`, `failures`,
`leftover_servers`; недоступный рантайм/сервис помечается `skipped` с причиной. Серии содержат
`rounds/repeats/stdev_percent/min_ops_per_sec/max_ops_per_sec/round_ops_per_sec`,
`warmup_iterations/warmup_seconds`; `run-micro.php` пишет per-case `peak_mb`, `baseline_mb`,
`peak_delta_mb`, `peak_delta_bytes` (пик сбрасывается через `memory_reset_peak_usage()` перед
измерительным блоком), медиана при чётном числе раундов — среднее двух центральных значений
(`--self-test` проверяет также `BenchmarkRunner`, `WrkBenchmark::parse`, `Environment::capture`,
`QuicBench`). Все раннеры поддерживают `--mode=quick|full` (3 повтора quick / 5 full),
`--require-quiet` и шумный guard; HTTP/wrk/WS-замеры имеют warmup (wrk 2–3s, WS 5–10s) и
повторы; `wrk` валидирует статус 200 и тело через Lua (`bin/wrk-validate.lua`).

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
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-http2.php --quick --tls
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-http-features.php --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-http-client.php --quick --h2c --tls --competitors
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-servers.php --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-micro.php --self-test
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-extended.php --quick
```

`extended-latest.json` (`bin/run-extended.php`) содержит реальные UDP-loopback QUIC handshake и
HTTP/3 request, WebSocketHub broadcast fan-out и chunked HTTP streaming/backpressure с p50/p99;
пороги — в секции `extended-latest.json` (`allow_missing` для локальных прогонов), в CI
выполняется quick-прогон.

`run-all.php` поддерживает `--mode=quick|full`, `--repeats`, default warmup wrk 2s/3s,
`--require-quiet`; `timer` публикует `schedule_seconds`/`drain_seconds`/`schedule_ops_per_sec`/
`drain_ops_per_sec`/`floor_adjusted_ops_per_sec`; `coroutine`/`defer` — `mechanism` и
`semantics_normalized`/`defer_equivalent`. WebSocket длительность ≥5–10s, внешний клиент
OpenSwoole и собственный клиент Renesans явно размечаются (`client_independent`,
`scenario`).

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

Режим `quick`/`full` выбирается по метаданным каждого отчёта (`config.mode`/`config.quick`);
`--quick` — только legacy override для отчётов без метаданных (с предупреждением), на отчёты с
метаданными он не влияет. Параметры отчёта (`duration`, `requests`, `concurrency`, `warmup`,
`connections`, `ws_duration` и т.п.) сверяются с заявленным режимом, несоответствие даёт `FAIL`.
Старые отчёты без метаданных проверяются по full-порогам с `WARN`. Любой непустой `warnings`,
`non_2xx`, `socket_errors` или `validation_errors` даёт `FAIL`; отсутствие поля `errors` в
записях, где ошибки возможны (`wrk`, HTTP/WS/HTTP-клиент), считается неизвестностью и тоже
`FAIL`. Каждый порог обязан иметь `quick_min_ops_per_sec`; поддержаны `max_rtt_p99_ms`
(алиасы `max_p99_ms`/`rtt_p99_ms`/`p99_ms`) и per-case memory (`peak_delta_bytes` при наличии,
иначе `memory_peak_bytes`). Методическая валидация: insufficient `rounds` (<3/<5), `synthetic_rounds=true`, `rounds>1`
без числового `stdev_percent` и JIT off — `FAIL`; `noisy`/высокий `stdev >25%`/явно размеченные
одиночные замеры (`repeatable=false`/`single_run=true`, rounds=1, stdev=null)/неполные
legacy-метаданные — `WARN`; несовпадение mode записи/отчёта — `FAIL`. Adapter-скрипты
(`database`/`mongodb`/`orm`/`redis_cache`) при запуске через `run-packages.php` перезапускаются
3/5 раз как независимые процессы и агрегируются реальной статистикой. `--require-services` (или `CI_REQUIRE_BENCH_SERVICES=1`) в CI запрещает
`skipped`/`missing` для сервисных групп Redis/БД/поиск.

Частичный отчёт `packages-<only>-latest.json` при явной передаче через `--file` проверяется по
порогам `packages-latest.json`, но только для групп из `config.only`; остальные группы не
считаются отсутствующими. `--self-test` прогоняет встроенные сценарии (режимы и параметры
отчётов, legacy fallback, warnings/`non_2xx`/`socket_errors`, отсутствие `errors` у `wrk`,
ошибки HTTP-клиента, partial, `allow_skipped`, `allow_missing`, failures, синтетические
деградации −25%/−50%, p99, недостаточные повторы, JIT off, noisy WARN, обязательность
`quick_min_ops_per_sec`).

Статусы: `PASS`, `WARN` (`warn_only`, legacy fallback, noisy/stdev/legacy metadata), `MISSING`
(разрешённые `allow_missing`/`allow_skipped` отсутствующие или пропущенные записи), `FAIL`.
Код возврата `0`, если нет `FAIL`, иначе `1`.

Контролируемые группы порогов (`benchmarks/thresholds.json`, все 612 записей пакетов + HTTP/WS/event-loop + extended):

- event loop/корутины (`latest.json`) с p99 для tcp_echo/pingpong;
- `core` (reflection, DI, config, application, console, logger, state-machine, HTTP/2, DNS, WebSocket,
  PSR-7, HTTP router/middleware/parse/serialize);
- `database`, `orm`, `mongodb`, `redis_cache`, `search`, `validation_serializer`, `webdav`,
  `auth`, `auth_production`, `auth_storage`, `csrf`, `oauth2`, `oauth2_advanced`,
  `oauth2_redis`, `webauthn`, `webauthn_redis`, `two_factor`, `two_factor_redis`,
  `rate_limit`, `dev_server`, `event_loop`, `runtime_dev_server`, `observability`, `security`,
  `events`, `scheduler`, `queue`, `filesystem`, `encryption`, `translation`, `features`, `mailer`,
  `openapi`, `testing`, `quic`;
- `oauth2_redis`/`two_factor_redis`/`webauthn_redis` (9–20 записей каждая) и остальные сервисные
  записи имеют пороги с `allow_skipped`/`allow_missing` для локального запуска; в CI с
  `--require-services` они обязательны. Для всех записей заданы `quick_min_ops_per_sec` и
  `max_memory_peak_bytes`; для 57 записей с p99 — `max_rtt_p99_ms`;
- HTTP-отчёты: h2c и TLS-сценарии (`http2_tls_*`, `http_client_tls_*`, `http_client_h2_tls_*`,
  конкуренты `curl_multi`/`openswoole` как `allow_missing`) и `servers-latest.json` с p99;
- `quic` (30 записей `quic`/`http3`/`webtransport`, лимит памяти 64 MiB), HTTP/2, HTTP-функции
  (сжатие и response cache), HTTP-клиент, серверы (Renesans-записи).

Для локального запуска без сервисов сервисные записи помечены `allow_skipped`/`allow_missing`
и дают `MISSING`; в CI с `--require-services` они обязательны (`FAIL` при пропуске). Полное
описание методики, калибровки (медианы тихих прогонов, запас 1.3–2.5×, p99 2.5×, quick=0.85×
full), per-case memory и ограничений — в `benchmarks/THRESHOLDS.md`.

В CI `.github/workflows/ci.yml` job `thresholds-check` на каждый push/PR и `workflow_dispatch`
поднимает сервисы и benchmark-образ, прогоняет self-tests (`run-micro`, `check-thresholds`,
`run-extended`, `compare-benchmarks`), выполняет quick-прогоны всех групп (HTTP/2/клиент с TLS и
конкурентами) и проверяет `check-thresholds.php --require-services` по свежим отчётам; отчёты
с `run_id`/`git_commit` сохраняются артефактом `benchmark-reports`. Отдельный
`.github/workflows/benchmarks-nightly.yml` (schedule/workflow_dispatch) выполняет full-прогоны,
хранит baseline в `benchmarks/baseline/` (кэш/артефакты) и сравнивает median ops/sec, p99 и
CV/stdev через `bin/compare-benchmarks.php` (относительная деградация >30%, p99 >+100%, CV>50%;
на шумном хосте деградация становится WARN, первый прогон без baseline — SKIPPED).
