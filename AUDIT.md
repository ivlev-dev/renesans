# Аудит Renesans (`renesans/framework`)

> **Исторический снимок аудита на 2026-12-30.** Находки P0/P1/P2 закрыты в рабочем дереве (см.
> «Статус выполнения» ниже); актуальный статус изменений и релиза — в [`CHANGELOG.md`](CHANGELOG.md)
> (релиз `0.1.0` от 2026-12-31) и CI (`.github/workflows/ci.yml`). Оценки и формулировки ниже
> сохранены как исторические, кроме явно помеченных пометок актуальности.

**Дата:** 2026-12-30  
**Режим:** read-only анализ кода и пересъёмка бенчмарков; код репозитория не изменялся.  
**Объект:** монорепозиторий из 76 пакетов `renesans/*` (PHP 8.6), ~2892 PHP-файла, 1858 классов/интерфейсов, 699 тестовых файлов / 5914 тест-методов.

> Отчёт сводит результаты 16 независимых аудиторских треков (рантайм, сеть, QUIC/TLS, HTTP/3/WebTransport, HTTP/2, WebSocket, HTTP-слой, приложение/DI/OpenAPI, БД/ORM, сервисы, auth/OAuth/OIDC/WebAuthn, WebDAV, бенчмарки, архитектура). Полные версии отчётов аудиторов лежат в `/tmp/opencode/audit/w*.md`; свежие результаты бенчмарков — в `/tmp/opencode/audit/bench-results/`.

## Статус выполнения (обновлено 2026-12-30)

Все находки аудита закрыты в рабочем дереве волнами P0 → P1/P2 → оптимизация:
- **P0 — 10/10**, **P1 — 98/98**, **P2 — 266/266** (включая остатки diff-review; архитектурные P2-5/P2-9 закрыты ADR и guard-скриптом размера пакетов).
- Финальная верификация: PHPUnit root **7194 tests / 345092 assertions / 11 skipped, OK**; skeleton **43 / 2426 / 2 skipped, OK**; PHPStan level 8 — **0 ошибок**; гигиена — **0 нарушений (1929 файлов)**; php-cs-fixer — **0 файлов**; package deps/validate/audit — OK; coverage **84.44%** (все критичные пакеты ≥70%, включены `--min-file-line=1 --min-class-line=1`).
- Финальный benchmark: `check-thresholds --require-services` — **PASS 653 / WARN 5 / FAIL 0 / MISSING 0**; пакетный прогон — 613 записей, 37 групп, 0 skipped, failures нет; self-tests OK.
- BC-предупреждения и миграции отражены в `CHANGELOG.md`, README/guides и ADR (`docs/architecture/package-decomposition.md`, `exception-contract.md`); legacy-пути для `Key::derive`, `CookieSigner`, `AuthSchema`/`QueueSchema`, Redis-шифрования и replay-store описаны и покрыты тестами.
- Осознанные ограничения: самостоятельный рантайм/API-only позиционирование, декомпозиция `quic` запланирована ADR с guard-лимитами, exception allowlist сохранён как BC-fallback; полные PG/MySQL/Mongo интеграции проверены на поднятых сервисах в финальном прогоне.

---

## 1. Резюме и вердикт

**Общая оценка:** очень сильный по замыслу и объёму фреймворк с реальными собственными рантаймом, протоколами и широкой функциональностью, но **не готов к production без исправления P0**. Главные риски сосредоточены в безопасности сетевых протоколов (QUIC/HTTP/3), целостности данных (Redis cache `clear()`, ORM soft-delete, миграционные блокировки) и в доверии к бенчмарк-гейту.

### Оценки по направлениям

| Направление | Оценка | Краткое обоснование |
|---|---:|---|
| Архитектура | 6.5 / 10 | Чистый DAG зависимостей (76 пакетов, 208 связей, без циклов), PSR-4 без расхождений, хорошее разделение слоёв; минусы — размытые границы тестов, дублирование примитивов, `quic`-монолит 32.9k LOC, нет релизной зрелости |
| Безопасность | 3.5 / 10 | Много продуманных fail-closed механизмов, но 8 продуктовых P0 (обход DPoP, миграция QUIC без валидации, memory-DoS QUIC, удаление чужих ключей Redis) и ~70–80 P1 |
| Производительность | 5.5 / 10 | Event loop/корутины/TCP конкурентоспособны (на уровне OpenSwoole, быстрее Revolt/Workerman в ряде сценариев), но HTTP-сервер в 2–4.5× медленнее Revolt/OpenSwoole, HTTP-клиент/HTTP2 без сравнения с конкурентами, пороговый гейт ложнозелёный |
| Полнота и DX | 6.0 / 10 | 76 пакетов с README, API reference, широкое покрытие фич (OAuth2/OIDC/WebAuthn/WebDAV/QUIC/WebTransport/очереди/ORM), но нет релизов/Packagist, у 10 пакетов нет собственных тестов, CI-гейт гигиены красный, документация местами расходится с кодом |
| **Готовность к production** | **Нет** | После закрытия P0 и повторного аудита безопасности/бенчмарков — реалистично |

> **Пометка актуальности (2026-12-31):** оценки и формулировки таблицы — на дату аудита
> (2026-12-30). На 2026-12-31 выпущен релиз `0.1.0`: у всех 76 пакетов есть собственные
> `LICENSE` (MIT) и `CHANGELOG.md`, добавлен релизный workflow; политика monorepo-only (без
> Packagist/split-публикации) сохранена сознательно. Вердикт и баллы не пересматривались.

### Ключевые цифры

- **10 P0**: 8 продуктовых + 2 в пороговом гейте бенчмарков.
- **~95–97 P1** по всем зонам (с учётом пересечений между отчётами).
- **~270 P2** (детализация — в отчётах аудиторов; ниже сгруппированы основные темы).
- **Проверки на HEAD:** `check-package-dependencies.php` — OK; `php -l` всех файлов — OK; `composer validate --strict` — OK; `php-cs-fixer --dry-run` в PHP 8.6.1 — 0 файлов к исправлению; `check-code-hygiene.php` — **FAIL (exit 1, 53 нарушения)**.
- **Не проверено динамически (ограничение на дату аудита, 2026-12-30):** полный PHPUnit/PHPStan/PCOV-покрытие (локальный PHP 8.5.14 не проходит `platform_check >= 8.6`, benchmark-образ не содержит `gd/intl/zip/exif/gmp`, сервисы PostgreSQL/MySQL/MongoDB/Redis/Qdrant/Manticore не поднимались). Это оставалось обязательным шагом верификации; на 2026-12-31 полный прогон выполнен в CI и финальной верификации (см. «Статус выполнения» выше и `.github/workflows/ci.yml`).

### Топ-10 действий до production

1. Закрыть QUIC P0: миграция только после валидации пути, лимиты CRYPTO/stream reassembly и flow control, перехват peer-исключений на границе UDP.
2. Закрыть `RedisStore::clear()`: не удалять чужие ключи при префиксе `renesans:` (дефолт `CacheServiceProvider`).
3. Исправить ORM soft-delete в `QueryBuilder` (имя колонки + квотирование) и сессионный lock миграций на пуле соединений.
4. Сохранять DPoP `jkt` в SQL-адаптерах OAuth2 (authorization code/access/refresh) и `requirePushedAuthorizationRequests`/`jwks` клиента.
5. Исправить пороговый гейт бенчмарков: режим из метаданных отчёта, проверка `warnings`/`non_2xx`/`socket_errors`, отказ от `ops_per_sec` по ошибочным запросам.
6. Устранить HTTP/HTTP2 P1: Host/cache poisoning, обход maintenance, кеширование `Set-Cookie`, утечку сообщений исключений, DoS через concurrent streams, Host smuggling.
7. Устранить HTTP-client P1: decompression bomb, cross-origin утечку credentials, поломку всей HTTP/2-сессии из-за одного потока, push при `MAX_CONCURRENT_STREAMS=0`, неканонические IP в `addressFilter`.
8. Устранить transport/runtime P1: валидация DNS-ответов, глобальный бюджет read-буферов, валидный TLS reload, readiness command-воркеров, повторное наблюдение файлов в dev-server.
9. Закрыть auth/core P1: `Gate` short-circuit, права API-токенов, отзыв сессий при password reset, `ClientIpResolver` spoofing.
10. Переснять бенчмарки на тихом хосте с warmup и ≥3 повторами, откалибровать пороги (сейчас запас ~6–8×), починить сломанные квик-группы (`quic`, `auth_production`, сервисные группы).

---

## 2. Методика и охват аудита

### Что проверялось

