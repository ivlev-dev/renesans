# Пороговые проверки производительности

`benchmarks/thresholds.json` задаёт минимальные абсолютные пороги для ключевых бенчмарков Renesans,
а `benchmarks/bin/check-thresholds.php` проверяет по ним JSON-отчёты из `benchmarks/results/`.
Скрипт не имеет зависимостей от Composer и работает на чистом PHP 8.6 (CLI).

## Как устроены пороги

```json
{
  "version": 2,
  "defaults": {
    "max_errors": 0,
    "allow_missing": false,
    "allow_skipped": false,
    "warn_only": false,
    "max_memory_peak_bytes": 268435456
  },
  "reports": {
    "packages-latest.json": [
      {
        "benchmark": "di_singleton_get",
        "group": "core",
        "min_ops_per_sec": 7000000,
        "quick_min_ops_per_sec": 5950000,
        "max_memory_peak_bytes": 134217728
      }
    ]
  }
}
```

Поля порога:

| Поле | Обязательно | Назначение |
|------|-------------|------------|
| `benchmark` | да | Имя записи в `records`/`results`/`benchmarks` отчёта |
| `min_ops_per_sec` | да | Минимальный throughput (`ops_per_sec`, для `wrk`/WS допускается `requests_per_sec`/`messages_per_sec`) |
| `quick_min_ops_per_sec` | да | Порог для отчёта с метаданными `config.quick=true`/`config.mode=quick`. Обязателен для каждого порога (валидация конфигурации `FAIL` при отсутствии). Для пакетных записей = 0.85× full, для `http2`/`http-client`/`http-features` ≈0.8×, для `latest`/`servers` quick-порог понижен отдельно с учётом уменьшенных итераций, длительности и ~100 мс floor таймеров. |
| `runtime` | нет | Фильтр по полю `runtime` (нужен для `servers-latest.json`, где один `benchmark` встречается у разных серверов) |
| `group` | нет | Дополнительный фильтр по полю `group` (`packages-latest.json`) |
| `max_errors` | нет | Максимум `errors` в записи (по умолчанию `0`); `errors > max_errors` — провал. Для записей, где ошибки возможны (`tool=wrk`, HTTP/WS/HTTP-клиент), отсутствие или некорректность поля `errors` — провал (`ошибки неизвестны`), а не вакуумный `0` |
| `max_rtt_p99_ms` | нет | Максимум p99 задержки (алиасы `max_p99_ms`, `max_latency_p99_ms`, `rtt_p99_ms`, `p99_ms`). Запись обязана иметь `rtt_p99_ms`/`latency_p99_ms`/`p99_ms`, иначе `FAIL`. Задан для 57 пакетных записей с p99, всех HTTP/HTTP2/features/WS/tcp/pingpong записей. |
| `max_memory_peak_bytes` | нет | Per-case лимит памяти: при наличии проверяется `peak_delta_bytes` (прирост именно кейса), иначе `memory_peak_bytes`. В thresholds.json задан явно для всех 612 пакетных записей (64 MiB `quic`, 128 MiB детерминированные in-process, 256 MiB шумные/сетевые). |
| `allow_missing` | нет | Отсутствующая запись даёт `MISSING` и не валит проверку |
| `allow_skipped` | нет | Запись с `"skipped": true` (или элемент верхнеуровневого `skipped`) даёт `MISSING` и не валит проверку |
| `warn_only` | нет | Нарушение порога даёт `WARN` вместо `FAIL` |

Проверяемые отчёты:

- `latest.json` — микробенчмарки event loop/корутин (`timer`, `timer_cancel`, `defer`, `coroutine`, `tcp_echo`, `pingpong`);
- `packages-latest.json` — группы `core`, `database`, `orm`, `mongodb`, `redis_cache`, `search`, `validation_serializer`, `webdav`, `auth`, `auth_production`, `auth_storage`, `csrf`, `oauth2`, `oauth2_advanced` (in-process часть), `webauthn`, `two_factor`, `rate_limit`, `dev_server`, `event_loop`, `runtime_dev_server`, `observability`, `security`, `events`, `scheduler`, `queue`, `filesystem`, `encryption`, `translation`, `features`, `mailer`, `openapi`, `testing`, `quic`;
- `http2-latest.json` — `http2_sequential`, `http2_concurrent`, `http2_multiplex`, `http2_push`;
- `http-features-latest.json` — `compression_identity/gzip/zstd/brotli`, `cache_miss`, `cache_hit`;
- `http-client-latest.json` — `http_client_sequential/blocking/concurrent`, `http_client_h2c_sequential/concurrent`;
- `servers-latest.json` — Renesans-записи `http_basic`, `http_framework`, `ws_echo_openswoole`, `ws_echo_renesans`, `tcp_raw`;
- `extended-latest.json` — `quic_udp_handshake`, `quic_udp_http3_request`, `ws_hub_broadcast`, `http_streaming_chunked` (allow_missing для локальных прогонов).

Покрытие по группам и исключения:

- Порогами покрыты **все 612 записей** `packages-latest.json` (37 групп, включая `webhooks`), включая сервисные
  `oauth2_redis`, `webauthn_redis`, `two_factor_redis`, `search`, `database`, `mongodb`,
  `auth_storage`, `auth_production`, `oauth2_advanced`, `queue`, `scheduler`, `rate_limit`,
  `orm`, `redis_cache` и все in-process группы. У каждой записи есть `quick_min_ops_per_sec`
  и `max_memory_peak_bytes`; у 57 записей с p99 (network/SQLite/BSON/Redis/search/QUIC) —
  `max_rtt_p99_ms`.
- Сервисные записи (PostgreSQL/MySQL/Mongo/Redis/Qdrant/Manticore) помечены
  `allow_skipped: true` и `allow_missing: true`, чтобы локальный прогон без сервисов давал
  `MISSING`, а не `FAIL`. В CI используется `--require-services` (или
  `CI_REQUIRE_BENCH_SERVICES=1`): для сервисных групп `allow_skipped/allow_missing` игнорируются,
  и пропуск/отсутствие сервисной записи даёт `FAIL`. `dev_server_watcher_*` и
  `ws_echo_openswoole` остаются опциональными (inotify/OpenSwoole могут отсутствовать).
- HTTP-отчёты покрывают h2c и отдельные TLS-сценарии (`http2_tls_*`,
  `http_client_tls_*`, `http_client_h2_tls_*`) и конкурентов (`curl_multi`, `openswoole`
  как `allow_missing`); servers-latest — `http_basic`, `http_framework`,
  `ws_echo_openswoole`, `ws_echo_renesans`, `tcp_raw` с p99-порогами; latest.json — все 6
  записей с p99 для tcp_echo/pingpong.

Калибровка (обновлено 2026-12-30): пороги пересчитаны от медианы тихих прогонов —
`packages-1.json`/`packages-2.json` (актуальный код, load≈0.6), `packages-run-20261223-125823.json`
(full, load 4.38) и `130509.json` (quick, load 2.79) для сервисных групп, отсутствующих в
актуальных прогонах, `run-all-1..3.json` (full, load≈2.3 на 12 CPU), `servers-20261217-*`,
`http*-20261217-*` и audit-прогоны `http*-{1,2,3}.json`. Шумный `packages-3.json` (load≈34)
и прогоны с load/cpu >0.5 не использовались для занижения порогов. Запас:
`1.3–2.0×` для детерминированных CPU-метрик, `1.8–2.5×` для шумных/сетевых (CV учитывается);
`quick_min_ops_per_sec = 0.85×` full (кроме `latest`/`servers`, где quick-порог отдельно
учитывает уменьшенный объём операций и floor таймеров). p99-лимиты = `2.5×` медианы p99
соответствующего прогона (минимум 0.05–0.2 мс; для TLS — консервативно).

### Финальная пересъёмка и точечная перекалибровка 2026-12-30

