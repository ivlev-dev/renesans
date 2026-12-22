# Пороговые проверки производительности

`benchmarks/thresholds.json` задаёт минимальные абсолютные пороги для ключевых бенчмарков Renesans,
а `benchmarks/bin/check-thresholds.php` проверяет по ним JSON-отчёты из `benchmarks/results/`.
Скрипт не имеет зависимостей от Composer и работает на чистом PHP 8.6 (CLI).

## Как устроены пороги

```json
{
  "version": 1,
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
        "max_errors": 0,
        "max_memory_peak_bytes": 268435456,
        "allow_missing": false,
        "allow_skipped": false,
        "warn_only": false,
        "quick_min_ops_per_sec": 7000000,
        "runtime": null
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
| `quick_min_ops_per_sec` | нет | Альтернативный порог при запуске с `--quick` (если не задан — используется `min_ops_per_sec`); для `latest.json`/`servers-latest.json` задан консервативный quick-порог (≈50% full) из-за уменьшенных итераций/длительности, для `quic` — 50–75% full (3 раунда вместо 5), а для новых пакетных групп — ≈75% от консервативного `min_ops_per_sec` (quick-бюджет 0.12 с против 0.4 с даёт больше шума). Существующие пакетные пороги без `quick_min_ops_per_sec` используют `min_ops_per_sec` в обоих режимах. |
| `runtime` | нет | Фильтр по полю `runtime` (нужен для `servers-latest.json`, где один `benchmark` встречается у разных серверов) |
| `group` | нет | Дополнительный фильтр по полю `group` (`packages-latest.json`) |
| `max_errors` | нет | Максимум `errors` в записи (по умолчанию `0`); `errors > max_errors` — провал |
| `max_memory_peak_bytes` | нет | Максимум `memory_peak_bytes`, если поле есть в записи |
| `allow_missing` | нет | Отсутствующая запись даёт `MISSING` и не валит проверку |
| `allow_skipped` | нет | Запись с `"skipped": true` (или элемент верхнеуровневого `skipped`) даёт `MISSING` и не валит проверку |
| `warn_only` | нет | Нарушение порога даёт `WARN` вместо `FAIL` |

Проверяемые отчёты:

- `latest.json` — микробенчмарки event loop/корутин (`timer`, `timer_cancel`, `defer`, `coroutine`, `tcp_echo`, `pingpong`);
- `packages-latest.json` — группы `core`, `database`, `orm`, `mongodb`, `redis_cache`, `search`, `validation_serializer`, `webdav`, `auth`, `auth_production`, `auth_storage`, `csrf`, `oauth2`, `oauth2_advanced` (in-process часть), `webauthn`, `two_factor`, `rate_limit`, `dev_server`, `event_loop`, `runtime_dev_server`, `observability`, `security`, `events`, `scheduler`, `queue`, `filesystem`, `encryption`, `translation`, `features`, `mailer`, `openapi`, `testing`, `quic`;
- `http2-latest.json` — `http2_sequential`, `http2_concurrent`, `http2_multiplex`, `http2_push`;
- `http-features-latest.json` — `compression_identity/gzip/zstd/brotli`, `cache_miss`, `cache_hit`;
- `http-client-latest.json` — `http_client_sequential/blocking/concurrent`, `http_client_h2c_sequential/concurrent`;
- `servers-latest.json` — Renesans-записи `http_basic`, `http_framework`, `ws_echo_openswoole`, `ws_echo_renesans`, `tcp_raw`.

Покрытие по группам и исключения:

- Стабильные in-process группы покрыты порогами на все измеряемые записи (для `quic` — все 30 записей с лимитом памяти 64 MiB; для `oauth2`/`two_factor`/`webauthn`/`rate_limit`/`core` добавлены пороги на записи, которых раньше не было).
- Смешанные группы (`database`, `orm`, `mongodb`, `redis_cache`, `auth_production`, `auth_storage`, `queue`, `scheduler`, `rate_limit`, `oauth2_advanced`) проверяют in-process/SQLite/BSON/локальные записи; сервисные записи (PostgreSQL/MySQL/Mongo/Redis/Qdrant/Manticore) либо имеют пороги с `allow_skipped: true` и `allow_missing: true` (измеренная запись проверяется, отсутствующая/пропущенная даёт `MISSING`), либо не порогируются, если группа без сервиса целиком не генерирует достоверных замеров. Это исключает гарантированные `FAIL` на хосте без сервисов.
- Чисто сервисные группы `oauth2_redis`, `webauthn_redis`, `two_factor_redis` без `REDIS_PASSWORD`/Redis пропускаются целиком (одна запись `skipped`) и сознательно не входят в `thresholds.json`; их метрики доступны в отчёте при запуске в benchmark-compose с поднятыми сервисами.
- Шумные/зависящие от окружения записи `dev_server_watcher_*` и `runtime_dev_server` `dev_server_watcher_*` (inotify может отсутствовать в образе) допускают `skipped`/`missing`; процессные `dev_server_child_process_wait_short` и `mailer_smtp_transport_send` имеют низкие консервативные пороги (единицы ops/s).
- `search` (Qdrant/Manticore) и остальные сервисные записи используют существующие пороги с `allow_skipped`/`allow_missing`; при доступных сервисах измеренные значения проверяются.

Пороги подобраны консервативно: новые записи — 15–30% от минимума двух quick-прогонов
(0.12 с/бенчмарк) на 8-vCPU хосте с load average 5.6–9.0 (и отдельного медленного прогона
`filesystem`), с дополнительным запасом для кейсов с разбросом >1.5–2× и для медленных
процессных/сетевых кейсов; `quick_min_ops_per_sec` — 75% от этого значения. Существующие
пороги групп `core`/`validation_serializer`/`redis_cache`/`orm`/`auth`/`oauth2` и др. не
пересчитывались по нагруженному хосту: они сняты ранее на чистом хосте и в шумном окружении
могут давать ложные FAIL. Для медленных cryptographic-бенчмарков (Argon2id verify,
recovery-коды) запас больше. `dev_server_watcher_*` в текущих отчётах помечены `skipped` (в
benchmark-образе нет констант inotify), поэтому для них явно включены `allow_skipped` и
`allow_missing`; `ws_echo_openswoole` также допускает `skipped`/`missing`: OpenSwoole
опционален (`INSTALL_OPENSWOOLE=0`), а quick-клиент может отсутствовать без расширения.
Quick-профили `run-all.php` и `run-servers.php` уменьшают число операций/длительность, поэтому
для них добавлены отдельные `quick_min_ops_per_sec`; полные `min_ops_per_sec` сохранены без
изменений. `run-micro.php` для `quic` в quick делает 3 раунда (full — 5), медиана при чётном
числе раундов — среднее двух центральных значений; перед измерительным блоком
`memory_reset_peak_usage()` сбрасывает пик памяти (в JSON добавлены `baseline_mb` и
`peak_delta_mb`).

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
--quick                Использовать quick_min_ops_per_sec (если задан)
--file=FILE            Проверить только указанный отчёт (можно повторять или через запятую)
--report-dir=DIR       Каталог с отчётами (по умолчанию benchmarks/results)
--thresholds=FILE      Файл порогов (по умолчанию benchmarks/thresholds.json)
--json                 Машиночитаемый JSON-вывод
--self-test            Встроенные проверки (partial, quick, allow_skipped/allow_missing, failures)
--help, -h             Справка
```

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
- `FAIL` — `ops_per_sec < min`, `errors > max_errors`, `memory_peak_bytes > max_memory_peak_bytes`,
  обязательная запись отсутствует/пропущена, либо в отчёте непустые `failures`/`leftover_servers`.