- Все 76 пакетов `packages/*`: `src`, тесты, README, `composer.json`, ключевые конфиги; `skeleton/`; `benchmarks/`; `scripts/`; `.github/workflows/`; `docs/`; корневые `composer.json`, `phpunit.xml`, `phpstan.neon`, `TODO.md`, `CHANGELOG.md`, `SECURITY.md`.
- Выполнены read-only проверки: граф зависимостей, PSR-4/FQCN, `php -l`, `php-cs-fixer --dry-run` (PHP 8.6.1 в benchmark-контейнере), `check-code-hygiene.php`, `composer validate --strict`, анализ свежих и исторических отчётов бенчмарков.
- **Пересъёмка бенчмарков 30.12 в Docker** (`renesans/benchmarks:8.6`, PHP 8.6.1 NTS, JIT tracing 128M, OpenSwoole 26.11.1, wrk 4.1.0):
  - `run-all.php` — 3 повтора, `--warmup=1s --duration=4s --connections=100 --threads=2`;
  - `run-servers.php` — warmup-проход + 3 измеряемых (`--duration=2s --connections=100 --threads=2`);
  - `run-http-client.php --h2c`, `run-http2.php`, `run-http-features.php` — по 3 повтора;
  - `run-packages.php --quick` — 3 повтора.
- Время запуска совпало с внешней компиляцией Rust/BIND на хосте (не относится к репозиторию): load average поднимался с ~2.2 до >30. Это само по себе подтверждает главную проблему методики — незащищённость от шума. Для анализа использованы прогоны с минимальным load и с указанием загрязнённых прогонов.

### Ограничения

- PHPUnit (полный), PHPStan level 8, `check-coverage.php` на дату аудита (2026-12-30) не запускались: локальный PHP 8.5.14 блокируется `platform_check`, а benchmark-образ не имеет части расширений (`gd`, `intl`, `zip`, `exif`, `gmp`) и доступа к сервисным контейнерам. Требовался прогон в образе `renesans/php:8.6` с сервисами (`docker compose up -d`); на 2026-12-31 прогон выполнен в CI (см. «Статус выполнения» и `.github/workflows/ci.yml`).
- Не проверялся `composer audit --locked` и фактическая свежесть `docs/reference/api`.
- Динамический exploit/PoC для P0/P1 не выполнялся (кроме подтверждённых запусков бенчмарков); находки статические с указанием `file:line`.

---

## 3. Архитектура

### Сильные стороны

- **Дисциплина зависимостей:** 76 пакетов, 208 ссылок, 47 расширений; граф `require` — DAG без циклов; 18 leaf-пакетов (event-loop, config, http-message, jwt, network-policy, password, reflection и др.); направление зависимостей «снаружи внутрь» выдержано; `renesans/http` — корректный метапакет без дублирования namespace.
- **Чистота PSR-4/FQCN:** 1858 классов, 0 расхождений namespace↔autoload, 0 дублей FQCN; все 76 манифестов проходят `composer validate --strict`.
- **Разделение HTTP на слои:** `http-core` (router/middleware/CORS/static/SSE/cache) ← `http-server` (транспорт, HTTP/1.1/HTTP/2) ← `http` (metapackage), без циклических зависимостей.
- **Сильный рантайм:** собственный event loop на нативном Polling API PHP 8.6, Fiber-локальные контексты (`Loop::scoped`, `CoroutineContext`), структурированная конкурентность (`Future`, `Channel`, `Mutex`, `Semaphore`, `TaskGroup`), request scope в DI.
- **Большой объём тестирования и fuzz/conformance-тестов** (699 файлов, 5914 методов), `failOnWarning/failOnRisky`, `ServiceAvailability` для сервисных интеграций.
- **Функциональная широта:** собственные PostgreSQL/MySQL/SQLite/MongoDB-драйверы без PDO, ORM/ODM, очереди, планировщик, OAuth2/OIDC/WebAuthn/2FA/RBAC, WebDAV Class 2, QUIC/TLS 1.3/HTTP3/WebTransport, наблюдаемость, OpenAPI 3.1.

### Находки архитектуры и качества

#### P1

1. **Гигиена кода не проходит на HEAD** — `scripts/check-code-hygiene.php` возвращает exit 1 и печатает 53 нарушения (`packages/webdav/src/LocalDavBackend.php`, `FileLockStore.php`, `Internal/TransferTransaction.php`, `packages/cache/src/Store/FileStore.php:246-265`, `packages/queue/src/Internal/LeaseRenewer.php:80,106,113`, `IsolatedHandlerExecutor.php:296`, `packages/dev-server/src/ChildProcess.php:348,356`, `packages/orm/src/Internal/Hydrator.php:97`). Часть — реально проглатываемые ошибки отмены/rollback/локов. CI-джоба `static-analysis` (`.github/workflows/ci.yml:224`) при этом падает; `docs/architecture/overview.md:249-254` заявляет чистоту.
2. **Тестовые границы пакетов размыты** — у 10 пакетов нет собственного каталога `tests/` (включая критические `http-core`, `http-server`, `auth-audit`, `auth-storage-*`, `testing-phpunit`); тесты `packages/auth-storage/tests`, `packages/features/tests`, `packages/testing/tests` и 20+ других импортируют классы без объявления `require-dev` (`AbstractAuthStoreTestCase.php:16`, `FeaturesServiceProviderTest.php:19`, `FakeHttpClientTest.php:16`); `scripts/check-package-dependencies.php` проверяет только `src`, поэтому скрытые dev-циклы не видит.
3. *(проверено отдельно)* `php-cs-fixer --dry-run` по всему проекту в PHP 8.6.1 — **0 файлов к исправлению**, то есть стилевой гейт зелёный; но `.github/README.md:9,21` противоречит CI (утверждает проверку только `skeleton/src` и `benchmarks/src` и «исторический долг форматирования»).

#### P2 (сгруппировано)

- **Релизная зрелость (на 2026-12-30):** ни у одного из 76 пакетов нет собственного `LICENSE`/`CHANGELOG.md`; все версии `0.1.0` живут только в path-репозитории; нет git-тегов/релизов/Packagist/split-публикации; README пакетов предлагают `composer require renesans/<name>`, что вне монорепозитория не работает.
  > **Пометка актуальности (2026-12-31):** `LICENSE` (MIT) и `CHANGELOG.md` добавлены во все 76
  > пакетов, релиз `0.1.0` выпущен 2026-12-31 (git-тег/GitHub Release через `release.yml`);
  > подключение — через path-репозиторий `packages/*` или git-тег монорепозитория. Отказ от
  > Packagist/split-публикации — сознательная monorepo-only политика, а не пробел.
- **CI/security:** только `composer audit --locked` (root + benchmarks; skeleton не аудируется); actions закреплены по major-тегам, Docker-образы без digest; нет CodeQL/SAST/secret-scan/Trivy/SBOM; нет job публикации.
- **Документация vs реальность:** «20 ServiceProvider» в `docs/reference/packages.md:16` при фактических 17 классах (+1 алиас); число Redis `suggest` в README/архитектуре «13/15» при фактических 16; устаревшие утверждения про baseline PHPStan/CONTRIBUTING; `docs/mkdocs.yml:7-9` игнорирует битые ссылки (`not_found: ignore`).
- **Дублирование примитивов:** Base64Url имеет минимум 4 независимые копии (`jwt/Base64Url.php` + собственные в `oauth2-client/Pkce.php:38,43`, `auth/ApiTokenManager.php:319`, `cookie/CookieSigner.php:144`); идентичная 257-записная Huffman-таблица в `quic/Http3/QPackHuffman.php` и `http2/Hpack/HpackHuffman.php`; два IP-парсера (`Security\Internal\IpAddress` и `NetworkPolicy\IpAddressPolicy`); двойной `SchemaGenerationException` в `openapi`.
- **Нет единого контракта исключений:** HTTP-статус в `http-core/src/Error/ExceptionMapper.php:61-75,142,248` маппится по `shortClassName` + эвристике имени, при 176+ классах исключений и одноимённых `TimeoutException`/`ConnectionException`/`ProtocolException` в разных пакетах.
- **Блокирующие вызовы в корутинах:** `OAuth2Client.php:342,350` использует глобальный `sleep()` в `waitForDeviceToken()`; синхронные `dns_get_record`/`gethostbynamel` в `SafeWebhookUrlPolicy.php:243,263`, `quic/Tls/Internal/FetchUrlPolicy.php:214,225`, `http-client/Internal/HostResolver.php:203,223`.
- **Глобальные статические кэши:** `orm/Metadata/MetadataFactory.php:35,820-824` не сбрасывает shared-метаданные в `clearCache()`; `mongodb-odm/MetadataFactory.php:23,190` без сброса; 9+ статических кэшей OpenAPI без LIMIT; `TlsSignature`, `FileMutex`, `ProxyHelper` — потенциальные утечки в long-running воркерах.
- **Покрытие security-ядра:** `scripts/check-coverage.php:20-38` не включает в критические `oauth2-server`, `oidc`, `webauthn`, `two-factor`, `redis`, `database-*`, `websocket`, `webhooks`; гейт считает только строки (`stmt`), без branch coverage.
- **Монолит `quic`:** 177 файлов / 32.9k LOC (TLS 1.3 + X.509/CRL/OCSP + QUIC + HTTP/3 + QPACK + WebTransport + HTTP/2-адаптер) — тяжёлая зависимость и высокая стоимость ревью; `application-bindings` — 14.5k LOC.

---

## 4. Безопасность

### 4.1 P0 — критические