После всех оптимизаций/фиксов выполнена финальная пересъёмка в Docker bench (`php:8.6.1`,
JIT tracing 128M) с повторами/warmup; отчёты `packages-latest.json` (613 записей, сервисные
группы реально пройдены через сеть `renesans_renesans`), `servers-latest.json`,
`http-client-latest.json`, `http2-latest.json`, `http-features-latest.json`,
`extended-latest.json`, `latest.json` и `run-micro.php` (QUIC/WebTransport/HPACK/router/cors/ip).
Хост был нестабильно шумным (load 1.3–9 на 12 CPU, часть прогонов `noisy=true`), поэтому для
калибровки использовались прогоны/повторы с низким CV и сопоставимые с предыдущими тихими
медианами; шумные одиночные выбросы не использовались для снижения порогов.

Причины точечных обновлений `thresholds.json`:

- `health_registry_run_all` (full 714110→150000, quick 607000→127500) и
  `health_readiness_handler` (338910→110000, 288080→93500): `HealthRegistry` получил
  обязательный таймаут-гард проверок (установка/снятие SIGALRM/pcntl handler на `runAll`),
  из-за чего реальные медианы стали ~237–253k и ~169–184k ops/s; новые пороги с запасом
  ~1.5–2× ниже свежих медиан.
- `odm_find_id_identity_map` (355590→135000, 302250→114750): identity map переведён на
  `WeakReference`/`WeakMap`, чтобы не держать документы сильными ссылками; бенчмарк теперь
  удерживает сильную ссылку на документ и реально измеряет hit identity map (~203–209k quick,
  p99 ~0.002 ms). p99-лимит 0.05 ms сохранён.
- `webdav_copy_file` (159880→70000, 135900→59500), `webdav_proppatch` (81130→50000,
  68960→42500), `webdav_put_file` (65090→45000, 55320→38250): после атомарного
  transfer/journal-фикса свежие медианы copy ~110–124k, proppatch ~62–74k, put ~57–73k ops/s;
  старые пороги были сняты с более быстрой до-фиксовой реализации.
- `auth_storage.sqlite.access_token_save_find_revoke_family` (2060→1300, 1750→1105) и
  `auth_storage.sqlite.refresh_token_save_find_rotate_revoke_family` (1090→800, 931→680):
  fail-closed tombstone семейства запрещает `save` в уже отозванное семейство, поэтому
  сценарий на каждый вызов использует свежий family-id (реальные full ~1887/1188, quick
  разброс 1452–2231/722–1364 ops/s); старый сценарий повторно использовал отозванное
  семейство и после фикса давал `FamilyRevokedException`.
- `dev_server_path_filter_construct` (165960→110000, 141070→93500): после добавленной
  валидации PathFilter свежая full-медиана ~170k ops/s (ранее ~290k).
- `http_client_curl_multi_tls_concurrent` (3000→350, 2400→280): бенчмарк `curl_multi`
  пересоздаёт multi-хэндл и соединения на каждый батч без keep-alive, TLS-handshake
  доминирует; реальные медианы 527–581 req/s (stdev 1–6%), старый порог 2400 был
  недостижим в этом сценарии.
- `auth_manager_authenticate_api_token` (162450→130000, 138080→110500): `AuthManager` теперь
  пишет аудит-событие на каждую успешную аутентификацию по API-токену (security-фикс); после
  ускорения `AuditEvent`/`SensitiveDataMasker` (`strcspn`/fast-path) медианы ~145–152k quick.
- `driver_find_one` p99 1.3866→2.5 ms: медианы p99 ~0.9–1.4 ms, старый лимит был лишь ~1.3×
  медианы; новый ~2.5× медианы по методике.
- p99: `tcp_echo` 2.5→5.0 ms (наблюдалось 2.56–2.73 ms), `tcp_raw` 1.015→6.0 ms
  (стабильно 2.45–2.53 ms, ~2.5× медианы p99); `ws_echo_openswoole` p99 оставлен 2.8113 ms
  (финальный прогон 1.835 ms проходит).

