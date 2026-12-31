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
php bin/run-all.php --quick                       # quick: 3 повтора, warmup wrk 2s
php bin/run-all.php --mode=quick --repeats=3      # явный режим (--quick — legacy alias)
php bin/run-all.php --runtimes=revolt,openswoole  # только часть рантаймов
php bin/run-all.php --duration=2s --connections=50 --defer-ops=100000 --skip-pingpong
php bin/run-all.php --warmup=3s                   # прогревочный (отбрасываемый) проход wrk
php bin/run-all.php --repeats=5 --require-quiet --skip-wrk --timeout=120
```

По умолчанию `wrk` прогревается 2s в quick и 3s в full, затем выполняется 3 (quick) или 5
(full) измеряемых раундов; в отчёт пишутся `rounds/repeats/stdev_percent/min_ops_per_sec/
max_ops_per_sec/round_ops_per_sec`, `warmup_seconds` и `mode`. `timer`/`timer_cancel` публикуют
отдельные `schedule_seconds/drain_seconds`, `schedule_ops_per_sec`, `drain_ops_per_sec` и
`floor_adjusted_ops_per_sec`; `pingpong` — `rtt_avg_ms/rtt_p50_ms/rtt_p99_ms`; `defer` и
`coroutine` — явные поля `mechanism`/`defer_equivalent`/`semantics_normalized`.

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
$PHP_BENCH benchmarks/bin/run-micro.php all --mode=full --rounds=5
$PHP_BENCH benchmarks/bin/run-micro.php quic --mode=quick   # 3 раунда по умолчанию
php benchmarks/bin/run-micro.php --self-test
```

`run-micro.php` поддерживает `--mode=quick|full` (алиас `--quick`), по умолчанию делает 3 раунда
в quick и 5 в full; `--rounds=N` по-прежнему переопределяет число раундов. В каждой записи есть
`rounds/repeats/stdev_percent/min_ops_per_sec/max_ops_per_sec/round_ops_per_sec`,
`warmup_iterations/warmup_seconds`, `mode/quick`, `total_cpu_ms/total_wall_ms`,
`peak_mb/baseline_mb/peak_delta_mb/peak_delta_bytes`. `packages/quic.php` пробрасывает режим и
сохраняет все поля `run-micro` (включая cpu/wall/rounds/память и статистику), а клиенты QUIC
создаются через общий `QuicBench` helper с `insecure: true` для самоподписанных сертификатов
(поддержка `serverName` сохранена в helper).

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

Все раннеры используют единый `Renesans\Benchmarks\Environment::capture()` и пишут в
`environment`: `php_version`, `sapi`, фактический `zts` (`PHP_ZTS`), `cpu_count`, `cpu_model`,
`kernel`, `host`, `load_average`/`load_average_start`/`load_average_end`, `load_per_cpu`,
`noisy`/`noisy_reason`, фактический `opcache` (`opcache_get_status(false)['jit']['on']`,
`buffer_size`, `enabled`) вместе с INI-значениями `opcache_jit`/`opcache_jit_buffer_size`,
`php_flags`, `php_ini_loaded_file`, `memory_limit` и версии конкурентов/расширений
(`competitors`: PHP, OpenSwoole, Revolt, Workerman, Amp, ReactPHP, RoadRunner, FrankenPHP, wrk,
пакеты Composer). Отчёт дополнительно содержит `started_at`, `finished_at`, `mode`
(`quick`/`full`), `config.mode`/`config.quick`, `run_id`, `git_commit`, `host` и пишется атомарно
(tempnam + rename под `flock`, `*-latest.json` + манифест `*.manifest.json`) через `Report`.
`noisy=true` (по умолчанию порог `load_average/cpu_count >= 0.3`, переопределяется
`BENCH_MAX_LOAD_PER_CPU`) не блокирует запуск, но печатает предупреждение и даёт `WARN`
`__report_noisy__` в гейте; на таком отчёте нарушения throughput/p99/`max_stdev_percent`
понижаются до `WARN` (если не передан `--fail-on-noisy`), а ошибки/методика/данные остаются
`FAIL`. `--require-quiet` превращает шумный хост в ошибку запуска.
Если фактический `opcache_jit_on=false` или `opcache_jit=disable`, гейт даёт `FAIL`
(`__report_jit__`). CPU-пиннинг серверов/клиентов (`taskset`, если доступен и разрешён;
отключается `BENCH_DISABLE_PINNING=1`) разводит сервер и нагрузчик по разным CPU.
Все пороги в `benchmarks/thresholds.json` сняты/проверены на профиле `tracing`/128M (как в
Docker); без JIT pure-PHP пути могут быть в 1.5–3.5× медленнее.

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