| # | Зона | Проблема | Где | Последствие |
|---|---|---|---|---|
| 1 | QUIC | Миграция соединения и отправка данных на новый peer-адрес до аутентификации пакета/валидации пути; `addressValidated` сохраняется | `packages/quic/src/QuicServer.php:203-218,255-287`, `QuicConnection.php:450-452,1591`, `Internal/ConnectionPathState.php:32,142` | Обход лимита 3× anti-amplification, отправка данных на невалидированный/подменённый адрес |
| 2 | QUIC/TLS | Неограниченный CRYPTO reassembly и O(n²)-вставка | `Internal/ConnectionCryptoState.php:234-242`, `Internal/ReassemblyBuffer.php:25-113`, `Tls/HandshakeBuffer.php:14-37` | Memory/CPU exhaustion одним клиентом, worker OOM |
| 3 | QUIC streams | Принятые stream-данные никогда не освобождаются, flow control выдаёт кредит за приём | `Internal/ConnectionStreamState.php:188-195,338-378`, `Internal/ReassemblyBuffer.php:25-61` | Неограниченный рост памяти соединения |
| 4 | QUIC server | `InvalidArgumentException` из peer-данных (`NEW_CONNECTION_ID`, transport parameters, `Finished`) не ловится на границе UDP | `QuicServer.php:255-264`, `QuicClient.php:176-180`, `FrameCodec.php:341-355`, `TransportParameters.php:213-214`, `Tls/Finished.php:12-16` | Удалённое падение обработчика/воркера |
| 5 | ORM | `QueryBuilder` soft-delete подставляет имя свойства вместо имени колонки и без квотирования | `packages/orm/src/QueryBuilder.php:838-847`, `EntityManager.php:1006-1020` | SQL-ошибка/неверная фильтрация на soft-delete сущностях с кастомным маппингом колонок |
| 6 | Migrations | Session-level `pg_advisory_lock`/`GET_LOCK` удерживается на соединении пула без pin | `packages/migrations/src/MigrationLock.php:37-73,103`, `Migrator.php:557-573`, `database/src/ConnectionPool.php:470-507` | Блокировка теряется/залипает при конкуренции, `maxIdle=0`, параллельные миграции |
| 7 | Cache/Redis | `RedisStore::clear()` делает `SCAN MATCH <prefix>*`; `CacheServiceProvider` по умолчанию ставит префикс `renesans:` | `packages/cache/src/Store/RedisStore.php:269-303`, `application-bindings/src/Cache/CacheServiceProvider.php:35,157` | Очистка кэша удаляет ключи сессий, очередей, feature-флагов, scheduler/rate-limit по всему префиксу `renesans:` |
| 8 | Auth/OAuth2 | SQL-адаптеры теряют `dpopJkt` у authorization code/access/refresh токенов | `packages/auth-storage/src/AuthSchema.php:34-51`, `auth-storage-oauth2-server/src/DatabaseAuthorizationCodeStore.php:44-78`, `DatabaseAccessTokenStore.php`, `DatabaseRefreshTokenStore.php` | DPoP sender-constraint обходится: украденный токен работает как bearer/refresh без DPoP-ключа |
| 9 | Bench gate | Режим quick/full берётся из CLI `--quick`, а не из `config.quick`/`mode` отчёта; 143 порога без `quick_min_ops_per_sec` | `benchmarks/bin/check-thresholds.php:93,156-158,540-554`, `thresholds.json` | Ложнозелёный проход при деградации full-метрик (и ложные FAIL на quick) |
| 10 | Bench gate | `warnings`, `non_2xx`, `socket_errors` не проверяются; у wrk-записей нет поля `errors` → `max_errors=0` вакуумно; ошибки входят в `ops_per_sec` HTTP-клиента | `check-thresholds.php:473-508,579-608`, `run-all.php:447-451,459-469`, `run-servers.php:444-446,455-464`, `run-http-client.php:196-211` | Сервер с 500-ми при высоком RPS проходит гейт |

### 4.2 P1 — по зонам

#### QUIC транспорт/TLS (`packages/quic`)

- Сервер «проглатывает» `QuicException` активного соединения без `CONNECTION_CLOSE`, оставляя частично изменённое состояние — `QuicServer.php:255-264`, `QuicConnection.php:499-532,1211`, `ConnectionStreamState.php:350-365`.
- Проверка hostname парсит текстовый `subjectAltName` через `explode(',')` вместо DER — инъекция `DNS:`/`IP Address:` через URI/email SAN: `Tls/CertificateValidator.php:1542-1560`.
- `NameConstraints` применяются только к leaf, не к промежуточным сертификатам — `CertificateValidator.php:455-457`, `Tls/Internal/NameConstraints.php:11-26`.
- `policyConstraints.requireExplicitPolicy` полностью игнорируется — `Tls/Internal/PolicyProcessor.php:69-75`, `CertificateValidator.php:443-445`.
- `strictRevocation` fail-open при наличии любого статического/неприменимого CRL — `CertificateValidator.php:550-552,570`.
- KeyUpdate: порядок шифрования/ротации, отсутствие KeyPhase/ACK-гейта и обработки reordering — `ConnectionCryptoState.php:453-465`, `Tls/Tls13Client.php:299-306`, `Tls/Tls13Server.php:176-205`.
- `TransportParameters::decode()` не валидирует значения; сервер не проверяет client transport parameters — `Transport/TransportParameters.php:159-283,348`, `Tls/Tls13Server.php:280`, `ConnectionCryptoState.php:467-503`.
- Серверные Initial-датаграммы не паддятся до 1200 байт (только клиентские) — `QuicConnection.php:1408-1415`, `PacketProtection.php:40-57,98`.
- Stateful Retry создаёт полноценные соединение/TLS-объект до проверки Retry-токена — `QuicServer.php:227-252`, `QuicConnection.php:262-280`.
- FIN приходит приложению до данных (out-of-order FIN), `RESET_STREAM` игнорирует `final_size`, направление stream не проверяется — `ConnectionStreamState.php:260-282,338`, `QuicConnection.php:1211-1217`.

#### HTTP/3, QPACK, WebTransport (`packages/quic`)

- QPACK: encoder не получает `streamId` → защита от eviction и учёт blocked streams сломаны — `Http3QpackController.php:53-65`, `QPackEncoder.php:141-291,375-396`.
- HTTP/3: нет полной валидации header/pseudo-header/`content-length` → header injection/request smuggling — `Http3Connection.php:1373-1493,1608-1694`, `QPackDecoder.php:259-357`.
- HTTP/3: не enforced state machine critical streams, SETTINGS-first/единственность, допустимые frame types, GOAWAY ID — `Http3Connection.php:977-1159,1232-1368`.
- HTTP/3: протокольные ошибки бросают `Http3Exception`, но не закрывают соединение с H3 error code — `Http3Exception.php:9-11`, `Http3Connection.php:1237-1305,1318-1352,1470-1471`.
- QPACK decoder не ограничивает blocked streams/буферы и не даёт корректных error codes — `Http3QpackController.php:44-47,71-96,159-165`, `QPackDecoder.php`.
- WebTransport-h3: receive flow control не enforced, MAX_* капсулы обрабатываются неверно — `WebTransportSession.php:334-374,441-537,539-628,652-661`.
- WebTransport-h3: неограниченные буферы ранних потоков/датаграмм, нет проверки Session ID и лимитов буферизации — `Http3Connection.php:87-94,803-826,903-924,1176-1230`.
- WebTransport-h3: WT_CLOSE_SESSION/DRAIN_SESSION и завершение сессии не соответствуют draft-17 — `WebTransportSession.php:300-332,609-620,668-684,702-719`.
- WebTransport-h3: нет маппинга application error codes в WT_APPLICATION_ERROR — `WebTransportStream.php:149-162`, `WebTransportSession.php:663-666`, `Http3Connection.php:935-...`.
- Один `pendingClientWtSession` ломает конкурентные клиентские WT-сессии — `Http3Connection.php:96,740-768,1480-1489`.
- HTTP/2 WebTransport: сервер использует snapshot SETTINGS на момент CONNECT вместо ACK перед ответом — `WebTransport/Http2/Http2WebTransportAdapter.php:585,253-284,726-749`.
- HTTP/3: неограниченные буферы парсера/QPACK/карт потоков и O(n²)-конкатенация — `Http3FrameParser.php:17-89`, `Http3Connection.php:54-94,1315-1317,1340-1346`.

#### HTTP-слой (`http-core`, `http-server`, `http-message`)

- Host confusion/cache poisoning: абсолютная форма request-target не сверяется с `Host`, а response-cache ключуется по authority из URI — `HttpServer/Internal/HttpRequestParser.php:78-82,478`, `HttpCore/Cache/ResponseCacheMiddleware.php:261-283`.
- Обход maintenance через raw-путь и `fnmatch` (`/health/../admin`, `/health/%2e%2e/admin`) при нормализации Router — `MaintenanceMiddleware.php:49-90`, `Router.php:1015-1067`, `DeprecationMiddleware.php:105`, `ApiVersionResolver.php:201`.
- Response cache по умолчанию кеширует `Set-Cookie` и приватные ответы без явного `Cache-Control` — `ResponseCacheMiddleware.php:37-55,298`, `ResponseCacheOptions.php:40-47`.
- `ExceptionMapper` раскрывает сообщения foreign-исключений в production Problem Details — `http-core/src/Error/ExceptionMapper.php:64-99`.
- HTTP/2: нет таймаута тела/потока; rejected/незавершённые потоки занимают лимит concurrent streams — `http-server/Internal/Http2Connection.php:130-134`, `Http2BodyStream.php:279-291`, `HttpServerOptions.php:26`.

