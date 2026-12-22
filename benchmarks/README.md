# Бенчмарки Renesans

Сравнение `Renesans\EventLoop` / `Renesans\Coroutine` с конкурентами на одинаковом PHP 8.6:

- `revolt/event-loop` 1.1.x (Revolt, драйвер на PHP streams/`ext-uv` при наличии);
- `workerman/workerman` 5.2.x (`Workerman\Events\Fiber`, таймеры через `Workerman\Timer`, корутины из `workerman/coroutine` 1.1.x);
- `openswoole/ext-openswoole` 26.11.1 (нативный C-рантайм, `OpenSwoole\Timer` / `OpenSwoole\Event` / `OpenSwoole\Coroutine`);
- `amphp/http-server` 3.4.x, `amphp/websocket-server` 4.0.x, `amphp/socket` 2.4.x (Amp на Revolt-цикле) и `react/http` 1.12.x, `react/socket` 1.17.x, `react/event-loop` 1.6.x (ReactPHP);
- `roadrunner` 3.5.0 (`roadrunner/http` / `spiral/roadrunner-http` worker) и `frankenphp` 1.14.1 (PHP 8.6, worker mode Caddy);
- `renesans/event-loop` и `renesans/coroutine` (локальные path-пакеты).

## Сборка и запуск

```bash
make bench-build      # docker compose -f benchmarks/docker-compose.yml build
make bench-deps       # composer install внутри bench-контейнера
make bench            # все бенчмарки, отчёт в benchmarks/results/latest.json
make bench-quick      # быстрый прогон (уменьшенные параметры, ~2 минуты)
make bench-down
```

Либо напрямую:

```bash
docker compose -f benchmarks/docker-compose.yml build
docker compose -f benchmarks/docker-compose.yml run --rm bench composer install
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-all.php
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-all.php --quick
```

Сервисы БД и Redis в корневом `docker-compose.yml` требуют пароли из `.env`
(`POSTGRES_PASSWORD`, `MYSQL_PASSWORD`, `MONGO_PASSWORD`, `REDIS_PASSWORD`; см. `installation.md`).
Бенчмарки читают эти же переменные из окружения контейнера `bench`, поэтому контейнер должен
получать их из того же `.env` (например, через `env_file: ../.env` или проброс `environment` в
`benchmarks/docker-compose.yml`); без них подключение к защищённым сервисам не пройдёт
аутентификацию и соответствующие группы будут пропущены.

Опции `run-all.php` (полный список — `php bin/run-all.php --help`):

```bash
php bin/run-all.php --quick                       # готовые маленькие параметры
php bin/run-all.php --runtimes=revolt,openswoole  # только часть рантаймов
php bin/run-all.php --duration=2s --connections=50 --defer-ops=100000 --skip-pingpong
php bin/run-all.php --warmup=1s                   # прогревочный (отбрасываемый) проход wrk
php bin/run-all.php --skip-wrk --timeout=120
```

Код возврата: `0` — хотя бы один замер получен; `1` — не получен ни один результат или остались висящие процессы серверов; `2` — неверные опции. Пропуск недоступного рантайма кода возврата не меняет.

Отдельные микробенчмарки:

```bash
php bin/timer.php --runtime=revolt --ops=100000
php bin/timer.php --runtime=openswoole --ops=100000 --mode=cancel
php bin/defer.php --runtime=workerman --ops=1000000
php bin/coroutine.php --runtime=openswoole --coroutines=1000 --rounds=100
```

Если рантайм недоступен (например, OpenSwoole не собрался или пакет Renesans ещё не готов), скрипты печатают `"skipped": true` с причиной, а `run-all.php` продолжает работу и складывает пропуски в секцию `skipped` отчёта.

## Микробенчмарки оптимизаций (`run-micro.php`)

Постоянный набор микробенчмарков горячих путей пакетов (CPU-время через `getrusage()`,
wall-время через `hrtime()`, пиковая память):

```bash
PHP_BENCH="php -d memory_limit=-1 -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=128M"
$PHP_BENCH benchmarks/bin/run-micro.php --list
$PHP_BENCH benchmarks/bin/run-micro.php collections --rounds=5
$PHP_BENCH benchmarks/bin/run-micro.php all --rounds=5
php benchmarks/bin/run-micro.php --self-test
```

`run-micro.php` запускается напрямую (без дочерних PHP-процессов), поэтому для паритета с
Docker-профилем ему нужно передать `-d` флаги самому; остальные раннеры (`run-packages.php`,
`run-all.php`, `run-servers.php`, `run-http-client.php`, `run-http2.php`,
`run-http-features.php`, `packages/quic.php`) делают это для дочерних процессов сами (см.
«JIT/OPcache как в Docker»).

Медиана считается корректно для любого `--rounds`: для нечётного N берётся центральный
элемент, для чётного N — среднее двух центральных. `--self-test` проверяет эту функцию на
чётных и нечётных наборах без запуска бенчмарков.