`bin/run-http-client.php` поднимает локальный `Renesans\Http\HttpServer` (`bin/servers/http/renesans.php --mode=basic`) в отдельном процессе (для TLS-сценариев — второй сервер на `port+1` с самоподписанным сертификатом `TlsFixture` и ALPN `h2,http/1.1`) и гоняет `Renesans\Http\Client\HttpClient` (при `--competitors` также `curl_multi` и OpenSwoole coroutine HTTP client при наличии). Каждый сценарий выполняется 3 (quick) или 5 (full) повторами с warmup; в запись пишутся `rounds/repeats/stdev_percent/min_ops_per_sec/max_ops_per_sec/round_ops_per_sec`, `attempts/successful/total/errors`, `rtt_avg_ms/rtt_p50_ms/rtt_p99_ms`, `protocol`, `transport`. `ops_per_sec` считается только по успешным запросам (HTTP 200 и ожидаемая версия протокола), а попытки и ошибки пишутся отдельно:

- `http_client_sequential` — один keep-alive клиент, последовательные запросы внутри корутины;
- `http_client_blocking` — синхронные PSR-18-вызовы вне корутины (клиент сам прокручивает event loop);
- `http_client_concurrent` — `--concurrency` корутин с общим пулом соединений (по умолчанию 50);
- `http_client_h2c_sequential` / `http_client_h2c_concurrent` — HTTP/2 cleartext (prior knowledge) с проверкой протокола `2.0` (при `--h2c`);
- `http_client_tls_sequential` / `http_client_tls_concurrent` — HTTPS HTTP/1.1 поверх TLS (при `--tls`/`--https`);
- `http_client_h2_tls_sequential` / `http_client_h2_tls_concurrent` — HTTP/2 over TLS через ALPN `h2` (отдельная TLS-группа, при `--tls`);
- `http_client_curl_multi_concurrent` / `http_client_curl_multi_tls_concurrent` / `http_client_openswoole_concurrent` — сравнение с альтернативными клиентами при `--competitors` (если доступны ext-curl/openswoole).

Опции: `--quick`, `--mode=quick|full`, `--h2c`, `--tls`/`--https`, `--competitors`, `--requests` (20000; quick 5000), `--concurrency` (50; quick 20), `--warmup` (100; quick 50), `--repeats` (3 quick / 5 full), `--port` (9311), `--require-quiet`. Отчёт атомарно пишется в `benchmarks/results/http-client-latest.json` и `http-client-run-<run_id>.json`.

Оптимизации клиента, давшие основной прирост на этом бенчмарке: постоянный read-watcher на соединение вместо регистрации/снятия watcher на каждый запрос, один общий `TimeoutManager` с единственным таймером на ближайший дедлайн вместо таймера и `CancellationSource` на каждый запрос, offset-буфер чтения без `substr` на каждой строке заголовка, быстрый разбор ответа без regex, предвалидированные дефолтные заголовки, пул с ленивой очисткой idle-соединений и лимитом 64 на origin, TCP_NODELAY на клиентском сокете и переиспользуемая корутина для синхронного пути вне корутины.

## HTTP/2 сервер и клиент

Запуск:

```bash
make bench-http2
make bench-http2-quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-http2.php --quick
```

`bin/run-http2.php` поднимает реальный `Renesans\Http\HttpServer` в отдельном процессе (`bin/servers/http/renesans.php --mode=push`) и гоняет `Renesans\Http\Client\HttpClient` с `h2c: true` (prior knowledge). При `--tls` поднимается второй TLS-сервер на `port+1` с ALPN `h2` и выполняются отдельные TLS-сценарии. В каждом запросе проверяются статус `200`, версия протокола и (для TLS/ALPN) транспорт; успешные запросы считаются отдельно от попыток/ошибок, `ops_per_sec` — только по успешным; ошибки попадают в `warnings` и дают код возврата `1`. Каждый сценарий выполняется 3 (quick) или 5 (full) повторов с warmup.

- `http2_sequential`, `http2_concurrent` — h2c sequential/`--concurrency` multiplexed streams;
- `http2_multiplex` — запросы к `/multiplex`: серверный handler уступает управление на 5 мс и возвращает `X-Streams-At-Start`; поле `max_streams_at_start` должно достигать хотя бы половины заданной конкурентности, иначе предупреждение;
- `http2_push` — запросы к `/index`, сервер отдаёт `PUSH_PROMISE` для `/asset`; обработка и ожидание push-ответов **входит в измеряемое время** (`push_wait_seconds`, `push_timing_included=true`), проверяются протокол/статус/тело каждого push-ответа;
- `http2_tls_sequential`, `http2_tls_concurrent`, `http2_multiplex_tls` — HTTP/2 over TLS (ALPN), отдельная TLS-группа с собственными порогами (при `--tls`).

Опции: `--quick`, `--mode=quick|full`, `--requests` (5000; quick — 2000), `--concurrency` (50; quick — 10), `--warmup` (100; quick — 20), `--repeats` (3/5), `--tls`, `--port` (9321), `--require-quiet`. Отчёт атомарно пишется в `benchmarks/results/http2-latest.json` и `http2-run-<run_id>.json`; серверы останавливаются через `SIGTERM`/`SIGKILL` в `finally`.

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