#### HTTP/2 и WebSocket (`http2`, `websocket`)

- Host smuggling: конфликтующие `Host` без `:authority` проходят валидацию — `http2/src/Server/RequestHeaderValidator.php:183-201`.
- WebSocket: отправка не фрагментирует сообщения, приём режет по `maxFrameBytes=1 МиБ`; дефолтные лимиты клиента/сервера несовместимы (сообщения 1–16 МиБ ломаются) — `websocket/src/WebSocketConnection.php:130-151,423`, `Internal/FrameParser.php:147-151`, `WebSocketOptions.php:27-28`.
- Таймаут handshake клиента при `remaining <= 0` превращается в бесконечное ожидание — `WebSocketClient.php:275,285,321,371`, `Internal/Io.php:25-35`.
- Hub: синхронный broadcast без write-timeout — один медленный клиент блокирует рассылку всем — `WebSocketConnection.php:442-443`, `Hub/RoomManager.php:520-562`, `Internal/StreamTransport.php:86-143`.

#### HTTP-клиент (`http-client`)

- Декомпрессионная бомба обходит `maxResponseBytes`: полная распаковка до проверки размера — `Internal/ResponseDecoder.php:85-105,211`, `HttpClient.php:1370-1372,1418`, `Internal/Http2/Http2Connection.php:1548-1551`.
- Ошибка/таймаут одного HTTP/2-потока уничтожает всю мультиплексированную сессию — `HttpClient.php:513-534,762`.
- Cross-origin редирект не удаляет `Authorization`/`Cookie`/`Proxy-Authorization` из `defaultHeaders` — `HttpClient.php:341-345`, `RequestSerializer.php:81,99,115`, `Http2RequestSerializer.php:56-58`.
- Server Push рекламируется, но `SETTINGS_MAX_CONCURRENT_STREAMS=0` по RFC запрещает серверу инициировать push-потоки — `Http2Connection.php:145-154`.
- `addressFilter` получает неканонические IPv6/IPv4-mapped адреса и обходится строковыми фильтрами — `Internal/HostResolver.php:43-56,70`, `Internal/Connection.php:108-119`.

#### Event loop, корутины, reflection

- Сигналы глобальны для процесса: несколько `EventLoop` перезаписывают/сбрасывают обработчики друг друга — `event-loop/src/EventLoop.php:324-344`.
- `awaitReadable`/`awaitWritable` зависают навсегда при принудительной отмене потокового watcher'а — `coroutine/src/functions.php:265-337`, `EventLoop.php:413-429`.
- `FailedPollWaitException` с `ERROR_INTERRUPTED` (EINTR) трактуется как отказ backend'а — `EventLoop.php:664-667`.
- Файловый кэш reflection может вернуть устаревшие метаданные при смене пути исходника/общем cacheDir — `reflection/src/ReflectionCache.php:81-105,337-387`.
- Отмена `yieldCurrent()`/`delay(0)` с перехватом исключения оставляет `resumeScheduled=true` и вешает следующую приостановку — `Coroutine.php:339-365`, `functions.php:46-50`.
- Отмена `TaskGroup::await()` через `Coroutine::cancel()` не отменяет дочерние задачи — `TaskGroup.php:84-116`.
- Отмена корутины с захваченным `Mutex` оставляет мьютекс заблокированным навсегда — `Mutex.php:35-126`.

#### Server, DNS, Runtime, Dev-server

- DNS: ответы принимаются только по 16-бит ID и `qr`; не проверяются question/opcode/источник; TCP-fallback не проверяет даже ID → cache poisoning/spoofing — `dns/src/DnsClient.php:517-553,565-613,621-671,439-466`.
- DNS: hostname nameserver разрешается синхронным `getaddrinfo()` внутри event loop — `DnsClient.php:505,570,626-632,780-824`.
- Server: read-watcher активен всегда, буферизует до 1 MiB на соединение без глобального бюджета/таймаута (slowloris/memory exhaustion до ~10 GiB при 10k соединений) — `server/src/Connection.php:89-90,518-532,663-693`, `TcpServer.php:379-383`.
- Server TLS: проверяется только читаемость файлов; битый PEM/неверный ключ проходят start/reload; reload может заменить рабочий контекст нерабочим — `TcpServer.php:298-319,676-687,646-668,486-497`.
- Runtime: command-воркер пишет `READY` до `pcntl_exec`, окно reload фиксировано 0.15 c, `startupTimeout` не контролирует реальный boot — `runtime/src/Runtime.php:397-449,523-537,553-566`.
- Runtime: fallback при конфликте порта не работает в command-режиме (ошибки не передаются мастеру) — `Runtime.php:413-437,667-680,926-941`.
- Dev-server: watch одиночного файла/корневого каталога теряется после atomic save/delete/rename — `dev-server/src/InotifyWatcher.php:301-325,472-500,327-345`.

#### Данные: ORM, БД, MongoDB, миграции

- `ConnectionPool::lastInsertId()` отдаёт id другой корутины/устаревший — `database/src/ConnectionPool.php:541-548`.
- MySQL-таймаут не закрывает соединение → рассинхрон протокола — `database-mysql/src/Internal/PacketStream.php:334-405`, `MysqlConnection.php:273-291`.
- MySQL: нет лимита на суммарный размер многопакетного ответа (memory DoS) — `PacketStream.php:138-153`.
- ORM `CriteriaCompiler` превращает смесь оператора и неизвестного ключа в `IN`-список (обход/искажение фильтра) — `orm/src/Internal/CriteriaCompiler.php:210-247`.
- Soft-delete не фильтруется в коллекциях, прокси и inverse one-to-one — `CollectionLoader.php:270-294`, `ProxyLoader.php:118-128`, `InverseOneToOneLoader.php:233-237`.
- Отсутствующая запись оставляет «призрачный» proxy в identity map — `ProxyGenerator.php:121-126`, `ProxyLoader.php:142-157`, `EntityManager.php:361-375`.
- Прямые PG/MySQL/SQLite соединения не изолируют транзакции между корутинами — `PostgresConnection.php:126-203,364`, `MysqlConnection.php:147-207`, `SqliteConnection.php`.
- MongoDB `Cursor` копит все прочитанные документы в памяти; пул не ограничен — `mongodb/src/Cursor.php:17-36,128`, `MongoClient.php:27-32,135`.
- ODM: жадная загрузка ссылок даёт N+1 и рекурсивные обходы — `mongodb-odm/src/DocumentManager.php:383-415`.
- Postgres: опция `options['host']` игнорируется — `database-postgres/src/PostgresDriver.php:39-43`, `Internal/TlsConfig.php:49-50,71`.

#### Сервисы: cache/redis/queue/scheduler/session/observability/qdrant/manticore

- Повреждённый JSON в очереди навсегда блокирует Redis reserve / роняет воркер (DB-очередь тоже) — `queue/src/RedisQueueDriver.php:56-88`, `DatabaseQueueDriver.php:253-351`, `Worker.php:118`.
- `InstrumentedQueueDriver` скрывает `QueueLeaseRenewalInterface` — lease перестаёт продлеваться при включённой инструментации — `observability/src/Instrumentation/InstrumentedQueueDriver.php:27`, `queue/src/Worker.php:273-295`.
- Нет межзапросной блокировки сессии: гонка ротации/regeneration может воскресить старый ID (session fixation) и терять изменения — `session/src/SessionManager.php:70-175`, `Session.php:363-375`, `FileSessionStore.php:173-260`.
- `withoutOverlapping`-лок планировщика не продлевается — долгая задача выполняется параллельно — `scheduler/src/Scheduler.php:246-311`, `RedisSchedulerStore.php:93-112`.
- `TracingMiddleware` пишет полный `http.url` с query-секретами в трейсы — `observability/src/Tracing/TracingMiddleware.php:43-52`.
- OTLP-экспортёр (и Qdrant) может отправить кастомные auth-заголовки на чужой origin при редиректе; OTLP допускает plaintext HTTP — `observability/src/Otlp/OtlpExporter.php:57-60,92`, `OtlpExporterOptions.php:27-35,54`, `http-client/src/HttpClient.php:341-346`.

#### Auth, RBAC, rate-limit, security-утилиты