Пиковая память измеряется per-case: перед измерительным циклом каждого `stats()` вызывается
`memory_reset_peak_usage()` (PHP 8.2+), поэтому в JSON кроме привычного `peak_mb` есть
`baseline_mb` (память процесса на старте измеряемого блока) и `peak_delta_mb`
(`peak - baseline` — прирост именно на кейс). `peak_mb`/`baseline_mb` включают данные,
оставшиеся в процессе от предыдущих кейсов при запуске `all`; для абсолютной памяти запускайте
кейс отдельно. Для `quic`/`webtransport` пакетный раннер переводит `peak_mb` в
`memory_peak_bytes`, и в `thresholds.json` для группы `quic` задан лимит 64 MiB.

### JIT/OPcache как в Docker

Benchmark-образ (`benchmarks/docker/php.ini`) включает `memory_limit=-1`,
`opcache.enable_cli=1`, `opcache.jit=tracing` и `opcache.jit_buffer_size=128M`. Тот же профиль
зашит в `Renesans\Benchmarks\PhpCommand::DEFAULT_FLAGS`: все раннеры запускают дочерние
PHP-процессы (пакетные скрипты, `timer`/`defer`/`coroutine`, `pingpong-client`, серверы и
ws-loaders) с этими флагами, поэтому локальный запуск без `-d` на родителе всё равно измеряет
дочерние процессы с JIT. Родительские процессы `run-http-client.php`, `run-http2.php`,
`run-http-features.php` измеряют in-process клиент сами — для них запускайте родитель также с
флагами профиля (как в примере `PHP_BENCH` ниже), иначе `environment.opcache_jit` в отчёте
будет отражать фактический профиль родителя (например, `disable`). `run-micro.php` — тоже
прямой процесс, ему флаги нужны в командной строке.

Профиль можно переопределить переменной `BENCH_PHP_FLAGS` (пробелоразделённые флаги PHP;
пустое значение отключает добавление флагов раннером):

```bash
PHP_BENCH="php -d memory_limit=-1 -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=128M"
$PHP_BENCH benchmarks/bin/run-micro.php all --rounds=5
$PHP_BENCH benchmarks/bin/run-packages.php --quick
# тот же прогон без JIT (для A/B):
BENCH_PHP_FLAGS="-d memory_limit=-1 -d opcache.enable_cli=1 -d opcache.jit=disable -d opcache.jit_buffer_size=0" \
  php benchmarks/bin/run-packages.php --only=quic --quick
```

Проверить поддержку JIT в локальном CLI:

```bash
php -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=128M \
  -r 'echo ini_get("opcache.jit"), " ", opcache_get_status(false)["jit"]["on"] ? "on" : "off", PHP_EOL;'
# tracing on
```

Отчёты (`packages-*-latest.json`, `http*-latest.json`, `servers-latest.json`, `latest.json`)
содержат `environment.opcache_jit`, `opcache_jit_buffer_size`, `opcache_enable_cli`,
`memory_limit`, `php_flags` и `load_average`; для пакетных/серверных раннеров это эффективный
профиль дочерних benchmark-процессов (с учётом `BENCH_PHP_FLAGS`), для in-process HTTP-раннеров
— фактический профиль родителя и `php_flags` для дочерних серверов. Если в отчёте
`opcache_jit` равен `disable`, абсолютные значения нельзя сравнивать с порогами CI. Все
пороги в `benchmarks/thresholds.json`, включая новые группы, сняты/проверены на профиле
`tracing`/128M (как в Docker); без JIT pure-PHP пути могут быть в 1.5–3.5× медленнее.

Кейсы: `router` (per-route pipeline cache), `cors` (actual/preflight), `hpack` (decode/память
таблицы), `filestore`/`redisstore` (O(1)-эвикция кэшей, `globPattern`), `fakehttp` (`SplQueue`),
`ip`/`trusted`/`csp` (O(1)-эвикция кэшей), `room` (join при 300 соединениях), `collections`
(ORM-индекс `contains` и add 5000 объектов), `quic` (кодек QUIC-пакетов/фреймов, Initial secrets, protect/open, X25519, TLS 1.3 handshake-сообщения/key schedule, CertificateVerify sign/verify), `webtransport` (QUIC handshake, HTTP/3 request/response, WebTransport session, stream и datagram roundtrip),
`quic-features` (TLS KeyUpdate/PSK-возобновление, RFC 5280-валидация цепочки,
congestion control, CID rotation, PATH_CHALLENGE, WebTransport capsules/flow-control,
RESET_STREAM_AT и буферизация ранних потоков/датаграмм), `rejected-candidates` (кейсы,
отклонённые после замеров: `CronExpression`, `InMemoryProfileStore`, `Histogram`).

**Методика «до/после»:** baseline и candidate запускаются в отдельных PHP-процессах с
одинаковыми опциями, чередуясь парами (`N=7` пар на кейс), после прогрева. Сравниваются медиана
и минимум `ns_per_op`; изменение принимается только при устойчивом выигрыше по медиане и
минимуму. Для стабильности процессов используйте `taskset -c 0`; пример результата — в `docs/guides/production.md` и отчётах коммитов.

## Docker-образ