Сервисные группы теперь действительно выполняются: в `benchmarks/docker-compose.yml`
заданы внутренние host/port (`postgres:5432`, `mysql:3306`, `mongo:27017`, `redis:6379`)
вместо хостовых маппингов из `.env`; при прогоне без `--require-services` они дают PASS,
с `--require-services` пропуски/отсутствие сервисных записей запрещены и валят гейт.

Методическая валидация гейта:

- `__report_jit__` — `FAIL`, если в `environment.opcache_jit_on=false` или
  `opcache_jit=disable/off/0`;
- `__report_rounds__` — `FAIL` при `rounds < 3` в quick или `< 5` в full (если поле есть);
  для legacy-отчётов без поля `rounds` — `WARN`, не ломающий старые отчёты;
- `__report_synthetic_rounds__` / запись `synthetic_rounds=true` — `FAIL` (фабрикованные повторы
  запрещены); `rounds > 1` без числового `stdev_percent` — `FAIL` (`__report_stdev_missing__`);
- `__report_single_run__` — `WARN` для явно размеченных одиночных замеров
  (`repeatable=false`/`single_run=true`, `rounds=1`, `stdev_percent=null`): такие записи не
  считаются валидными повторами; `run-packages.php` для adapter-скриптов сам выполняет 3/5
  независимых перезапуска и агрегирует реальные median/stdev/min/max;
- `__report_noisy__` — `WARN` при `noisy=true` или `load_per_cpu >= 0.3`;
- `__report_stdev__` — `WARN` при `stdev_percent > 25%` в записи;
- `__report_environment__`/`__report_provenance__` — `WARN` для неполных legacy-метаданных
  (нет `sapi`/`zts` или `run_id`/`finished_at`);
- `mode`/`quick` записи должны совпадать с режимом отчёта, иначе `FAIL`.

`run-micro.php` для `quic` в quick делает 3 раунда (full — 5), медиана при чётном числе
раундов — среднее двух центральных значений; перед измерительным блоком
`memory_reset_peak_usage()` сбрасывает пик памяти (в JSON добавлены `baseline_mb`,
`peak_delta_mb`, `peak_delta_bytes`).

Пороги и Docker-профиль бенчмарков рассчитаны на `opcache.jit=tracing`,
`opcache.jit_buffer_size=128M`, `opcache.enable_cli=1` и `memory_limit=-1` (см.
`benchmarks/docker/php.ini`). Раннеры применяют этот профиль к дочерним процессам через
`Renesans\Benchmarks\PhpCommand` (переопределение — env `BENCH_PHP_FLAGS`, пустое значение
отключает флаги); для прямого `run-micro.php` и in-process HTTP-раннеров флаги нужно передать
самому процессу. Все новые пороги сняты/проверены на профиле `tracing`/128M. Проверка профиля:

```bash
PHP_BENCH="php -d memory_limit=-1 -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=128M"
$PHP_BENCH benchmarks/bin/run-micro.php all --rounds=5
$PHP_BENCH benchmarks/bin/check-thresholds.php --quick
```

Частичные отчёты `packages-<only>-latest.json` (после `run-packages.php --only=...`) не
подменяют `packages-latest.json`. При явной передаче через
`--file=benchmarks/results/packages-<only>-latest.json` скрипт сопоставляет отчёт с порогами
`packages-latest.json` и проверяет только группы из `config.only` (если в отчёте
`config.partial=true`); остальные группы не считаются отсутствующими. Для полного отчёта
(`packages-latest.json`) все обязательные записи по-прежнему проверяются.

## Запуск

Из корня репозитория (скрипт сам находит `benchmarks/results` и `benchmarks/thresholds.json`
относительно своего расположения):

```bash
php benchmarks/bin/check-thresholds.php
php benchmarks/bin/check-thresholds.php --quick
docker compose exec -T php php benchmarks/bin/check-thresholds.php
```

Из benchmark-контейнера (рабочая директория `/app/benchmarks`):

```bash
docker compose -f benchmarks/docker-compose.yml run --rm bench php bin/check-thresholds.php --quick
```

Опции:

```text
--quick                Legacy override: quick-пороги только для отчётов без метаданных режима;
                       для отчётов с config.quick/config.mode игнорируется с предупреждением
--file=FILE            Проверить только указанный отчёт (можно повторять или через запятую)
--report-dir=DIR       Каталог с отчётами (по умолчанию benchmarks/results)
--thresholds=FILE      Файл порогов (по умолчанию benchmarks/thresholds.json)
--json                 Машиночитаемый JSON-вывод
--require-services     В CI запрещает skipped/missing для сервисных групп (Redis/БД/поиск)
--self-test            Встроенные проверки (режимы, ошибки/warnings, partial, allow_*, p99, rounds, JIT, noisy, деградация −25%/−50%)
--help, -h             Справка
```

## Режим отчёта, метаданные и ошибки

- Режим `quick`/`full` берётся из метаданных каждого отчёта отдельно: `config.mode`
  (`quick`/`full`), `config.quick` (`true`/`false`) или обоих полей одновременно. Если
  `config.quick` и `config.mode` противоречат друг другу или имеют неверный тип, это `FAIL`
  (`__report_mode__`).
- Параметры отчёта сверяются с заявленным режимом (`__report_mode_params__`): quick-отчёт не
  должен иметь full-параметры, а full-отчёт — quick-параметры. Проверяются определяющие
  параметры раннеров: `latest.json` — `duration`/`connections`/`timer_ops`/`defer_ops`/
  `coroutines`/`rounds`/`pingpong_requests` (quick: 2s/50/20000/100000/200/50/2000);
  `servers-latest.json` — `duration`/`connections`/`ws_clients`/`ws_messages` (quick:
  2s/50/20/100); `http-client-latest.json` — `requests`/`concurrency`/`warmup` (quick:
  5000/20/50); `http2-latest.json` — `requests`/`concurrency`/`warmup` (quick: 500/10/20);
  `http-features-latest.json` — `requests`/`warmup` (quick: 400/20). Несоответствие — `FAIL`.
- `--quick` больше не определяет режим отчётов с метаданными: для них он игнорируется с
  предупреждением и не меняет пороги. Для старых отчётов без `config.quick`/`config.mode`
  действует безопасный fallback — full-пороги и `WARN` (`__report_mode__`), чтобы отчёт не
  получил ложнозелёный результат по заниженным quick-порогам; явный legacy `--quick` для таких
  отчётов применяет quick-пороги, также с предупреждением/`WARN`.
- Любой непустой верхнеуровневый `warnings`, а также непустые `non_2xx` и `socket_errors`
  (верхнего уровня или записи) дают `FAIL`. Непустые `warnings` в записи также дают `FAIL`.
- `wrk`-записи (`latest.json`, `servers-latest.json`) теперь содержат поле `errors` (сумма
  `non_2xx` и socket-ошибок); для HTTP/WS/HTTP-клиент записей ошибки считает раннер. Отсутствие
  `errors` в записи, где ошибки возможны, трактуется как неизвестность и `FAIL`; для
  in-process микробенчмарков без сетевых ошибок поле не обязательно.
- `run-http-client.php` считает `ops_per_sec` только по успешным запросам (HTTP 200 и, для
  h2c, версия протокола 2.0), а попытки и ошибки публикует отдельно: `attempts`, `successful`,
  `total`, `errors`; RTT-перцентили строятся только по успешным запросам.

Примеры:

```bash
php benchmarks/bin/check-thresholds.php --file=packages-latest.json
php benchmarks/bin/check-thresholds.php --file=packages-latest.json,http2-latest.json --json
php benchmarks/bin/check-thresholds.php --file=benchmarks/results/packages-quic-latest.json --quick
php benchmarks/bin/check-thresholds.php --self-test
php benchmarks/bin/check-thresholds.php \
  --report-dir=benchmarks/results \
  --thresholds=benchmarks/thresholds.json
```

Статусы:

- `PASS` — все метрики в пределах порогов;
- `WARN` — нарушение при `warn_only: true`;
- `MISSING` — запись отсутствует или пропущена, но это разрешено `allow_missing`/`allow_skipped`;
- `FAIL` — `ops_per_sec < min`, `errors > max_errors`, отсутствие/некорректность `errors` там, где
  ошибки возможны, `warnings`/`non_2xx`/`socket_errors`/`validation_errors`, превышение
  `memory_peak_bytes` (per-case `peak_delta_bytes`), `rtt_p99_ms > max_rtt_p99_ms`, недостаточные
  `rounds`/расхождение mode записи, JIT off, несоответствие режима/параметров отчёта,
  обязательная запись отсутствует/пропущена (включая сервисные при `--require-services`), либо
  в отчёте непустые `failures`/`leftover_servers`.

Код возврата: `0` — нет `FAIL` (Warning/Missing не считаются провалом); `1` — есть `FAIL` или
ошибка конфигурации/чтения JSON/неизвестная опция.

## Как обновлять пороги

1. Запустите тихий прогон на актуальном `main` с профилем Docker (`opcache.jit=tracing`,
   128M; раннеры применяют его к дочерним процессам сами, `run-micro.php`/HTTP-раннеры — с
   флагами `PHP_BENCH`), фиксируя `environment.load_average_start/end`, `noisy` и `rounds/stdev`:
   ```bash
   make bench-packages-quick   # или run-packages.php --mode=full на тихом хосте
   make bench-http2-quick      # с --tls для TLS-сценариев
   make bench-http-features-quick
   make bench-http-client-quick # с --h2c --tls --competitors
   make bench-servers-quick
   make bench-quick
   ```
2. Проверьте новый отчёт самим гейтом (режим берётся из метаданных; `--quick` не нужен):
   ```bash
   php benchmarks/bin/check-thresholds.php
   php benchmarks/bin/check-thresholds.php --require-services
   ```
3. Калибруйте `min_ops_per_sec`/`quick_min_ops_per_sec` от медианы нескольких тихих прогонов
   с учётом CV: запас 1.3–2.0× для детерминированных CPU-кейсов, 1.8–2.5× для шумных/сетевых;
   p99-порог `max_rtt_p99_ms` — 2–3× медианы p99; memory — per-case `max_memory_peak_bytes` от
   `peak_delta_bytes` с запасом ≥2×. Не занижайте пороги по шумным прогонам (load/cpu >0.3):
   такие отчёты помечаются `noisy=true`/WARN и не годятся как baseline.
4. Каждый порог обязан иметь `min_ops_per_sec`, `quick_min_ops_per_sec` и
   `max_memory_peak_bytes`; для записей с p99 — `max_rtt_p99_ms`. Новые ключевые бенчмарки
   добавляйте в `reports.<файл>` с `benchmark` и, при неоднозначности, `runtime`/`group`.
5. Проверьте синтетику: `check-thresholds.php --self-test` (деградация −25%/−50%, p99, rounds,
   JIT off, noisy, отсутствие `quick_min_ops_per_sec`), и убедитесь, что гейт возвращает `0` на
   свежих тихих отчётах; приложите изменения порогов к PR.

## CI

В `.github/workflows/ci.yml` job `thresholds-check` выполняется на каждый push/PR и
`workflow_dispatch`: собирает основной и benchmark-образы, поднимает сервисы (Postgres, MySQL,
Mongo, Redis, Qdrant, Manticore), выполняет quick-прогоны всех групп бенчмарков
(`run-http2.php`, `run-http-features.php`, `run-http-client.php --h2c`, `run-servers.php`,
`run-all.php`, `run-packages.php`) и затем `check-thresholds.php --quick` по свежим отчётам. Каталог
`benchmarks/results/` в `.gitignore`, поэтому на чистом checkout отчёты генерируются job'ом, а не
берутся из репозитория; после прогона они публикуются артефактом `benchmark-reports` (включая
отчёты при падении). Порог не подменяется заглушкой: если обязательный отчёт или запись
отсутствует, `allow_missing=false` даёт `FAIL`.