- SQL-хранилище OAuth2-клиентов теряет `requirePushedAuthorizationRequests` и `jwks` — обход обязательного PAR, потеря ключей — `auth-storage/src/AuthSchema.php:20-33`, `auth-storage-oauth2-server/src/DatabaseClientStore.php:29-38`, `oauth2-server/src/Model/Client.php:28-29`.
- `ClientIpResolver` доверяет сразу `Forwarded`/`X-Forwarded-For`/`X-Real-IP` с fallback при malformed-заголовках — подмена IP/host/scheme за доверенным прокси — `security/src/ClientIpResolver.php:56-76,89-109,127-147`.
- `Gate` короткозамыкает ability callback/политику при наличии permission — обход объектных policy-проверок — `auth-rbac/src/Gate.php:84-105`.
- Permissions API-токена не применяются в `AuthContext::hasRole()`/`RequireRoleMiddleware`; `isApiToken()` ломается при кастомном имени guard — `auth/src/AuthContext.php:70-77,37-40`, `RequireRoleMiddleware.php:34-47`, `AuthManager.php:430-...`.
- Password reset не отзывает активные сессии, remember-me и API-токены — `auth/src/PasswordResetManager.php:156-175`, `PasswordAuthenticator.php:62-74`.

#### OAuth2, OIDC, JWT

- Повторное использование authorization code не отзывает выданные токены — `oauth2-server/src/Endpoint/TokenEndpoint.php:130-132`.
- Конкурентный refresh на клиенте провоцирует отзыв всего семейства сервером — `oauth2-client/src/OAuth2Client.php:178-229,497-528`, `oidc/src/Client/OidcClient.php:324-380`.
- UserInfo принимается без `sub` при известном ожидаемом subject — `OidcClient.php:474-484`.
- Нет CSRF-защиты approve/deny в device verification endpoint — `oauth2-server/src/Endpoint/DeviceVerificationEndpoint.php:85-111`.

#### Приложение, DI, Config, Console, OpenAPI, Filesystem

- Скомпилированный кэш OpenAPI: нет проверки symlink/владельца каталога и TOCTOU, свежесть только по mtime — подмена документа/обход валидации — `openapi/src/OpenApiRequestValidator.php:1176-1288`.
- OpenAPI: валидируется первый дубль query-параметра, а обработчик получает последний (расхождение с PSR-7/PHP) — `OpenApiRequestValidator.php:105,512,926-962`.
- `UploadManager::maxSize` не применяется к seekable-потоку с `getSize()===null` — `filesystem/src/Upload/UploadManager.php:49-51,128-150`.
- `S3Filesystem::put/putFile` буферизуют тело целиком в памяти — OOM/DoS — `filesystem/src/S3/S3Filesystem.php:97-107,125-137`.
- `ConfigCache`: свежесть не учитывает runtime-окружение и включённые config-файлы — кэш из dev может примениться в prod — `config/src/ConfigCache.php:55-66,137-180,207-259`, `skeleton/bootstrap.php`.
- `Application::shutdown` может прерваться до закрытия контейнера и shutdown-колбэков — `application/src/Application.php:278-320`.
- OpenAPI middleware fail-open: незадокументированные маршруты и не-JSON/не-seekable ответы считаются валидными — `OpenApiRequestValidator.php:84-92,199`, `Validation/RequestValidationResult.php:16-20`.

#### WebDAV

- Проверка write-lock не сериализована с PUT/DELETE/MOVE/PROPPATCH — гонка нарушает Class 2 — `webdav/src/Internal/RequestContext.php:104-142`, `Internal/LockIndex.php:270-288`, `LockManager.php:128-203`.
- `LocalDavBackend::write()` читает весь PUT в память без лимита размера — OOM/DoS — `webdav/src/LocalDavBackend.php:143-163`, `DavServerOptions.php:7-20`.

### 4.3 P2 — основные темы (полные списки в отчётах)

- **QUIC/TLS:** нет валидации ACK-диапазонов/повторной реакции на потери; часть ack-eliciting фреймов не ретранслируется; нарушения NEW_CONNECTION_ID/RETIRE_CONNECTION_ID/stateless reset; `protectRaw()` без проверки packetNumber/длины (nonce-коллизия); mTLS обходится при PSK resumption; отсутствующие TLS 1.3 проверки; `close()` без CONNECTION_CLOSE на handshake-уровнях; OCSP delegated responder от любого предка; bounded ACK history принимает старые пакеты; `QuicClient` жёстко на `127.0.0.1:0`; линейный скан соединений по DCID; неограниченное число сертификатов в CertificateMessage.
- **HTTP/2/WebSocket:** `ackedLocalSetting()` игнорирует ACK-снимок; HPACK decoder без лимитов/неатомарен; HeaderBlockAssembler перезаписывает pending-блок; PUSH_PROMISE reserved bit; WINDOW_UPDATE=0; PRIORITY self-dependency; CONNECT/`content-length` overflow; валидация `:path`/authority/method/`:protocol`; `Settings::maxConcurrentStreams=0`; off-by-one stream ID; Origin без scheme; `HubMessage` `{}`→`[]`; код 1000 вместо 1011; непредложенные расширения клиентом; ошибки записи; `listen()`/presence-store; типы опций; аллокации при фрагментации.
- **HTTP-client:** молчаливое удаление connection-specific заголовков вместо отказа; нет idle-sweep H2-пула; неверный учёт MAX_CONCURRENT_STREAMS; буферизация малого тела; busy-poll 50 мкс и утечка source; ошибки итераторов тела не в `RequestException`; hop-by-hop заголовки после decode; 101/HEAD/304 с Content-Length; не-FIFO очередь ожидания соединений; `close()` ленивого тела уничтожает соединение; синхронный push callback; CTL/NUL в заголовках/target; выравнивание пустых сегментов пути; синхронный DNS.
- **Event loop/coroutine/reflection:** нет лимитов на watcher'ы/таймеры/корутины; аллокации `TimerEntry`; отменённые watcher'ы держат callback'и; callbacks не устанавливают `Loop::scoped`; нет проверки конечности таймаутов; O(N²) в Channel/Mutex/Semaphore/TaskGroup; Future::all/race/any держат подписки; ошибки onSettleImmediate; потеря ошибок TaskGroup; reflection file cache fail-open без posix/TOCTOU; AttributeMetadata не проверяет имя; SourceTypeResolver O(P²); hasClass декодирует файл каждый раз; ValueCodec без depth/cycle guard; `Exporter` мёртвый код; README расходится.
- **Server/DNS/Runtime/Dev-server:** `idleTimeout` работает как min(); повторный `start()` после `stop(timeout)` закрывает новые соединения; параллельное чтение не ловится на buffered fast-path; исключение accept-handler ломает backoff; O(n²) копирование остатка буфера; `UdpSocket` без деструктора/reusePort; TLS handshake отслеживает только onReadable; DNS malformed UDP/TCP политика непоследовательна; лидер кеширует изменяемый `Message`; вытеснение DNS-кеша O(n²); DNS encode без лимита 65535; `close()` не отменяет TCP; `reloadAttempts` глобальный; IPC-буфер без лимита; process group/потомки воркеров; symlink-каталоги dev-server; `IN_Q_OVERFLOW`; `stream_select` EINTR трактуется как готовность; повторный `run()` с закрытым watcher'ом; NaN/INF таймауты и нестроковые команды; glob-regex без валидации.
- **Data:** SCRAM без лимита итераций PG; одноимённые колонки; MySQL DEPRECATE_EOF/caching_sha2 plaintext/таймауты/sequence-номера; SQLite `:memory:` в пуле создаёт разные БД; права файлов/каталогов SQLite; миграции `fresh`/`refresh`/`wipe` и symlink/XML loader; diff down-миграций; ORM batch без чанкинга, M2M orderBy, `getOneOrNullResult` грузит всё, сырые SQL-выражения, generated тип, коллекции/optimistic lock/XML/UoW порядок/join-синхронизация; SqlParameterCompiler dollar-quote/escape; BSON Binary subtype/Decimal128/глубина/лимит запроса; ODM identity map/`_id`/ObjectId hex; безусловная `ext-openssl` в БД-пакетах.
- **Services:** `RedisStore::withLock` без продления TTL; `FileStore` расширения/локи; пустой префикс RedisStore; `JsonFileFeatureStore` stale по mtime:size; `InstrumentedQueueDriver::$pending` утечка; метрики без лимита методов; нормализатор SQL не скрывает dollar-quoted; OTLP onEnd синхронный; `JsonFileSecrets` ошибки не в `SecretsException`; Qdrant debug apiKey; `RedisClient::zadd` float-ключи; опции очереди; timeout/uniqueId/reserveTimeout; `LeaseRenewer` вне корутины; авто-инстанцирование handler'ов; payloadTtl; MySQL reserve без SKIP LOCKED; DST scheduler; claimRun съедает минуту; taskTimeout; PSR-14 propagation; feature store на каждую проверку; типы `FeatureFlag`; session idle/lastActivity; `markPersisted`/destroyed; Qdrant/Manticore валидация; KDF `Key::derive` salt→info; profiler secrets; health без таймаута/авторизации; trace context через очередь; `MetricValidator` control chars; `ValueSerializer` исключения `__unserialize`; PSR-6 delete semantics; TagAware индексы без TTL.
- **Auth/OAuth/skeleton/WebDAV/testing:** tombstone Redis без TTL; гонки RedisDeviceCodeStore; RedisJwksCache искажает alg/не проверяет jwks_uri; JARM fragment/typ/code+error; Request Object leeway/replay; device verification URL; `tokenEndpointAuthMethod`; SHA-256 секрет клиента; RevocationEndpoint; `c_hash`/`auth_time`; реклама неподключённых возможностей; OIDC PAR/JARM force-refresh; `refreshToken(string)`; state до token endpoint; 3xx/HTTPS/SSRF у OAuth2Client; plaintext токены в Redis; GETDEL vs README; JWT `crit`/дубли/размер/JWKS enc/RSA min; introspection allowlist; PAR/device rate limit; scope least privilege; JWT отзыв без issuer/audience; SQL save гонки reset/email; timing legacy-хешей; bcrypt >72 байт; audit injection; multi-rule rate-limit DoS; rate-limit запись при reject; CookieSigner без контекста; CSRF path normalization; WebDAV `md5_file` на каждый stat, TOCTOU symlink, потеря source при MOVE, временные файлы, `%5c`, lost update PROPPATCH, общий `/tmp` lock, XML-имя/namespace, Destination; WebAuthn x5c trust-chain, UV preferred, userId race, GETDEL Redis version; 2FA throttling/Argon2 recovery/CAS; webhooks гонки retry/deliver, перезапись JSON, replay-store по умолчанию, `resolve_dns=false`; skeleton бессрочные API-токены, in-memory rate limit, `LOG_LEVEL=debug`, `X-Request-Id`; testing auto-CSRF, FakeHttpClient marker, Factory обход конструктора.
- **Bench/архитектура:** неатомарная перезапись `*-latest.json`; docs/TODO расхождения; дублирование примитивов; нет единого контракта исключений; глобальные кэши; релизная незрелость; CI security.