`benchmarks/docker/Dockerfile` на базе `php:8.6-cli`:

- ставит системные зависимости, `composer:2`, `pie`, `wrk` (из apt Debian, с fallback-сборкой из исходников) и `hyperfine` (best-effort);
- включает/устанавливает `pcntl`, `posix`, `sockets` (только отсутствующие);
- устанавливает `openswoole/ext-openswoole` 26.11.1 через PIE (fallback: PIE latest → pecl → сборка из исходников GitHub);
- собирает и включает `protobuf` 5.38.0RC1 (PECL, нужен RoadRunner Goridge для бинарного codec);
- копирует бинарники RoadRunner 3.5.0 (`/usr/local/bin/rr`) и FrankenPHP 1.14.1 с встроенным PHP 8.6 (`/usr/local/bin/frankenphp` и `libphp.so`/`libwatcher-c.so` из образа `dunglas/frankenphp:1.14.1-php8.6`);
- ставит Composer-зависимости серверных бенчмарков: `amphp/*`, `react/*`, `spiral/roadrunner-*`, `nyholm/psr7`;
- собирает расширения `zstd` и `brotli` через PIE (`kjdev/zstd`, `kjdev/brotli`) для бенчмарков сжатия;
- подключает `benchmarks/docker/php.ini`: `memory_limit=-1`, `opcache.enable=1`, `opcache.enable_cli=1`, `opcache.jit=tracing`, `opcache.jit_buffer_size=128M`, `error_reporting=E_ALL`.

OpenSwoole можно исключить из сборки:

```bash
docker compose -f benchmarks/docker-compose.yml build --build-arg INSTALL_OPENSWOOLE=0
```

или `INSTALL_OPENSWOOLE=1 make bench-build`. При `INSTALL_OPENSWOOLE=1` установка best-effort: если сборка не удалась, образ всё равно собирается, а OpenSwoole будет пропущен.

## Что измеряется

- `timer` — создание и срабатывание `--timer-ops` таймеров с задержками 1–100 мс. OpenSwoole принимает целые миллисекунды, остальные рантаймы — доли секунды (`0.001`–`0.1`), номинально это те же 1–100 мс. В записи результата есть поле `fired` — сколько колбэков реально выполнилось.
- `timer_cancel` — создание и немедленная отмена того же числа таймеров; после прогона цикла проверяется, что ни один отменённый таймер не сработал (`fired` обязано быть 0).
- `defer` — `--defer-ops` отложенных колбэков. Workerman использует `Timer::add(0.0, ..., persistent: false)`, потому что у его `EventInterface` нет отдельного `defer`; это помечено в поле `note`.
- `coroutine` — `--coroutines` корутин × `--rounds` переключений. Поля `ticks` и `completed` подтверждают, что каждая корутина выполнила все раунды; несовпадение — это `skipped` с причиной, а не тихий результат. Revolt корутин не предоставляет: для него измеряется baseline `Fiber::start()`/`resume()`, размечаемый `EventLoop::defer`, и это явно написано в `note`.
- `tcp_echo` — HTTP/1.1 echo-сервер с фиксированным ответом `HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: keep-alive\r\n\r\nOK` на `127.0.0.1:9001..9004`, нагрузка `wrk -t2 -c100 -d10s --latency`. Серверы: `bin/servers/{revolt,workerman,openswoole,renesans}.php`. Серверы Renesans и Revolt написаны на публичном API `onReadable()` без корутин.
- `pingpong` — последовательные HTTP-запросы/ответы на одном keep-alive соединении через loopback TCP, замер RTT; каждый ответ сверяется с ожидаемыми байтами.

## HTTP-клиент

Запуск:

```bash
make bench-http-client
make bench-http-client-quick
make bench-http2-client
make bench-http2-client-quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-http-client.php --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-http-client.php --h2c --quick
```

`bin/run-http-client.php` поднимает локальный `Renesans\Http\HttpServer` (`bin/servers/http/renesans.php --mode=basic`) в отдельном процессе и гоняет `Renesans\Http\Client\HttpClient`:

- `http_client_sequential` — один keep-alive клиент, последовательные запросы внутри корутины;
- `http_client_blocking` — синхронные PSR-18-вызовы вне корутины (клиент сам прокручивает event loop);
- `http_client_concurrent` — `--concurrency` корутин с общим пулом соединений (по умолчанию 50);
- `http_client_h2c_sequential` / `http_client_h2c_concurrent` — то же самое поверх HTTP/2 cleartext (prior knowledge) с проверкой версии протокола ответа `2.0` (добавляются при `--h2c`).

Опции: `--quick`, `--h2c`, `--requests` (20000), `--concurrency` (50), `--warmup` (100), `--port` (9311). Отчёт пишется в `benchmarks/results/http-client-latest.json` и копию с меткой времени.

