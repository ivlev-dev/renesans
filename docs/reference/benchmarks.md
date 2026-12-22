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
| `packages-latest.json` | Группы (`benchmarks/bin/packages/*.php`): `core`, `database`, `orm`, `mongodb`, `redis_cache`, `search`, `validation_serializer`, `webdav`, `auth`, `auth_production`, `auth_storage`, `csrf`, `oauth2`, `oauth2_redis`, `oauth2_advanced`, `webauthn`, `webauthn_redis`, `two_factor`, `two_factor_redis`, `rate_limit`, `dev_server`, `event_loop`, `runtime_dev_server`, `observability`, `security`, `events`, `scheduler`, `queue`, `filesystem`, `encryption`, `translation`, `features`, `mailer`, `openapi`, `testing` |

Кроме `*-latest.json`, каждый runner сохраняет копию с меткой времени (`run-*`, `http2-run-*`,
`servers-*` и т.п.). В отчётах бывают секции `skipped`, `warnings`, `failures`, `leftover_servers`;
недоступный рантайм помечается `skipped` с причиной. `run-packages.php --only=core,database`
запускает выбранные группы и пишет частичный отчёт `packages-<only>-latest.json`, **не**
перезаписывая полный `packages-latest.json`; такой отчёт не участвует в штатной проверке порогов
(его можно проверить точечно через `--file=...`, ожидая `MISSING` по остальным группам).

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
`--skip-wrk`, `--skip-pingpong`, `--timeout`. `bin/run-http-client.php` принимает `--h2c` для
HTTP/2 prior-knowledge клиента (CI запускает quick-прогон с `--h2c`). `bin/run-micro.php`
поддерживает `--self-test` (проверяет медиану: для нечётного `--rounds` — центральный элемент,
для чётного — среднее двух центральных значений) и `--rounds=N`; quick-профиль QUIC/WebTransport
использует 3 раунда, полный — 5. `run-servers.php` допускает отсутствие OpenSwoole
(`ws_echo_openswoole` помечается `skipped`/`MISSING` при `INSTALL_OPENSWOOLE=0` или отсутствии
расширения).

## Пороговые проверки

```bash
php benchmarks/bin/check-thresholds.php
php benchmarks/bin/check-thresholds.php --quick
php benchmarks/bin/check-thresholds.php --file=packages-latest.json,http2-latest.json
php benchmarks/bin/check-thresholds.php --report-dir=benchmarks/results --thresholds=benchmarks/thresholds.json
php benchmarks/bin/check-thresholds.php --json
docker compose exec -T php php benchmarks/bin/check-thresholds.php
```

Статусы: `PASS`, `WARN` (`warn_only`), `MISSING` (разрешённые `allow_missing`/`allow_skipped`
отсутствующие или пропущенные записи), `FAIL`. Код возврата `0`, если нет `FAIL`, иначе `1`.
Для `latest.json` и `servers-latest.json` заданы отдельные `quick_min_ops_per_sec` (~50% от
full-порогов, full `min_ops_per_sec` не изменён); при `--quick` проверяется quick-порог. В
`thresholds.json` `ws_echo_openswoole` и `dev_server_watcher_*` допускают `skipped`/`missing`.
Пороги/бенчмарки рассчитаны на JIT-паритет: `opcache.enable_cli=1`,
`opcache.jit=tracing`, `opcache.jit_buffer_size=128M` (так настроен benchmark-образ; локально
запускайте с теми же опциями для сопоставимых результатов).

Контролируемые группы порогов (`benchmarks/thresholds.json`):

- event loop/корутины (`latest.json`);
- `core` (reflection, DI, config, application, console, logger, state-machine, HTTP/2, DNS, WebSocket,
  PSR-7, HTTP router/middleware/parse/serialize);
- `database` (компилятор параметров, PostgreSQL, MySQL, SQLite, пулы);
- `orm` (метаданные, find/persist/update/query builder/транзакции);
- `mongodb` (BSON, драйвер, ODM);
- `redis_cache` (RESP, команды, pipeline, multi, пул, PSR-6/16);
- `search` (Qdrant, Manticore);
- `validation_serializer`;
- `webdav`;
- `auth` (password, cookie, session, JWT, Gate, SessionGuard);
- `oauth2` (OAuth2 server/client, OIDC client/provider);
- `webauthn`;
- `two_factor`;
- `rate_limit`;
- `dev_server`;
- HTTP/2, HTTP-функции (сжатие и response cache), HTTP-клиент, серверы (Renesans-записи).

Группы `auth_production`, `auth_storage` (SQLite/PostgreSQL/MySQL), `csrf`, `oauth2_redis`,
`oauth2_advanced`, `webauthn_redis`, `two_factor_redis`, `event_loop`, `runtime_dev_server`,
`observability`, `security`, `events`, `scheduler`, `queue`, `filesystem`, `encryption`,
`translation`, `features`, `mailer`, `openapi`, `testing` измеряются и попадают в
`packages-latest.json` (внешние Redis/СУБД-записи при недоступности сервиса помечаются `skipped` с
причиной); пороговые записи для них добавляются в `benchmarks/thresholds.json` по мере стабилизации
метрик. Для `auth_storage` учитывайте, что запись содержит несколько сценариев на выбранный драйвер
СУБД.

Пороги подобраны с запасом 40–60% от текущих quick-результатов; при обновлении ориентируйтесь на
`benchmarks/THRESHOLDS.md`. В CI `.github/workflows/ci.yml` job `thresholds-check` на каждый
push/PR и `workflow_dispatch` поднимает сервисы и benchmark-образ, выполняет quick-прогоны всех
групп и проверяет `check-thresholds.php --quick` по свежим отчётам; отчёты сохраняются артефактом
`benchmark-reports`.