### 4.4 Сильные стороны безопасности

- Строгие fail-closed дефолты: `ConfigCache` (JSON без `include`/`require`, права 0700/0600, проверка владельца/symlink, ext-posix), запрет wildcard+credentials в CORS, HTTPS/SSRF-политики (`NetworkPolicy\IpAddressPolicy`, `FetchUrlPolicy`, `EndpointAddressPolicy`, `SafeWebhookUrlPolicy`), TLS по умолчанию для удалённых БД/Redis/MongoDB, HTTPS по умолчанию для Qdrant/Manticore/S3.
- Хорошие базовые крипто-практики: Argon2id, AEAD XChaCha20-Poly1305 с ротацией ключей, JWT с whitelist алгоритмов/pinned `alg`/`typ`/обязательным `exp`, хеширование OAuth2/API/remember/reset-токенов, шифрование TOTP-секретов at rest, анти-enumeration для reset/email verification.
- Большой объём security-тестов и fuzz-тестов (`oauth2-server/tests/FuzzSecurityTest`, `oidc/tests/FuzzOidcTest`, `quic/tests/ParserFuzzTest`, `security/tests/FuzzConformanceTest`).
- В проекте уже был цикл security-hardening (CHANGELOG), множество защит реализовано осмысленно; найденные P0 — в основном граничные случаи новых/сложных модулей (QUIC, SQL-адаптеры, широкий Redis-префикс).

---

## 5. Производительность и бенчмарки

### 5.1 Методология и пороговый гейт

**P0 (подтверждено):**

- Режим quick/full определяется внешним `--quick`, а не метаданными отчёта (`check-thresholds.php:93,156-158,540-554`); 143 порога без `quick_min_ops_per_sec`; в каталоге смешаны отчёты full и quick. Гейт может пропустить деградацию.
- Не проверяются `warnings`, `non_2xx`, `socket_errors`; отсутствие `errors` у wrk-записей делает `max_errors=0` вакуумным (`check-thresholds.php:473-508,579-608`); ошибки HTTP-клиента входят в `ops_per_sec`.

**P1:**

- TODO.md (P2-методология) не выполнен ни по одному пункту: нет общего benchmark helper (28 дублированных `$runBench` + 8 особых), в 607 записях пакетных отчётов нет `rounds/stdev/repeats/mode`; один замер на 0.12 s в quick.
- Пороги не откалиброваны: на срезе 23.12 медианный запас `actual/threshold` ~6.3× (quick)/5.6× (full), p90 19.4×/15.7×; 40% записей имеют запас ≥5×; одновременно 5–6 FAIL на актуальных отчётах.
- Замеры на нагруженном хосте (load 10–17 на 12 vCPU), нет пиннинга CPU, `load_average` только на старте, нет `noisy`-флага; `zts`/`sapi`/версии конкурентов неполные/недостоверные; `opcache_jit` — строка INI, а не фактический `jit.on`.
- `timer` включает ~100 мс idle floor; `defer`/`coroutine` сравнивают разные механики; WebSocket-замеры 0.017–0.112 с; HTTP-серверы без warmup; «framework» у конкурентов разный объём работы; FrankenPHP в benchmark-образе не запускается (`GLIBC_2.38 not found`).
- HTTP-клиент/HTTP2/features — self-benchmark только Renesans, без TLS и без конкурентов; `http2_push` не включает push в тайминг; только h2c.
- 160/607 пакетных записей без порогов, 3 Redis-группы без гейта, 0 p99-порогов; сервисные `allow_missing`/`allow_skipped` дают MISSING и exit 0.
- Отчёты перезаписываются неатомарно (`file_put_contents` без lock/run-id), во время аудита параллельный запуск перезаписал `*-latest.json`.

**Свежий запуск 30.12 дополнительно выявил:**

- `run-packages --quick`: группа `quic` падает на HEAD с `InvalidArgumentException: Server name is required when certificate validation is enabled` (`packages/quic/src/Tls/Tls13Client.php:91` — клиентский QUIC-бенчмарк не обновлён под новый fail-closed TLS); группа `auth_production` завершается по timeout 120 s; `webauthn_redis` падает без Redis.
- Группы `redis_cache`/`search` без поднятых сервисов пишут нулевые `ops_per_sec` (9 записей), что даёт FAIL по порогам, но гейт не различает «сервис не поднят» и «деградацию».
- `check-thresholds` на тихом пакетном прогоне: медианный запас к quick-порогу ~7.9×, p90 21.8×; единственный не-нулевой FAIL — `webdav_move_file` 6946 < 7000 (0.99×); 83 записи без порога.

### 5.2 Свежие результаты (30.12, Docker PHP 8.6.1 NTS, JIT tracing 128M, 12 vCPU)

#### Event loop / корутины / TCP (`run-all.php`, 3 повтора, load 2.2–2.4, медиана, CV)

| Сценарий | Renesans ops/s (CV) | Revolt ops/s (R/X) | Workerman ops/s (R/X) | OpenSwoole ops/s (R/X) |
|---|---:|---:|---:|---:|
| `timer` (100k) | 520 143 (0.9%) | 229 369 (2.27×) | 74 706 (6.96×) | 536 319 (0.97×) |
| `timer_cancel` (100k) | 1 762 316 (1.2%) | 1 809 074 (0.97×) | 1 275 771 (1.38×) | 3 140 386 (0.56×) |
| `defer` (1M) | 1 096 652 (2.2%) | 410 034 (2.67×) | 53 909 (20.34×) | 1 631 220 (0.67×) |
| `coroutine` (1000×100) | 1 494 810 (1.4%) | 927 185 (1.61×) | 782 257 (1.91×) | 3 378 000 (0.44×) |
| `pingpong` (10k) | 75 357 (2.7%) | 63 441 (1.19×) | 42 458 (1.77×) | 73 111 (1.03×) |
| `tcp_echo` (wrk) | 219 959 (1.6%) | 208 104 (1.06×) | 52 493 (4.19×) | 218 588 (1.01×) |

Вывод: собственный рантайм стабилен и конкурентоспособен — на уровне OpenSwoole по TCP echo/pingpong/timer и существенно быстрее Revolt/Workerman по timer/defer/coroutine; OpenSwoole ожидаемо быстрее в нативных корутинах (2.3×) и timer_cancel (1.8×). Повторяемость после 3 повторов с warmup — CV 0.8–5.2% (против ±35–47% одиночных замеров в исторических отчётах).

#### HTTP/1.1 серверы, WebSocket, TCP (тихий проход `run-servers-0`, 2 s, wrk -t2 -c100)

| Runtime | `http_basic`, req/s (p99 ms) | `http_framework`, req/s (p99 ms) | `ws_echo` (OpenSwoole-клиент), msg/s | `tcp_raw`, req/s (p99 ms) |
|---|---:|---:|---:|---:|
| **Renesans** | 41 828 (5.24) | 33 288 (8.85) | 78 954 | 218 821 (0.806) |
| OpenSwoole | 80 204 (2.07) | 83 230 (2.03) | 142 451 | 205 420 (0.970) |
| Workerman | 43 199 (33.99) | 43 359 (36.51) | 46 659 | 51 996 (2.570) |
| Revolt (raw HTTP) | **191 691** (0.900) | **179 986** (0.970) | — | 204 930 (0.860) |
| ReactPHP | 46 311 (12.26) | 43 907 (12.91) | — | 161 365 (1.050) |
| Amp | 13 839 (75.58) | 12 716 (112.86) | 32 275 | 60 845 (2.570) |
| RoadRunner | 13 884 (12.89) | 13 634 (10.84) | — | — |
| FrankenPHP | SKIPPED (GLIBC_2.38) | SKIPPED | — | — |