Оптимизации клиента, давшие основной прирост на этом бенчмарке: постоянный read-watcher на соединение вместо регистрации/снятия watcher на каждый запрос, один общий `TimeoutManager` с единственным таймером на ближайший дедлайн вместо таймера и `CancellationSource` на каждый запрос, offset-буфер чтения без `substr` на каждой строке заголовка, быстрый разбор ответа без regex, предвалидированные дефолтные заголовки, пул с ленивой очисткой idle-соединений и лимитом 64 на origin, TCP_NODELAY на клиентском сокете и переиспользуемая корутина для синхронного пути вне корутины.

## HTTP/2 сервер и клиент

Запуск:

```bash
make bench-http2
make bench-http2-quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-http2.php --quick
```

`bin/run-http2.php` поднимает реальный `Renesans\Http\HttpServer` в отдельном процессе (`bin/servers/http/renesans.php --mode=push`) и гоняет `Renesans\Http\Client\HttpClient` с `h2c: true` (prior knowledge). В каждом запросе проверяются статус `200` и версия протокола ответа `2.0`, ненулевые ошибки попадают в `warnings` и дают код возврата `1`.

- `http2_sequential` — последовательные HTTP/2-запросы через один клиент;
- `http2_concurrent` — `--concurrency` корутин-воркеров на общем HTTP/2-соединении (мультиплексирование потоков);
- `http2_multiplex` — запросы к `/multiplex`: серверный handler намеренно уступает управление на 5 мс и возвращает `X-Streams-At-Start`; поле `max_streams_at_start` показывает, сколько потоков реально обрабатывалось одновременно, а предупреждение появляется, если конкурентность не наблюдалась;
- `http2_push` — запросы к `/index`, сервер отдаёт `PUSH_PROMISE` для `/asset`, клиент работает с `http2Push: true` и `setPushHandler`; проверяются протокол/статус/тело каждого push-ответа, а поля `pushed_responses` и `expected_pushes` подтверждают доставку.

Опции: `--quick`, `--requests` (5000; quick — 500), `--concurrency` (50; quick — 10), `--warmup` (100; quick — 20), `--port` (9321). Отчёт пишется в `benchmarks/results/http2-latest.json` и копию `http2-run-<timestamp>.json`; сервер останавливается через `SIGTERM`/`SIGKILL` в `finally`.

## HTTP-функции: сжатие и response cache

Запуск:

```bash
make bench-http-features
make bench-http-features-quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-http-features.php --quick
```

`bin/run-http-features.php` поднимает локальный `HttpServer` в режиме `--mode=payload` для сжатия и `--mode=cache` для кэша, клиент `HttpClient` ходит по HTTP/2 h2c с проверкой статуса `200`, версии `2.0` и корректности ответа.

- Сжатие: `compression_identity` (эталон без `Accept-Encoding`), `compression_gzip`, `compression_zstd`, `compression_brotli` на JSON-ответе ~64 КБ. Сервер включает `ResponseCompressor` и согласует алгоритм по `Accept-Encoding`, клиент явно задаёт `acceptEncoding` и `decompress: true`. Перед замером выполняется preflight с `decompress: false`: проверяется `Content-Encoding`, тело декодируется и сверяется с эталоном, а в запись попадают `body_bytes`, `compressed_bytes` и `ratio`. Если расширение `zstd`/`brotli` недоступно, сценарий помечается `skipped` с предупреждением.
- Response cache: `cache_miss` и `cache_hit` через `HttpServer` с `ResponseCacheMiddleware` и детерминированным CPU-дорогим handler'ом (цепочка `sha256` из `--cache-work` итераций, без `sleep`). `cache_miss` использует уникальный query string для каждого запроса (`X-Cache: MISS`, handler выполняется), `cache_hit` после прогрева повторяет один URL (`X-Cache: HIT`, handler пропускается). Методика также описана в секции `methodology` отчёта.

Опции: `--quick`, `--requests` (3000; quick — 400), `--warmup` (100; quick — 20), `--cache-work` (1000; quick — 200), `--port` (9331). Отчёт пишется в `benchmarks/results/http-features-latest.json` и копию `http-features-run-<timestamp>.json`.

## Бенчмарки пакетов

Запуск (требуется поднятый основной стек `make up`, bench-контейнер подключён к сети `renesans` и видит `postgres`, `mysql`, `mongo`, `redis`, `qdrant`, `manticore` по именам):

```bash
make bench-packages
make bench-packages-quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-packages.php --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-packages.php --only=database,orm --quick
```

`bin/run-packages.php` по очереди запускает скрипты `bin/packages/*.php` (каждый поддерживает `--quick`), собирает JSON-строки замеров и пишет `benchmarks/results/packages-latest.json` и копию `packages-run-<timestamp>.json`. Полный отчёт обновляет только запуск без `--only`; частичный запуск `--only=a,b` пишет `packages-a-b-latest.json` и `packages-a-b-run-<timestamp>.json` (с `config.partial=true` и `config.only`) и никогда не затирает полный `packages-latest.json`. Дочерние скрипты запускаются через `PhpCommand` с Docker-профилем (`opcache.enable_cli=1`, `opcache.jit=tracing`, `jit_buffer_size=128M`, `memory_limit=-1`; переопределяется `BENCH_PHP_FLAGS`). Каждый пакетный скрипт работает в отдельном процессе со своим бюджетом (`--quick` 0.12 с на бенчмарк, full 0.4 с), прогревочными итерациями и изолированными временными каталогами/именами файлов (уникальный `temp`-каталог с очисткой в `register_shutdown_function`, уникальное имя файла на операцию в upload-бенчмарках, чтобы не накапливать коллизии `uniquePath`). Группы соответствуют файлам `bin/packages/*.php`:

- `core` — Reflection, DI, Config, Application, Console, Logger, StateMachine, HTTP/2/DNS/WebSocket кодеки, PSR-7, HTTP-парсер/сериализатор;
- `database` — DBAL-пул + Postgres/MySQL/SQLite; `orm`; `mongodb` — драйвер + ODM;
- `redis_cache` — Redis + PSR-6/16 Cache; `search` — Qdrant + Manticore;
- `validation_serializer`; `webdav` — PROPFIND depth 1/infinity с блокировкой, GET/PUT, PROPPATCH, LOCK/UNLOCK, COPY/MOVE;
- рантайм и HTTP-инфраструктура: `event_loop` (TimerQueue schedule/cancel/drain через компактный heap), `dev_server` (options/path filter/batch merge, watcher), `csrf` (middleware/токены safe/unsafe/form/exceptPaths/skipWhen);
- QUIC/WebTransport: `quic` — запускает `run-micro.php` для `quic`, `webtransport` и `quic-features` (через `PhpCommand`, с JIT-профилем) и пишет их в `packages-latest.json` (пороги в `thresholds.json` с `group: "quic"`); quick-профиль делает 3 раунда (медиана), full — 5. Частичный запуск: `php benchmarks/bin/run-packages.php --only=quic --quick` (отчёт `packages-quic-latest.json`, полный `packages-latest.json` не меняется). В `thresholds.json` зафиксированы минимальные `ops_per_sec` для всех 30 записей `quic` (handshake, HTTP/3 request, WebTransport session/stream/datagram, 0-RTT, RFC 5280 validation, loss recovery, QPACK dynamic/Huffman, кодеки/контроль перегрузки и т.д.) с лимитом памяти 64 MiB;
- `auth` — password policy/Argon2id verify, cookie format/parse/sign, session start/save, JWT HS256 issue/validate, Gate и SessionGuard;
- `auth_production` — API-токены (issue/find/verify/rotate, Bearer/X-API-Key guard), remember-token-хранилища, password reset/email verification, PasskeyLoginService;
- `auth_storage` — SQL-хранилища `renesans/auth-storage` для OAuth2/OIDC/WebAuthn/2FA/remember/API/reset/verification (SQLite/PostgreSQL/MySQL, пропуск недоступной БД);
- `oauth2` — OAuth2 server endpoints/middleware (включая JWT access-токены, PKCE), OAuth2 client, OIDC discovery/ID Token/JWKS/UserInfo;
- `oauth2_redis` — Redis-хранилища OAuth2 server/client и OIDC discovery/JWKS/state;
- `webauthn` — CBOR/COSE, ceremonies WebAuthn/passkeys; `webauthn_redis` — RedisCredentialStore/RedisChallengeStore;
- `two_factor` — TOTP/HOTP/Base32/recovery/challenge-flow; `two_factor_redis` — RedisTwoFactorStore/RedisRecoveryCodeStore/RedisTimeStepStore;
- `rate_limit` — InMemory/Redis fixed, sliding, token bucket, middleware и key resolvers;
- `oauth2_advanced` — device grant/PAR/DPoP/JAR/JARM, advanced client/OIDC потоков;
- `runtime_dev_server` — runtime/dev-server options, PathFilter, ChangeCollector, fake cycle, ChildProcess;
- `observability` — Prometheus metrics, metrics/tracing/access-log middleware, OTLP payload;
- `security` — SecurityHeaders/CSP/PermissionsPolicy, TrustedProxies, Forwarded, ClientIpResolver;
- `events`, `scheduler` — EventDispatcher, cron parse/matches/nextRun, runDue, Redis locks;
- `queue` — InMemory/Redis/DB drivers, worker loop, serializer, QueueSchema;
- `filesystem`, `encryption` — Local/S3/SigV4/UrlSigner/UploadManager, XChaCha20/KeyRing/Secrets;
- `translation`, `features`, `openapi` — каталоги/плюрализация, feature flags/rollout, OpenAPI generation/validator;
- `mailer`, `testing` — MIME/DKIM/SMTP, TestClient/response/FakeHttpClient/MailerTester.

Группы, которым нужны внешние сервисы (`redis`, `postgres`, `mysql`, `mongo`), подключаются к сети `renesans`; при недоступном сервисе записи помечаются `skipped` с причиной и не валят остальные группы.

## Пороговые проверки

Пороги производительности заданы в `benchmarks/thresholds.json`, проверяются скриптом
`benchmarks/bin/check-thresholds.php` (чистый PHP 8.6 CLI без Composer-зависимостей) по отчётам
`benchmarks/results/*-latest.json`; методика и правила обновления — в
[`THRESHOLDS.md`](THRESHOLDS.md).