Опции: `--quick`, `--mode=quick|full`, `--requests` (3000; quick — 400), `--warmup` (100; quick — 20), `--repeats` (3 quick / 5 full), `--cache-work` (1000; quick — 200), `--port` (9331), `--require-quiet`. Каждый сценарий выполняется 3/5 повторов с медианой/stdev/min/max и p50/p99; `ops_per_sec` считается только по успешным ответам. Отчёт атомарно пишется в `benchmarks/results/http-features-latest.json` и `http-features-run-<run_id>.json`.

## Бенчмарки пакетов

Запуск (требуется поднятый основной стек `make up`, bench-контейнер подключён к сети `renesans` и видит `postgres`, `mysql`, `mongo`, `redis`, `qdrant`, `manticore` по именам):

```bash
make bench-packages
make bench-packages-quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-packages.php --quick
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/run-packages.php --only=database,orm --quick
```

`bin/run-packages.php` по очереди запускает скрипты `bin/packages/*.php` (каждый поддерживает `--quick`), собирает JSON-строки замеров и пишет `benchmarks/results/packages-latest.json` и копию `packages-run-<run_id>.json` атомарно (tempnam+rename под lock). Полный отчёт обновляет только запуск без `--only`; частичный запуск `--only=a,b` пишет `packages-a-b-latest.json` и `packages-a-b-run-<run_id>.json` (с `config.partial=true` и `config.only`) и никогда не затирает полный `packages-latest.json`. Дочерние скрипты запускаются через `PhpCommand` с Docker-профилем (`opcache.enable_cli=1`, `opcache.jit=tracing`, `jit_buffer_size=128M`, `memory_limit=-1`; переопределяется `BENCH_PHP_FLAGS`); timeout 240s quick / 420s full. 29 скриптов (включая webhooks) используют общий `Renesans\Benchmarks\BenchmarkRunner` (warmup, 3 раунда quick / 5 full, медиана ops/sec, stdev/CV, min/max, суммарная длительность, per-case `peak_delta_bytes`), 8 особых (`search`, `quic`, `database`, `mongodb`, `orm`, `redis_cache`, `validation_serializer`, `webauthn_redis`) подключены через адаптеры/общий helper и также публикуют `rounds/repeats/stdev_percent/min_ops_per_sec/max_ops_per_sec/warmup_*/mode/quick` (и p99 там, где измеряются latency). Бюджет остаётся суммарным: 0.12 с quick / 0.4 с full на бенчмарк, разделённый между раундами. Особые adapter-скрипты (`database`, `mongodb`, `orm`, `redis_cache`), чьи замеры выполняются одним проходом внутри процесса, при запуске через `run-packages.php` автоматически перезапускаются как независимые процессы 3 раза (quick) или 5 раз (full); записи агрегируются реальной медианой/stdev/CV/min/max (`rounds/repeats`, `repeatable=true`, `synthetic_rounds=false`, `single_run=false`). При прямом запуске такого скрипта без повторов `BenchmarkRunner::adapterRecord()` не фабрикует одинаковые rounds: запись честно помечается `repeatable=false`, `single_run=true`, `rounds=repeats=1`, `stdev_percent=null`, `synthetic_rounds=false`; гейт считает это `WARN` (`__report_single_run__`), а `synthetic_rounds=true` или `rounds>1` без числового `stdev_percent` — `FAIL`. Каждый пакетный скрипт работает в отдельном процессе с изолированными временными каталогами/именами файлов. Группы соответствуют файлам `bin/packages/*.php`:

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
- `mailer`, `testing` — MIME/DKIM/SMTP, TestClient/response/FakeHttpClient/MailerTester;
- `webhooks` — WebhookSigner sign/verify, WebhookDispatcher dispatch, JsonFileWebhookDeliveryStore find/save.

Группы, которым нужны внешние сервисы (`redis`, `postgres`, `mysql`, `mongo`), подключаются к сети `renesans`; при недоступном сервисе записи помечаются `skipped` с причиной и не валят остальные группы.

## Расширенные сценарии (`run-extended.php`)

```bash
php benchmarks/bin/run-extended.php --quick
php benchmarks/bin/run-extended.php --mode=full --repeats=5
```

`bin/run-extended.php` пишет `benchmarks/results/extended-latest.json` атомарно (с теми же
метаданными окружения/run_id) и покрывает:

- `quic_udp_handshake` — реальный QUIC handshake через UDP loopback (`QuicServer`/`QuicClient`
  с самоподписанным сертификатом), p50/p99;
- `quic_udp_http3_request` — реальный HTTP/3 request/response через UDP loopback, p50/p99;
- `ws_hub_broadcast` — `WebSocketHub::broadcastRaw` fan-out на 50/100 соединений (доставленные
  сообщения/с, p50/p99; `HubOptions(allowAnonymous: true)`);