Код возврата: `0` — нет `FAIL` (Warning/Missing не считаются провалом); `1` — есть `FAIL` или
ошибка конфигурации/чтения JSON/неизвестная опция.

## Как обновлять пороги

1. Запустите быстрый прогон на актуальном `main` с профилем Docker (`opcache.jit=tracing`,
   128M; раннеры применяют его к дочерним процессам сами, `run-micro.php`/HTTP-раннеры — с
   флагами `PHP_BENCH`):
   ```bash
   make bench-packages-quick
   make bench-http2-quick
   make bench-http-features-quick
   make bench-http-client-quick
   make bench-servers-quick
   make bench-quick
   ```
2. Проверьте новый отчёт на старых порогах:
   ```bash
   php benchmarks/bin/check-thresholds.php --quick
   ```
3. Для изменившихся бенчмарков обновите `min_ops_per_sec`/`quick_min_ops_per_sec` в
   `benchmarks/thresholds.json`, оставляя запас 40–60% от нового медианного/типичного результата
   на чистом хосте; при шумном хосте ориентируйтесь на минимум нескольких прогонов и
   `environment.load_average`, не калибруйте вслепую по одному прогону под нагрузкой. Не снижайте
   порог до значения, которое проходит только на самом быстром хосте: цель — ловить регрессии в
   2 раза и потери функциональности (ошибки, skipped, memory leak), а не микроколебания.
4. Новые ключевые бенчмарки добавляйте в `reports.<файл>` с указанием `benchmark` и, при
   неоднозначности, `runtime`/`group`.
5. Убедитесь, что `php benchmarks/bin/check-thresholds.php` возвращает `0` на обновлённых отчётах,
   и приложите изменения порогов к PR, где изменилась производительность.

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