```bash
php benchmarks/bin/check-thresholds.php
php benchmarks/bin/check-thresholds.php --quick
php benchmarks/bin/check-thresholds.php --file=packages-latest.json,http2-latest.json --json
php benchmarks/bin/check-thresholds.php --file=benchmarks/results/packages-quic-latest.json --quick
php benchmarks/bin/check-thresholds.php --self-test
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/check-thresholds.php --quick
```

Проверяются отчёты `latest.json`, `packages-latest.json`, `http2-latest.json`,
`http-features-latest.json`, `http-client-latest.json`, `servers-latest.json`; для каждого порога
можно задать `min_ops_per_sec`/`quick_min_ops_per_sec`, `runtime`, `group`, `max_errors`,
`max_memory_peak_bytes`, `allow_missing`, `allow_skipped`, `warn_only`. Статусы: `PASS`, `WARN`,
`MISSING` (разрешённые отсутствующие/пропущенные записи), `FAIL`; код возврата `0` при отсутствии
`FAIL`, иначе `1`.

Частичный отчёт `packages-<only>-latest.json` можно передать явно через `--file=...`: скрипт
сопоставляет его с порогами `packages-latest.json`, но проверяет только группы из
`config.only` (остальные группы не считаются отсутствующими). Полные прогоны по-прежнему
требуют все обязательные записи. `--self-test` прогоняет встроенные сценарии (partial, quick,
`allow_skipped`, `allow_missing`, failures) во временном каталоге.

Покрытие порогов: все стабильные in-process группы (`core`, `csrf`, `event_loop`, `encryption`,
`events`, `features`, `filesystem`, `mailer`, `observability`, `openapi`, `testing`,
`translation`, `security`, `validation_serializer`, `webdav`, `auth`, `oauth2`, `webauthn`,
`two_factor`, `rate_limit`, `dev_server`, `runtime_dev_server`, `scheduler` (in-process),
`queue` (in-memory/SQLite), `auth_production` (без Redis-записей), `auth_storage` (SQLite),
`database` (компилятор/SQLite), `orm` (SQLite/метаданные), `mongodb` (BSON), `redis_cache`
(RESP/memory/file), `quic`, `oauth2_advanced` (in-process часть с `allow_missing`)) и
HTTP/серверные/event-loop отчёты. Сервисные записи (PostgreSQL/MySQL/Mongo/Redis/Qdrant/
Manticore) в `thresholds.json` помечены `allow_skipped`/`allow_missing` — при недоступном
сервисе они дают `MISSING`, а не `FAIL`, но проверяются, когда сервис доступен. Чисто
сервисные группы `oauth2_redis`, `webauthn_redis`, `two_factor_redis` (и Redis-записи
смешанных групп) без доступного Redis не генерируют записей и в порогах не участвуют; это
явно указано в `THRESHOLDS.md` и `docs/reference/benchmarks.md`.

В `.github/workflows/ci.yml` job `thresholds-check` на каждый push/PR (и `workflow_dispatch`)
поднимает основной стек и benchmark-образ, выполняет quick-прогоны всех групп бенчмарков
(`run-http2.php`, `run-http-features.php`, `run-http-client.php`, `run-servers.php`, `run-all.php`,
`run-packages.php`) и затем `check-thresholds.php --quick` по свежим отчётам. Отчёты
`benchmarks/results/*-latest.json` в git не хранятся и загружаются артефактом `benchmark-reports`;
при падении любого прогона job падает.

## Как обеспечена сопоставимость

- Одинаковые задержки и одинаковое число операций для всех рантаймов; единицы измерения пересчитаны под API (`ms` у OpenSwoole, `s` у PHP-циклов).
- Тело колбэка во всех таймерных и defer-замерах одно и то же (`$fired++`); ни один рантайм не останавливает цикл вручную — все четыре выходят, когда очередь пуста, как выходит `OpenSwoole\Event::wait()`.
- Колбэки создаются по одному на операцию внутри измеряемого цикла, так что стоимость замыкания входит в результат одинаково для всех.
- Проверка `cancel` у Renesans вынесена до `hrtime(true)`, чтобы служебный `method_exists()` не оплачивался каждой операцией.
- Все четыре TCP-сервера фреймят запрос одинаково: держат буфер на соединение, отвечают ровно один раз на каждый завершённый `\r\n\r\n`, не отвечают на неполный запрос и дописывают остаток ответа через `onWritable` (у Workerman и OpenSwoole это делает их собственный сокет-слой). Без этого сервер, отвечавший «один ответ на чанк», измерял бы другой протокол.
- Серверы слушают только `127.0.0.1`, параметры `wrk` (`--threads`, `--connections`, `--duration`) одинаковы для всех, `Connection: keep-alive`, TCP_NODELAY включён и в PHP-потоках, и в OpenSwoole (`open_tcp_nodelay`).
- `run-all.php` разбирает вывод `wrk` целиком: `requests_completed`, перцентили `latency_p*_ms`, `non_2xx` и `socket_errors`. Если `wrk` сообщил о потерянных соединениях или не-2xx ответах, результат помечается предупреждением в секции `warnings` и в таблице — такая цифра не сопоставима с чистой.
- После каждого сервера родитель ждёт его завершения и сравнивает список процессов в `/proc`: оставшийся сервер — это `WARN` и код возврата 1.
- Все замеры используют `hrtime(true)`; цикл и таймеры прогреваются в рамках самого замера.