- `http_streaming_chunked` — chunked HTTP streaming (2 MiB, 16 KiB чанки) с обработкой
  partial-write/backpressure, байт/с и p50/p99 на чанк. Сервер:
  `bin/servers/http/stream-server.php`.

Пороги расширенной группы заданы в `thresholds.json` (`extended-latest.json`, с
`allow_missing`/`allow_skipped` для локального запуска без расширенного прогона).
Multi-worker и soak-режим: используйте `run-servers.php`/`run-all.php` с `--repeats=5` и
увеличенным `--duration`/`--ws-duration` (soak), а для нескольких воркеров —
конфигурацию `worker_num`/`count` в соответствующих серверных фикстурах (сравнение с
one-worker Renesans помечается отдельной группой); длительные прогоны запускайте на тихом
выделенном runner, результат — артефакт CI с `run_id` и `git_commit`.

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
php benchmarks/bin/compare-benchmarks.php --self-test
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/check-thresholds.php --quick
```

Сравнение с baseline (медиана ops/sec, p99, CV/stdev, относительная деградация):

```bash
php benchmarks/bin/compare-benchmarks.php \
  --baseline=benchmarks/baseline \
  --current=benchmarks/results \
  --degradation-percent=30 \
  --p99-regression-percent=100 \
  --cv-max-percent=50 \
  --json