- Renesans HTTP-сервер уступает Revolt (~4.6×/5.4×) и OpenSwoole (~1.9×/2.5×), сопоставим с Workerman/ReactPHP; p99 у Renesans лучше, чем у Workerman/ReactPHP/Amp, но хуже Revolt/OpenSwoole.
- Важно: у конкурентов под меткой `framework` разный объём работы (у Renesans полный PSR-7/15 + Router + JSON, у многих — проверка пути/заголовка), а Revolt — raw HTTP-фикстура; это не честный рейтинг полноценных фреймворков. Для честного сравнения нужны одинаковые сценарии и профили.
- WebSocket: с независимым OpenSwoole-клиентом Renesans 79k vs OpenSwoole 142k, Workerman 47k, Amp 32k; с собственным Renesans-клиентом картина другой ранга (48.5k у Renesans vs 46.1k OpenSwoole) — асимметрия клиентов.
- Три измеряемых серверных повтора (2/3) были загрязнены внешней компиляцией на хосте (load 7→15→32), поэтому в таблице — единственный тихий проход; методика не защищена от шума.

#### HTTP-клиент, HTTP/2, HTTP-фичи (3 повтора, медиана)

| Группа / сценарий | Медиана req/s | CV | Примечание |
|---|---:|---:|---|
| `http_client_sequential` | 16 964 | 38.5% | прогон при load ~10–15 |
| `http_client_blocking` | 15 829 | 26.7% | |
| `http_client_concurrent` | 29 613 | 1.7% | concurrency=50 |
| `http_client_h2c_sequential` | 9 741 | 6.5% | |
| `http_client_h2c_concurrent` | 18 982 | 1.7% | |
| `http2_sequential` | 8 669 | 1.7% | h2c |
| `http2_concurrent` | 17 511 | 1.7% | |
| `http2_multiplex` | 8 686 | 0.3% | |
| `http2_push` | 7 517 | 1.3% | push не входит в тайминг |
| `compression_identity` | 5 965 | 7.0% | ratio 1.0 |
| `compression_gzip` | 5 218 | 1.4% | ratio 0.045 |
| `compression_zstd` | 7 035 | 1.0% | ratio 0.020 |
| `compression_brotli` | 6 395 | 1.6% | ratio 0.018 |
| `cache_miss` / `cache_hit` | 3 587 / 8 255 | 1.7% / 2.3% | дорогой handler work=200 |

- Все три группы — **self-benchmark только Renesans**; конкурентов (Amp/ReactPHP/curl-multi/OpenSwoole) и TLS/ALPN/HTTPS нет; абсолютные числа сняты при повышенном load (внешняя компиляция) и не годятся для рейтинга; относительные сравнения (cache hit ~2.3× miss; сжатие уменьшает тело в 22–55×) полезны.

#### Пакетные микробенчмарки (`run-packages.php --quick`, тихий повтор)

- 511 уникальных записей (в историческом полном 607; сервисные группы отсутствуют), 3 failure-группы (`auth_production` timeout, `quic` fatal, `webauthn_redis` без Redis), 83 записи без порога.
- 9 нулевых сервисных записей (`redis_cache`, `search`) + 1 пограничный FAIL (`webdav_move_file` 0.99×). Медианный запас к порогу ~7.9×, p90 21.8×.
- Повторяемость: сравнение тихого (`load 0.57`) и шумного (`load 34.5`) прогонов дало медианное отношение 0.93, но до **0.22×** на CPU-bound кейсах (`validation_groups`, `security_client_ip_long_xff`, `dev_server_*`, `security_csp_build_to_string`) — одиночные замеры без повторов непригодны для порогов.

### 5.3 Сравнение с экосистемой: итог

| Что | Renesans | Лучший конкурент | Вывод |
|---|---|---|---|
| Event loop/timer | 520k, 1.76M cancel, defer 1.10M | OpenSwoole 536k / 3.14M / 1.63M; Revolt 229k/1.81M/410k | Конкурентоспособен, быстрее чистого PHP (Revolt/Workerman) в 1.4–20×, уступает C-рантайму OpenSwoole в 0.4–0.9× |
| Корутины | 1.49M yield/resume | OpenSwoole 3.38M; Revolt 0.93M | Быстрее Revolt/Workerman, медленнее OpenSwoole; механики разные |
| TCP echo/pingpong | 220k / 75k | OpenSwoole 219k / 73k; Revolt 208k / 63k | Уровень OpenSwoole, лучше Revolt/Workerman |
| HTTP/1.1 сервер | 42k basic, 33k framework | Revolt 192k/180k (raw); OpenSwoole 80k/83k | Отставание 1.9–2.5× от OpenSwoole и 4.6–5.4× от Revolt |
| WebSocket | 79k (независ. клиент) | OpenSwoole 142k | Отставание ~1.8×; ранжирование зависит от клиента |
| HTTP-клиент/HTTP2/сжатие | self-замеры | нет конкурентов в harness | Сравнение невозможно; нужны Amp/ReactPHP/curl/OpenSwoole + TLS |
| Пакетные микробенчмарки | сотни кейсов | нет аналога | Покрытие широкое, но статистика/пороги недостоверны |

---

## 6. Полнота фреймворка

### Что действительно есть

- 76 пакетов (75 с `src/` + метапакет `http`), у всех README, API reference (76 файлов), MkDocs-сайт, English overview и гайды.
- Зависимости/лицензии/манифесты валидны; PSR-4 чистый; `check-package-dependencies.php` подтверждает отсутствие циклов и нарушений слоёв.
- Функционально покрыты: HTTP/1.1 + HTTP/2 + h2c + TLS/ALPN + сжатие gzip/deflate/zstd/brotli + SSE + Range/ETag + static + multipart + CORS + response cache + maintenance; HTTP-клиент PSR-18 с HTTP/2/ALPN/push; QUIC/TLS1.3/HTTP3/QPACK/WebTransport-h3/h2; WebSocket; DNS; PostgreSQL/MySQL/SQLite/MongoDB + ORM/ODM + миграции/сиды; PSR-6/16 кэш + Redis + response cache; очереди/планировщик/события/state machine; сессии/cookies/CSRF/rate-limit/RBAC/audit/2FA/WebAuthn/passkeys/OAuth2-server/client/OIDC/JWT/encryption; WebDAV Class 2; OpenAPI 3.1 генерация+валидация; наблюдаемость (health, Prometheus, W3C tracing, OTLP, access log, profiler); mailer SMTP/DKIM; testing/Factory/Fake; observability instrumentation.

### Пробелы и расхождения

| Область | Заявлено/ожидается | Фактически |
|---|---|---|
| Релизы/поставка | `composer require renesans/*`, версия `0.1.0` | Нет git-тегов/релизов/Packagist/split; у 76 пакетов нет своих LICENSE/CHANGELOG; версии только в path-репозитории |
| Тесты пакетов | Независимость пакетов | У 10 пакетов нет своих `tests/`, часть тестов лежит в родительских (`http/tests`), dev-зависимости не объявлены/не проверяются |
| CI-качество | «PHPStan 0 ошибок, baseline пуст, гигиена чистая» | `check-code-hygiene.php` FAIL 53; PHPStan/coverage-гейт не проверены в этом аудите; ops/SAST/SBOM/image-scan/secret-scan отсутствуют |
| Документация | 20 ServiceProvider, 13/15 redis-suggest, свежий API ref | Фактически 17 (+алиас), 16 redis-suggest; mkdocs игнорирует битые ссылки; `.github/README.md` расходится с CI |
| HTTP-сервер | Полный PSR-15, HTTP/2, TLS, WebSocket | Нет trailers в HTTP/2; h2c upgrade сохраняет connection-specific/mixed-case; нет TLS/HTTPS бенчмарков; FrankenPHP не запускается в benchmark-образе (glibc) |
| QUIC/TLS/HTTP3/WT | QUIC v1, TLS 1.3, HTTP/3, WebTransport draft-17/h2 draft-16 | Много недоделанных проверок (см. P1): валидация HTTP/3-заголовков, QPACK blocked streams, WebTransport flow control/draft-17, H2 WT SETTINGS, HTTPS/3-сеть не бенчмаркается; нет распределённого 0-RTT replay cache |
| DNS | Корутиновый клиент с кешем | Нет DNSSEC, 0x20, валидации ответа/источника; синхронный резолв hostname nameserver |
| OAuth2/OIDC | Полноценные сервер/клиент/RP | Нет SQL-адаптеров device/PAR/JWKS-части; потеря DPoP/JKT, PAR, jwks; отсутствуют некоторые конформанс-проверки JARM/request object/introspection/`c_hash`/`auth_time`; нет rate-limit PAR/device |
| ORM/БД | DataMapper, soft delete, eager, пагинация | Soft-delete сломан в QueryBuilder/коллекциях/прокси; нет изоляции транзакций на общих соединениях; `lastInsertId` race; MySQL protocol/лимиты; Mongo unbounded cursor/pool; ODM N+1 |
| Security-стек | Fail-closed по умолчанию | DPoP обход, `Gate` short-circuit, права API-токенов, password reset без отзыва, `ClientIpResolver` spoofing; skeleton: бессрочные API-токены, in-memory rate limit, `LOG_LEVEL=debug` |
| WebDAV | Class 2 с distributed locks | Гонка write-lock vs изменения, неограниченный PUT в память, md5 на каждый stat, symlink TOCTOU, lost update PROPPATCH, потеря source при MOVE |
| Testing/DX | In-process TestClient, fakes, Factory | auto-CSRF не переносит cookie, FakeHttpClient несовместим с WebhookDispatcher, Factory обходит конструктор |
| Бенчмарки | Сравнение с 7 конкурентами, пороги, CI | TODO P2 не реализован; конкурентов нет для HTTP-клиента/HTTP2/фич; FrankenPHP сломан; пороги ×6–8; гейт ложнозелёный; свежий `quic` бенчмарк падает |
| Стек/профили | PHP 8.6 NTS/JIT | Локально PHP 8.5.14; benchmark-образ без gd/intl/zip/exif/gmp; сервисные группы без сервисов |