## Методология и честные оговорки

- Все рантаймы работают на одном и том же PHP 8.6 (CLI NTS, официальный образ `php:8.6-cli`) в одном контейнере, opcache CLI включён, tracing JIT включён (128M) для всех рантаймов. Локальные раннеры применяют тот же профиль к дочерним процессам (`PhpCommand`), для прямых `run-micro.php`/in-process HTTP-раннеров передавайте `-d` флаги профиля (см. выше).
- Пакетные бенчмарки измеряют wall-time (`hrtime`) на фиксированном бюджете (`--quick` 0.12 с, full 0.4 с) с прогревом; в `packages-latest.json` фиксируются `config.quick`, `config.partial`/`config.only`, `environment.opcache_jit`/`php_flags`/`load_average`. На нагруженном хосте (в замерах снятия порогов load average 5.6–9.0 на 8 vCPU) wall-time метрики плавали в 1.5–7×, поэтому новые пороги взяты консервативно: 15–30% от минимума двух быстрых прогонов с дополнительным запасом для «шумных» кейсов и `quick_min_ops_per_sec` ≈ 75% от `min_ops_per_sec`. Пороги существующих групп не пересматривались по шумному хосту.
- `run-micro.php` измеряет CPU-время (`getrusage`) и медиану по раундам, поэтому устойчивее к фоновой нагрузке; для чётного числа раундов медиана — среднее двух центральных значений (проверяется `--self-test`). `packages/quic.php` в quick делает 3 раунда, в full — 5. Пиковая память `run-micro.php` сбрасывается на каждый кейс (`memory_reset_peak_usage`), поля `baseline_mb`/`peak_delta_mb` показывают вклад именно кейса.
- Быстрые (`--quick`) прогоны уменьшают число операций/длительность (`run-all`, `run-servers`) и бюджет (`run-packages` 0.12 с против 0.4 с); для `latest.json`/`servers-latest.json` заданы отдельные `quick_min_ops_per_sec` (~50% full), для пакетных групп новые пороги имеют отдельный `quick_min_ops_per_sec` (~75% от консервативного минимума). Quick-режим ловит грубые регрессии/функциональные поломки, точные сравнения — на full-прогоне.
- Сервисные группы (PostgreSQL/MySQL/MongoDB/Redis/Qdrant/Manticore) при недоступном сервисе помечают записи `skipped` с причиной; в порогах такие записи отмечены `allow_skipped`/`allow_missing` и дают `MISSING`, а не `FAIL`. Чисто сервисные `oauth2_redis`, `webauthn_redis`, `two_factor_redis` без Redis/`REDIS_PASSWORD` целиком пропускаются и порогами не покрыты; `oauth2_advanced` без Redis пропускает группу целиком (проверяются только 6 in-process записей с `allow_missing`). В локальном окружении без сервисов полный отчёт поэтому может содержать `MISSING`, но не обязан падать на отсутствии сервисных записей.
- `run-micro.php`/`packages/quic.php` `peak_mb` после сброса включает базовую память процесса (данные предыдущих кейсов в режиме `all`); для абсолютных замеров памяти запускайте кейс отдельно. Пакетные записи содержат `memory_peak_bytes` процесса; в `thresholds.json` действует общий лимит по умолчанию 256 MiB и явный лимит 64 MiB для `quic`.
- Пороги и отчёты не заменяют профилирование: на общем/нагруженном хосте возможны ложные FAIL; перед выводом о регрессии сверяйте `environment.load_average`, `opcache_jit`, повторяйте замер и используйте CPU-время микро/матричных замеров.
- OpenSwoole — нативное C-расширение, Workerman — PHP-фреймворк поверх Revolt-цикла, Revolt — PHP event loop; это разные по природе реализации, и цифры отражают именно их.
- `timer` целиком — это `время регистрации и диспатча + ~100 мс ожидания самой длинной задержки`. При `--timer-ops=2000` этот пол почти не даёт различий; для сравнения throughput используйте значения от 100 000 таймеров (дефолт) — при 2 000 операций разница рантаймов в основном показывает этот пол, а не скорость цикла.
- Замеры `timer` для OpenSwoole ограничены миллисекундной гранулярностью API: `0.001 с` и `1 мс` номинально равны, но дрейф внутри миллисекунды у PHP-циклов больше.
- `Workerman\Timer::add(0.0, ...)` в `defer` — это таймер, а не очередь отложенных колбэков: он проходит через кучу таймеров Revolt, поэтому сравнивать его строку с `EventLoop::defer` нужно с поправкой на другую механику (см. `note`).
- `tcp_echo` и `pingpong` измеряют связку «рантайм + PHP stream/socket I/O + loopback» в одном контейнере; `wrk` и серверы делят CPU и сетевой стек, поэтому абсолютные значения зависят от машины и фоновой нагрузки. Нагрузка идёт на `127.0.0.1` внутри контейнера, без внешних прокси и TLS.
- Эхо-серверы намеренно не соблюдают `Connection: close` (соединение закрывает клиент) и не разбирают HTTP полностью: считается только диспетчизация цикла на фиксированном ответе.
- `--warmup` (прогревочный проход `wrk` перед замером) по умолчанию выключен, чтобы не тратить время; после исправления watcher'а слушающего сокета прогрев работает для всех рантаймов, включая Renesans.
- Пакеты `renesans/event-loop` и `renesans/coroutine` готовы; `renesans/http`, `renesans/websocket` и `renesans/server` используются в серверных бенчмарках.