```

`compare-benchmarks.php` возвращает `SKIPPED` (exit 0), если baseline ещё не сформирован;
`FAIL` (exit 1) — только при относительной деградации median ops/sec/p99 сверх порогов на
нешумном отчёте; `WARN` — высокий CV/stdev, шумный хост, несовпадение режима отчётов или
недоступные метрики. Baseline-каталог `benchmarks/baseline/` игнорируется git.

Режим `quick`/`full` определяется по метаданным каждого отчёта (`config.mode`/`config.quick`),
а не внешним `--quick`: флаг `--quick` оставлен только как legacy override для старых отчётов
без метаданных (с предупреждением/`WARN`), на отчёты с метаданными он не влияет и выводит
предупреждение. Параметры отчёта сверяются с заявленным режимом (`duration`/`requests`/
`connections`/`warmup` и т.п.); несоответствие — `FAIL`. Старые отчёты без метаданных режима
проверяются по full-порогам с `WARN`, чтобы не получить ложнозелёный результат.

Проверяются отчёты `latest.json`, `packages-latest.json`, `http2-latest.json`,
`http-features-latest.json`, `http-client-latest.json`, `servers-latest.json`; каждый порог
обязан содержать `min_ops_per_sec` и `quick_min_ops_per_sec` (валидация конфигурации), а также
может задавать `runtime`, `group`, `max_errors`, `max_memory_peak_bytes` (per-case лимит),
`max_rtt_p99_ms` (алиасы `max_p99_ms`/`rtt_p99_ms`/`p99_ms`), `quick_max_rtt_p99_ms`
(отдельный quick-лимит p99 при строгом full), `max_stdev_percent` (FAIL при нестабильном
измерении), `allow_missing`, `allow_skipped`, `warn_only`. Для memory-проверки при наличии
используется per-case `peak_delta_bytes`, иначе
`memory_peak_bytes`. Любой непустой `warnings` (верхнего уровня или записи), `non_2xx` и
`socket_errors` даёт `FAIL`. Для записей, где ошибки возможны (`wrk`, HTTP/WS/HTTP-клиент),
отсутствие или некорректность поля `errors` — `FAIL` (`ошибки неизвестны`), а не вакуумный `0`;
`wrk`-раннеры пишут `errors` как сумму `non_2xx`, socket-ошибок и ошибок Lua-валидации
статуса/тела ответа (`bin/wrk-validate.lua`). Методическая валидация: недостаточные `rounds`
(<3 quick / <5 full), расхождение `mode/quick` записи и отчёта, `synthetic_rounds=true`,
`rounds > 1` без числового `stdev_percent`, `opcache_jit_on=false`/`disable` — `FAIL`; шумный
хост (`__report_noisy__`), высокий `stdev_percent > 25%`, явно размеченные одиночные замеры
(`repeatable=false`/`single_run=true`, rounds=1, stdev=null), неполные legacy-метаданные/
отсутствие `rounds` — `WARN`, не ломающие legacy-отчёты.

Политика шумных отчётов: если отчёт помечен `noisy=true` или `load_per_cpu` не ниже порога
(по умолчанию 0.3), нарушения порогов `ops_per_sec`/`requests_per_sec`, p99 и
`max_stdev_percent` дают `WARN` («понижено до WARN: шумный хост»), а не `FAIL`; отчёт также
получает `__report_noisy__` WARN. Флаг `--fail-on-noisy` отключает это понижение и сохраняет
жёсткий `FAIL` (для dedicated runner'ов). На нормальном хосте нарушения throughput/p99 —
`FAIL`, в том числе при `stdev_percent > 25%`: высокий stdev остаётся только
`WARN`-предупреждением (`__report_stdev__`), а явный `max_stdev_percent` — `FAIL`. Никогда не
понижаются и всегда дают `FAIL`: `errors`/`non_2xx`/`socket_errors`, отсутствие или
некорректность `errors`, `warnings`/`failures`/`leftover_servers`, `memory_peak_bytes` сверх
лимита, отсутствие обязательных записей/сервисов (`--require-services`), отсутствие метрик,
неверный `mode`/`quick`, недостаточные `rounds`, `synthetic_rounds`, JIT off, несоответствие
параметров режима. Legacy-отчёт без метаданных не получает шумного понижения и проверяется
по full-порогам. Статусы: `PASS`, `WARN`,
`MISSING` (разрешённые отсутствующие/пропущенные записи), `FAIL`; код возврата `0` при
отсутствии `FAIL`, иначе `1`. `--require-services` (или `CI_REQUIRE_BENCH_SERVICES=1`) в CI
запрещает `skipped`/`missing` для сервисных групп (Redis/БД/поиск), превращая недоступный
сервис из `MISSING` в `FAIL`.

Частичный отчёт `packages-<only>-latest.json` можно передать явно через `--file=...`: скрипт
сопоставляет его с порогами `packages-latest.json`, но проверяет только группы из
`config.only` (остальные группы не считаются отсутствующими). Полные прогоны по-прежнему
требуют все обязательные записи. `--self-test` прогоняет встроенные сценарии: режимы
quick/full и параметры отчётов, legacy fallback, warnings/`non_2xx`/`socket_errors`,
отсутствие `errors` у `wrk`, ошибки HTTP-клиента, partial, `allow_skipped`/`allow_missing`,
failures, синтетическую деградацию −25%/−50%, p99-порог, `quick_max_rtt_p99_ms`,
`max_stdev_percent`, недостаточные повторы, JIT off, шумный хост (WARN), обязательность
`quick_min_ops_per_sec`, а также шумный отчёт с нарушением порога (WARN), `--fail-on-noisy`
(FAIL), жёсткие ошибки/методику/память/сервисы на шумном отчёте (FAIL) и ops-нарушение на
нормальном хосте при `stdev > 25%` (FAIL).

Покрытие порогов: все 612 записей `packages-latest.json` (включая `oauth2_redis`,
`two_factor_redis`, `webauthn_redis`, `search`, `auth_storage`, `auth_production`,
`oauth2_advanced`, `database`, `mongodb`, `queue`, `orm` и др.), каждый порог имеет
`quick_min_ops_per_sec` и per-case `max_memory_peak_bytes` (64 MiB для `quic`, 128 MiB для
детерминированных in-process групп, 256 MiB для шумных/сетевых); для записей с p99 заданы
`max_rtt_p99_ms` (57 пакетных записей + HTTP/WS/HTTP2/event-loop). Сервисные записи в
`thresholds.json` помечены `allow_skipped`/`allow_missing` — локально без сервисов они дают
`MISSING`, но в CI с `--require-services` обязательны. Пороги откалиброваны от медианы
тихих прогонов (`packages-1.json`, `packages-2.json` — актуальный код; `packages-run-20261223-*
` — для сервисных групп; `run-all-1..3`, `servers-20261217-*`, `http*-20261217-*`) с запасом
1.3–2.0× для детерминированных и 1.8–2.5× для шумных/сетевых метрик; `quick_min_ops_per_sec`
= 0.85× full (для `latest`/`servers` quick понижен отдельно с учётом уменьшенных итераций и
floor таймеров). Шумные прогоны (`packages-3.json`, load≈34) в калибровку не брались.
Для shared CI runner quick-пороги дополнительно откалиброваны от CI-медиан с запасом
1.45–1.8× (0.55–0.69 от медианы; таблица и обоснование — в `THRESHOLDS.md`, раздел
«Калибровка quick-порогов для shared CI runner»), при этом full-пороги остаются строгими.
Абсолютные пороги зависят от CPU/хоста shared runner'ов (в трёх подряд CI-прогонах были
Xeon Platinum, Xeon 6975P-C и EPYC 7763; разница HTTP-метрик достигала 1.4–2.9×), поэтому на
шумном отчёте нарушения порогов понижаются до `WARN`, а строгий `FAIL` по абсолютным порогам
применяется на нормальном/выделенном хосте (или с `--fail-on-noisy`); подробный разбор
`52934923075` — в `THRESHOLDS.md`.

В `.github/workflows/ci.yml` job `thresholds-check` на каждый push/PR (и `workflow_dispatch`)
поднимает основной стек и benchmark-образ, прогоняет `run-micro.php --self-test`,
`check-thresholds.php --self-test`, `run-extended.php --self-test`,
`compare-benchmarks.php --self-test`, выполняет quick-прогоны всех групп бенчмарков
(`run-http2.php --tls`, `run-http-features.php`, `run-http-client.php --h2c --tls --competitors`,
`run-servers.php`, `run-all.php`, `run-extended.php`, `run-packages.php`) и затем
`check-thresholds.php --require-services` по свежим отчётам. Отчёты
`benchmarks/results/*-latest.json` и манифесты в git не хранятся и загружаются артефактом
`benchmark-reports` вместе с `run_id`/`git_commit`; при падении любого прогона job падает.

Отдельный workflow `.github/workflows/benchmarks-nightly.yml` (schedule `0 3 * * *` и
`workflow_dispatch` с выбором `full`/`quick`) запускает full-прогоны на
`vars.BENCHMARK_RUNNER || ubuntu-latest` (можно указать выделенный тихий self-hosted runner и
`vars.BENCH_MAX_LOAD_PER_CPU`), поднимает сервисы с тестовыми `.env`-секретами, сохраняет
отчёты артефактом `benchmark-nightly-reports`, восстанавливает/сохраняет baseline в
`benchmarks/baseline/` через кэш и сравнивает `compare-benchmarks.php` median ops/sec
(`--degradation-percent=30`), p99 (`--p99-regression-percent=100`) и CV/stdev
(`--cv-max-percent=50`). Первый прогон без baseline завершается `SKIPPED` (exit 0); на шумном
хосте (`noisy=true` по метаданным) деградация понижается до `WARN` (если не передан
`--fail-on-noisy`), чтобы не давать ложный красный на общем runner; обычный CI quick не
блокируется. Self-tests также доступны как `composer self-test` в `benchmarks/`.

## Как обеспечена сопоставимость

- Одинаковые задержки и одинаковое число операций для всех рантаймов; единицы измерения пересчитаны под API (`ms` у OpenSwoole, `s` у PHP-циклов).
- Тело колбэка во всех таймерных и defer-замерах одно и то же (`$fired++`); ни один рантайм не останавливает цикл вручную — все четыре выходят, когда очередь пуста, как выходит `OpenSwoole\Event::wait()`.
- Колбэки создаются по одному на операцию внутри измеряемого цикла, так что стоимость замыкания входит в результат одинаково для всех.
- Проверка `cancel` у Renesans вынесена до `hrtime(true)`, чтобы служебный `method_exists()` не оплачивался каждой операцией.
- Все четыре TCP-сервера фреймят запрос одинаково: держат буфер на соединение, отвечают ровно один раз на каждый завершённый `\r\n\r\n`, не отвечают на неполный запрос и дописывают остаток ответа через `onWritable` (у Workerman и OpenSwoole это делает их собственный сокет-слой). Без этого сервер, отвечавший «один ответ на чанк», измерял бы другой протокол.
- Серверы слушают только `127.0.0.1`, параметры `wrk` (`--threads`, `--connections`, `--duration`, `--warmup`, `--repeats`) одинаковы для всех, `Connection: keep-alive`. TCP_NODELAY включён у OpenSwoole/Workerman/ReactPHP/Amp HTTP; raw TCP-фикстуры Renesans/Revolt и pingpong используют PHP stream-сокеты без явного `tcp_nodelay` (это честно отражено в методике и не скрывается).
- `run-all.php` и `run-servers.php` запускают `wrk` через общий `WrkBenchmark` с Lua-валидатором `bin/wrk-validate.lua` (статус 200, непустое тело и ожидаемое тело `OK`/JSON), default warmup 2s (quick) / 3s (full), 3/5 повторов, медианой/stdev/min/max ops/sec и p50/p99. Разбор вывода: `requests_completed`, перцентили `latency_p*_ms`, `non_2xx`, `socket_errors`, `validation_errors` и суммарное `errors`; любой сигнал ошибки даёт warning и `FAIL` в гейте.
- После каждого сервера родитель ждёт его завершения и сравнивает список процессов в `/proc`: оставшийся сервер — это `WARN` и код возврата 1.
- Все замеры используют `hrtime(true)`; цикл и таймеры прогреваются; в `run-all` каждый микробенчмарк выполняется 3/5 отдельными дочерними процессами с отдельным уменьшенным warmup, агрегируется медианой/stdev/min/max.

## Методология и честные оговорки

- Все рантаймы работают на одном и том же PHP 8.6 (CLI NTS, официальный образ `php:8.6-cli`) в одном контейнере, opcache CLI включён, tracing JIT включён (128M) для всех рантаймов. Локальные раннеры применяют тот же профиль к дочерним процессам (`PhpCommand`), для прямых `run-micro.php`/in-process HTTP-раннеров передавайте `-d` флаги профиля (см. выше).
- Пакетные бенчмарки используют общий `BenchmarkRunner`: warmup, 3 раунда в quick и 5 в full, суммарный бюджет 0.12/0.4 с, медиана ops/sec, stdev/CV, min/max, суммарная длительность, per-case `peak_delta_bytes`; в `packages-latest.json` фиксируются `config.quick`/`config.mode`, `config.partial`/`config.only`, полные метаданные окружения и `run_id`. Пороги откалиброваны от медиан тихих прогонов с запасом 1.3–2.0× (детерминированные) и 1.8–2.5× (шумные); `quick_min_ops_per_sec` = 0.85× full, кроме `latest`/`servers`, где quick понижен из-за меньших итераций/floor. Шумные прогоны в калибровку не включались (`packages-3.json` load≈34 исключён).
- `run-micro.php` измеряет CPU-время (`getrusage`) и wall-время, медиану/stdev/min/max по 3/5 раундам; для чётного числа раундов медиана — среднее двух центральных значений (проверяется `--self-test`, там же проверяются helper `BenchmarkRunner`, `WrkBenchmark::parse`, `Environment::capture`, `QuicBench`). `packages/quic.php` пробрасывает `--mode` и сохраняет все поля `run-micro`. Пиковая память сбрасывается на каждый кейс (`memory_reset_peak_usage`), `baseline_mb`/`peak_delta_mb`/`peak_delta_bytes` показывают вклад именно кейса.
- Быстрые (`--quick`) прогоны уменьшают число операций/длительность (`run-all`, `run-servers`, HTTP-раннеры), но всегда делают ≥3 повтора; full — ≥5. Quick-режим ловит грубые регрессии/функциональные поломки, точные сравнения — на full-прогоне.
- Сервисные группы (PostgreSQL/MySQL/MongoDB/Redis/Qdrant/Manticore) при недоступном сервисе помечают записи `skipped` с причиной; локально такие записи в порогах отмечены `allow_skipped`/`allow_missing` и дают `MISSING`, а не `FAIL`. В CI с `--require-services` (и `CI_REQUIRE_BENCH_SERVICES=1`) пропуск/отсутствие сервисных записей — `FAIL`. Все группы, включая `oauth2_redis`, `webauthn_redis`, `two_factor_redis`, покрыты порогами.
- `run-micro.php`/`packages/quic.php` `peak_mb` после сброса включает базовую память процесса (данные предыдущих кейсов в режиме `all`); для абсолютных замеров памяти запускайте кейс отдельно. Пакетные записи содержат `peak_delta_bytes` и `memory_peak_bytes`; в `thresholds.json` заданы per-case лимиты (64 MiB `quic`, 128/256 MiB для остальных групп).
- Пороги и отчёты не заменяют профилирование: на шумном хосте абсолютные значения зависят от CPU и фоновой нагрузки; перед выводом о регрессии сверяйте `environment.load_average_start/end`, `load_per_cpu`, `noisy`, `cpu_model`, `opcache_jit_on`, `rounds/stdev_percent`, повторяйте замер на тихом хосте и используйте CPU-время микро/матричных замеров. Шумный отчёт помечается `noisy=true`; в гейте нарушения throughput/p99/`max_stdev_percent` на нём дают `WARN` (без `--fail-on-noisy`), но ошибки/методика/данные/сервисы/memory остаются `FAIL`; на нормальном хосте ops/p99-нарушения остаются `FAIL` даже при `stdev > 25%`. `--require-quiet` запрещает запуск.
- OpenSwoole — нативное C-расширение, Workerman — PHP-фреймворк поверх Revolt-цикла, Revolt — PHP event loop; это разные по природе реализации, и цифры отражают именно их.
- `timer` публикует и raw `ops_per_sec` (включает ~100 мс idle floor), и раздельные `schedule_seconds`/`drain_seconds`, `schedule_ops_per_sec`, `drain_ops_per_sec`, `floor_adjusted_ops_per_sec`; при `--timer-ops=20000` floor доминирует, поэтому quick-порог учитывает это отдельно.
- Замеры `timer` для OpenSwoole ограничены миллисекундной гранулярностью API: `0.001 с` и `1 мс` номинально равны, но дрейф внутри миллисекунды у PHP-циклов больше.
- `Workerman\Timer::add(0.0, ...)` в `defer` — это таймер, а не очередь отложенных колбэков (`mechanism=timer_zero_delay`, `defer_equivalent=false`).
- `coroutine` использует разные механики (Revolt — ручной Fiber+defer baseline, Workerman — Fiber coroutine suspend/resume, OpenSwoole — native C coroutine sleep(0), Renesans — async()+delay(0) queue); поля `mechanism` и `semantics_normalized=false` явно размечают это.
- `tcp_echo` и `pingpong` измеряют связку «рантайм + PHP stream/socket I/O + loopback» в одном контейнере; `wrk` и серверы пиннятся на разные CPU через `taskset` (если доступен), но абсолютные значения зависят от машины и фоновой нагрузки. Нагрузка идёт на `127.0.0.1` внутри контейнера, без внешних прокси; TLS проверяется отдельными сценариями HTTP-клиента/HTTP2.
- Эхо-серверы намеренно не соблюдают `Connection: close` (соединение закрывает клиент) и не разбирают HTTP полностью: считается только диспетчизация цикла на фиксированном ответе.
- `--warmup` по умолчанию 2s (quick) / 3s (full); `--warmup=0` отключает прогревочный проход. Прогрев выполняется и в `run-all`, и в `run-servers`, и в HTTP-раннерах.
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
- **HTTP/1.1 framework** — две честные таблицы по полю `framework_stack`/`comparable_framework`: полный `Router` + PSR-15 middleware + JSON-ответ у Renesans и Amp (`comparable_framework=true`), и минимальная проверка пути + заголовок `X-Middleware: 1` у OpenSwoole/Workerman/Revolt/ReactPHP/RoadRunner/FrankenPHP (`comparable_framework=false`, `protocol_group=http_framework_minimal_competitors`). Не сравнивайте напрямую метрики разных таблиц.
- **WebSocket echo** — серверы `renesans/websocket` (поверх `HttpServer` + `WebSocketServer`), `OpenSwoole\WebSocket\Server`, Workerman WebSocket Worker и `amphp/websocket-server` (`Rfc6455Acceptor`, rate limit и heartbeat отключены для чистого echo). Два загрузчика: `bin/ws-load-openswoole.php` (OpenSwoole Coroutine HTTP/WebSocket client, помечается `client_independent=true`) и `bin/ws-load-renesans.php` (собственный `WebSocketClient`, `client_independent=false`, отдельный сценарий `ws_echo_client_server_self`, а не «независимый»). По умолчанию quick: 50 клиентов × 5s на раунд × 3 раунда; full: 100 клиентов × 10s × 5 раундов (или legacy-режим фиксированных сообщений при `--ws-duration=0`). Считаются messages/s, RTT avg/p50/p99, `rounds/repeats/stdev_percent/min/max`, `warmup_iterations` и ошибки. ReactPHP, RoadRunner и FrankenPHP помечаются `skipped` с причиной.
- **Raw TCP echo** — низкоуровневые серверы `bin/servers/{renesans,revolt,workerman,openswoole,amphp,reactphp}.php` под `wrk` (с warmup, 3/5 повторами и Lua-валидацией `OK`), для базовой линии event-loop; RoadRunner и FrankenPHP (Go/Caddy HTTP-серверы) помечаются `skipped`.

Все серверы запускаются в одном benchmark-образе PHP 8.6 с tracing JIT, с одним PHP-процессом/воркером (`worker_num=1`, `count=1` у Workerman/OpenSwoole, `num_workers: 1` у RoadRunner, `num 1` у FrankenPHP; RoadRunner worker запускается через `PhpCommand` с тем же PHP и флагами профиля), параметры `wrk` и число клиентов WebSocket одинаковы для всех участников. HTTP-серверы измеряются в группе `plaintext` (TLS — отдельная группа HTTP-клиента/HTTP2, см. выше); при несовместимом профиле/GLIBC FrankenPHP проверяется через `Runtime::frankenPhpWorks()` и исключается из сравнения с причиной, а не ломает отчёт. Отчёт атомарно пишется в `benchmarks/results/servers-latest.json` и `servers-<run_id>.json` с полными метаданными окружения, `run_id`, `git_commit` и `protocol_group_note`; runner проверяет отсутствие оставшихся процессов серверов.

Честные оговорки:

- OpenSwoole парсит HTTP/1.1 и WebSocket-кадры в C, а Renesans/Workerman/Amp/ReactPHP/RoadRunner worker делают это на PHP; поэтому на `http_*` OpenSwoole быстрее, а raw Revolt без HTTP-фреймворка показывает верхнюю границу чистого цикла.
- RoadRunner — это Go HTTP-сервер + один PHP worker через Goridge, FrankenPHP — Caddy со встроенным PHP 8.6 в worker mode; их архитектура отличается от in-process event-loop серверов, и цифры отражают связку целиком. У Amp и ReactPHP накладные расходы на PSR-7/Fiber/промежуточные слои выше, чем у минимальных встроенных API OpenSwoole/Workerman.
- WebSocket-замер с нашим клиентом (`ws_echo_renesans`) включает стоимость нашего же event-loop/клиента и потому ниже, чем с независимым C-клиентом OpenSwoole; для сравнения серверов ориентируйтесь в первую очередь на `ws_echo_openswoole`.
- HTTP-сервер Renesans проходит полный путь PSR-7/PSR-15 (парсер, `ServerRequest`, middleware, сериализатор), тогда как конкуренты в этом бенчмарке используют минимальные встроенные API.