> **Пометка актуальности (2026-12-31):** таблица описывает состояние на 2026-12-30. На
> 2026-12-31 у всех 76 пакетов есть `LICENSE`/`CHANGELOG.md`, релиз `0.1.0` выпущен
> (monorepo-only, без Packagist), ограничения «локальный PHP 8.5.14 / не проверено динамически»
> относились к дате аудита — полный прогон с сервисами выполнен в CI. Исторические находки и
> оценки сохранены без переписывания.

### Намеренные ограничения (не баги, но фиксируем)

- API-only позиционирование: нет шаблонизатора/HTML-слоя (в планах отдельный асинхронный шаблонизатор), нет адаптеров PHP-FPM/RoadRunner — только собственный `renesans/runtime`.
- Один процесс — один event loop; масштабирование воркерами через `SO_REUSEPORT`.
- QUIC/WebTransport-h2 основаны на нефинальных драфтах (draft-17/draft-16), часть error codes отображена условно.

---

## 7. Приоритетный план работ

### Этап 0 — P0 (блокеры релиза, 1–2 недели)

1. **QUIC/HTTP3:**
   - перехватывать `Throwable`/`InvalidArgumentException` на границе UDP (`QuicServer::handleDatagram`, `QuicClient`), не ронять worker;
   - мигрировать соединение только после аутентификации пакета и валидации пути (`PATH_CHALLENGE`/`PATH_RESPONSE`), не сохранять `addressValidated` до подтверждения;
   - ввести жёсткие лимиты буферов CRYPTO/stream/ранних WT-потоков/датаграмм, исправить flow control (кредит = реально освобождённое место), заменить O(n²) reassembly на структуру с offset/интервалами;
   - закрывать соединение с корректным H3/QUIC error code при протокольных ошибках; добавить fuzz/DoS-тесты и лимит по памяти соединения.
2. **Redis cache:** `RedisStore::clear()` не должен матчить общий префикс; ввести отдельный несмешиваемый namespace (например, `prefix . 'cache:'` + случайный/фиксированный scope) или явный запрет пустого/слишком широкого префикса; тест «clear cache не трогает session/queue/features/rate-limit»; `CacheServiceProvider` — безопасный дефолт.
3. **ORM/миграции:** soft-delete по имени колонки с квотированием через metadata/SqlHelper; `MigrationLock` — pin отдельного соединения (не пула) или dedicated connection + корректный release; тесты на кастомные колонки и конкуренцию.
4. **Auth SQL/Dpop:** сохранять/поднимать `dpopJkt` во всех SQL-адаптерах (code/access/refresh) и проверять при DPoP-валидации; тест «украденный токен без DPoP-ключа отклонён»; заодно `requirePushedAuthorizationRequests`/`jwks`.
5. **Benchmark gate:** режим брать из `config.quick`/`mode`; `--quick` только legacy override; проверять `warnings`/`non_2xx`/`socket_errors`/отсутствие `errors` как FAIL; не включать ошибочные запросы в `ops_per_sec`; self-tests на оба P0 и на синтетическую деградацию −25/−50%.

### Этап 1 — P1 (2–4 недели)

- **HTTP/HTTP2/WS/HTTP-client:** исправить 5 P1 в каждом направлении (Host/cache poisoning, maintenance, Set-Cookie cache, ExceptionMapper, H2 timeout; Host smuggling, WS defaults/timeout/Hub timeout; decompression bomb, H2 session isolation, cross-origin credentials, push setting, canonical IP filter).
- **Runtime/loop/reflection/server/dns/runtime/dev-server:** валидация DNS-ответов (question/opcode/source/TCP ID, 0x20), асинхронный резолв nameserver; лимит watcher'ов/корутин/буферов, read-watcher только при активном читателе + глобальный бюджет; валидный TLS reload через предварительный SSL-контекст; readiness/health-check и error-канал command-воркеров; re-arm watch файлов/корней; исправить отмену/`Mutex`/`TaskGroup` и EINTR.
- **Data/services:** `lastInsertId` scoped per-coroutine, MySQL таймаут закрывает соединение + лимит ответа, `CriteriaCompiler` валидация операторов, soft-delete в связях/прокси, transaction isolation на raw-соединениях, Mongo cursor/pool; очередь: не блокироваться на malformed payload, lease renewal через декоратор, session lock, scheduler lock renewal, redact URL в трейсах, запрет редиректов с auth-заголовками/HTTPS-only OTLP.
- **Auth/OAuth/OIDC/WebDAV/app:** `Gate` не short-circuit, права API-токенов, отзыв сессий при reset, `ClientIpResolver` строгий (один источник + доверенная цепочка), auth code reuse/refresh race/`sub`/device CSRF, OpenAPI cache/fail-open/duplicate query, UploadManager/S3/ConfigCache/shutdown, WebDAV lock serialization + лимит PUT.
- **CI/архитектура:** починить `check-code-hygiene` (комментарии-обоснования или обработка ошибок), синхронизировать docs/README/mkdocs links, добавить проверку dev-зависимостей/тестов пакетов, LICENSE/CHANGELOG в пакеты или явная monorepo-политика; пин actions/Docker digest, SAST/secret/SBOM.

### Этап 2 — P2 и производительность (параллельно/после)

- Вынести общий benchmark harness (`BenchmarkRunner`/`Stats`), warmup + ≥3–5 повторов, median/stdev/CV/min/max, единые метаданные (`php_version`, `sapi`, `zts`, `jit.on`, `cpu_count`, `load_start/end`, `mode`, `run_id`, `git_commit`), атомарная запись отчётов; quiet-host guard + `taskset`; пересъёмка и калибровка порогов (целевой запас 1.3–2×, p99-пороги, memory per-case); добавить конкурентов для HTTP-клиента/HTTP2/фич, TLS/HTTPS, QUIC/HTTP3 по сети, multi-worker/soak; починить FrankenPHP (образ/glibc или исключить из сравнения), `quic`-бенчмарк (serverName), сервисные группы (требовать сервисы в CI).
- Декомпозировать `quic` (TLS/сертификаты, QUIC-транспорт, HTTP/3, WebTransport), устранить дублирование Base64Url/Huffman/IP, ввести общий контракт HTTP-исключений, ограничить статические кэши/LRU.
- Добавить отсутствующие собственные тесты пакетов и включить `oauth2-server`/`oidc`/`webauthn`/`two-factor`/БД в `CRITICAL_PACKAGES` с branch/line floor.
- Функциональные доборы: DNSSEC/0x20, trailers в H2, H2 WT settings, OAuth2 PAR/device/JARM conformance, TLS/HTTPS-бенчмарки, mTLS настройки сервера, WebDAV streaming/лимиты, skeleton production defaults.

---

## 8. Артефакты и как воспроизвести

- Детальные отчёты аудиторов: `/tmp/opencode/audit/w1-*.md`, `w2-*.md`, `w3-*.md`, `w4-*.md`.
- Свежие бенчмарки: `/tmp/opencode/audit/bench-results/*.json` (копии `run-all`, `run-servers`, `http-client`, `http2`, `http-features`, `packages`), логи и скрипт `/tmp/opencode/audit/run-bench.sh`.
- Исторические срезы для сверки: `benchmarks/results/*`. Перед финальным релизом пересъёмку нужно повторить на тихом хосте (load/CPU < 0.3) с пиннингом CPU и полным PHP-контейнером.
- Рекомендуемые команды верификации после исправлений:
  - `docker compose up -d --wait && docker compose exec php composer install`
  - `docker compose exec php ./vendor/bin/phpunit` (с PCOV и `scripts/check-coverage.php`)
  - `docker compose exec php ./vendor/bin/phpstan analyse --memory-limit=1G`
  - `docker compose exec php php scripts/check-code-hygiene.php`
  - `docker compose exec php ./vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.dist.php --dry-run --diff --using-cache=no`
  - `docker compose -f benchmarks/docker-compose.yml run --rm bench sh -c 'php bin/run-all.php --warmup=2s --duration=10s --connections=100 --threads=2 && php bin/run-servers.php --duration=10s --connections=100 --threads=2 && php bin/run-packages.php'` на тихом хосте, затем `check-thresholds.php` с режимом из отчёта.