## Серверные бенчмарки

Запуск:

```bash
make bench-servers        # полный прогон
make bench-servers-quick  # быстрый прогон (~1.5–2 минуты)
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-servers.php --quick
```

Что измеряется:

- **HTTP/1.1 basic** — минимальный handler с фиксированным ответом `OK` (`text/plain`); участники: `renesans/http` (`HttpServer`), `OpenSwoole\Http\Server`, Workerman HTTP Worker, `amphp/http-server` (`SocketHttpServer`), `react/http` (`HttpServer`), RoadRunner (`PSR7Worker`, 1 PHP worker) и FrankenPHP worker mode (1 worker), а также raw HTTP-сервер на `Revolt\EventLoop` как ориентир без фреймворка. Нагрузка `wrk -t2 -c50/100 -d2s/10s` (keep-alive, loopback `127.0.0.1`).
- **HTTP/1.1 framework** — `Router` + PSR-15 middleware + JSON-ответ `{"status":"ok","service":"renesans"}`; у конкурентов эквивалентная проверка пути и заголовок `X-Middleware: 1` (Amp использует свой Router и middleware, остальные — минимальную проверку пути; без сторонних роутеров).
- **WebSocket echo** — серверы `renesans/websocket` (поверх `HttpServer` + `WebSocketServer`), `OpenSwoole\WebSocket\Server`, Workerman WebSocket Worker и `amphp/websocket-server` (`Rfc6455Acceptor`, rate limit и heartbeat отключены для чистого echo). Нагрузка двумя независимыми загрузчиками: `bin/ws-load-openswoole.php` (OpenSwoole Coroutine HTTP/WebSocket client) и `bin/ws-load-renesans.php` (наш `WebSocketClient` на корутинах). Параметры quick: 20 клиентов × 100 сообщений; полный: 50 × 1000. Считаются messages/s, RTT avg/p50/p99 и число ошибок. ReactPHP, RoadRunner и FrankenPHP помечаются `skipped` с причиной: у ReactPHP нет штатного WebSocket-сервера в рамках бенчмарка, RoadRunner HTTP plugin и FrankenPHP worker mode не предоставляют встроенный WebSocket echo.
- **Raw TCP echo** — низкоуровневые серверы `bin/servers/{renesans,revolt,workerman,openswoole,amphp,reactphp}.php` под `wrk`, для базовой линии event-loop; RoadRunner и FrankenPHP (Go/Caddy HTTP-серверы) помечаются `skipped`.

Все серверы запускаются в одном benchmark-образе PHP 8.6 с tracing JIT, с одним PHP-процессом/воркером (`worker_num=1`, `count=1` у Workerman/OpenSwoole, `num_workers: 1` у RoadRunner, `num 1` у FrankenPHP), параметры `wrk` и число клиентов WebSocket одинаковы для всех участников. Отчёт пишется в `benchmarks/results/servers-latest.json` и `benchmarks/results/servers-<timestamp>.json`, runner проверяет отсутствие оставшихся процессов серверов.

Честные оговорки:

- OpenSwoole парсит HTTP/1.1 и WebSocket-кадры в C, а Renesans/Workerman/Amp/ReactPHP/RoadRunner worker делают это на PHP; поэтому на `http_*` OpenSwoole быстрее, а raw Revolt без HTTP-фреймворка показывает верхнюю границу чистого цикла.
- RoadRunner — это Go HTTP-сервер + один PHP worker через Goridge, FrankenPHP — Caddy со встроенным PHP 8.6 в worker mode; их архитектура отличается от in-process event-loop серверов, и цифры отражают связку целиком. У Amp и ReactPHP накладные расходы на PSR-7/Fiber/промежуточные слои выше, чем у минимальных встроенных API OpenSwoole/Workerman.
- WebSocket-замер с нашим клиентом (`ws_echo_renesans`) включает стоимость нашего же event-loop/клиента и потому ниже, чем с независимым C-клиентом OpenSwoole; для сравнения серверов ориентируйтесь в первую очередь на `ws_echo_openswoole`.
- HTTP-сервер Renesans проходит полный путь PSR-7/PSR-15 (парсер, `ServerRequest`, middleware, сериализатор), тогда как конкуренты в этом бенчмарке используют минимальные встроенные API.
