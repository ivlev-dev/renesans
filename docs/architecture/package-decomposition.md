# ADR: границы пакетов и декомпозиция крупных монолитов

- **Статус:** принято (архитектурный риск зафиксирован guard-лимитами и поэтапным планом).
- **Дата:** 2026-12-30.
- **Область:** `renesans/quic`, `renesans/application-bindings`, guard размера пакетов.

## Контекст

Монорепозиторий состоит из 76 пакетов `renesans/*`. Два интеграционных пакета исторически
выросли значительно крупнее остальных:

| Пакет | PHP-файлов | LOC | Объявленных типов | Роль |
|-------|-----------:|----:|------------------:|------|
| `renesans/quic` | 181 | 37 749 | 181 | QUIC v1, TLS 1.3, X.509/валидатор сертификатов, congestion/pacing, HTTP/3 и WebTransport (h3 + h2) |
| `renesans/application-bindings` | 83 | 14 724 | 81 | ServiceProvider'ы, `ConsoleKernel`, консольные команды и генераторы для доменных пакетов |
| `renesans/orm` | 63 | 14 236 | 63 | ORM: metadata, mapping, DQL/query builder, schema, proxy |
| `renesans/http-core` | 84 | 12 687 | 84 | Прикладной HTTP-слой: router, middleware, CORS, compression, cache, static, SSE, errors |
| `renesans/oauth2-server` | 94 | 10 392 | 94 | OAuth2 server (flows, endpoints, token services) |

`renesans/quic` содержит несколько протокольных слоёв в одном namespace `Renesans\Quic\`:
`Tls` (55 файлов вместе с `Tls\Internal`, включая `X509`/`CertificateValidator`), `Http3`
(28 файлов с `Internal`), `WebTransport` (30 файлов, включая `WebTransport\Http2\*`), `Frame`,
`Packet`, `Crypto`, `Congestion`, `Transport`, `Internal` и корневые классы соединения.
`renesans/application-bindings` — единственный интеграционный пакет, которому разрешено
зависеть от прикладного слоя (`renesans/application`, `renesans/console`); внутри него
ServiceProvider'ы и команды сгруппированы по доменам (`Cache`, `Session`, `Orm`, `Mailer`,
`Observability`, `Queue`, `Console`, ...), а BC-алиасы старых FQCN провайдеров выдаются через
`src/aliases.php`.

Полная декомпозиция обоих пакетов одним изменением создаёт высокий BC-риск: публичные FQCN
используются в конфигурации приложений, `ServiceProvider`-классах, скелетоне и тестах;
нарушение namespace/autoload или графа зависимостей ломает пользовательские приложения.
Поэтому принято решение о поэтапной декомпозиции с namespace-преемственностью и guard-лимитом,
который не даёт монолитам расти дальше.

## Решение

1. Ввести guard размера пакетов `scripts/check-package-size.php` (CI job `static-analysis`,
   `make size-check`). Он считает для каждого `packages/<pkg>/src` число PHP-файлов, LOC и
   объявленных классов/интерфейсов/трейтов/enum, печатает топ пакетов и завершается с кодом 1
   при превышении лимита.
2. Зафиксировать дефолтные лимиты для новых и небольших пакетов: **45 файлов / 6500 LOC /
   45 типов**. Для существующих крупных пакетов действуют явные baseline-лимиты с запасом на рост.
3. Зафиксировать поэтапный план выделения подпакетов из `quic` и `application-bindings` без
   изменения публичных FQCN; метапакет `renesans/quic` (и при необходимости
   `renesans/application-bindings`) остаётся совместимым фасадом, устанавливающим подпакеты.
4. Начинать декомпозицию при срабатывании триггеров ниже; повышение baseline-лимита без
   декомпозиции допускается только отдельным PR с обновлением этого ADR и обоснованием.

## Guard-лимиты

Текущие значения и baseline-лимиты (запас 15–25% на рост; значения — на момент принятия ADR):

| Пакет | Файлы | Лимит | LOC | Лимит | Типы | Лимит |
|-------|------:|------:|----:|------:|-----:|------:|
| `quic` | 181 | 220 | 37 749 | 46 000 | 181 | 220 |
| `application-bindings` | 83 | 105 | 14 724 | 18 000 | 81 | 100 |
| `http-core` | 84 | 105 | 12 687 | 15 500 | 84 | 105 |
| `oauth2-server` | 94 | 120 | 10 392 | 13 000 | 94 | 120 |
| `orm` | 63 | 80 | 14 236 | 17 000 | 63 | 80 |
| `observability` | 66 | 85 | 8 346 | 10 500 | 66 | 85 |
| `webdav` | 58 | 75 | 6 946 | 8 500 | 58 | 75 |
| `oidc` | 52 | 68 | 6 552 | 8 000 | 52 | 68 |
| `auth` | 50 | 65 | 6 533 | 8 000 | 50 | 65 |
| `mailer` | 48 | 60 | 4 691 | 6 000 | 48 | 60 |
| `openapi` | 46 | 60 | 8 674 | 11 000 | 46 | 60 |
| `validation` | 46 | 60 | 3 567 | 5 000 | 46 | 60 |
| `http-client` | 39 | 52 | 9 933 | 12 000 | 39 | 52 |
| `http-server` | 37 | 50 | 8 403 | 10 500 | 37 | 50 |

Лимиты хранятся в `PACKAGE_SIZE_BASELINE` в `scripts/check-package-size.php`. Пакеты без
`src/` (метапакет `renesans/http`) в расчёт не входят. Скрипт имеет `--self-test` (проверка
подсчёта метрик, срабатывания baseline и дефолтных лимитов на временном дереве) и `--top=N`.

Правила изменения лимитов:

- превышение любого лимита — ошибка CI (`exit 1`), а не предупреждение;
- при достижении **90%** любого baseline-лимита скрипт печатает предупреждение о необходимости
  начать этап декомпозиции по этому ADR;
- понижение лимита после выделения подпакета выполняется в том же PR, что и декомпозиция;
- повышение baseline-лимита допускается только с обновлением таблицы в этом ADR, ссылкой на
  причину (например, новый RFC/протокол) и подтверждением, что декомпозиция запланирована;
- для нового пакета baseline-лимит не добавляется, пока он не превысил дефолтные значения.

## Триггеры начала декомпозиции

Декомпозиция начинается при любом из условий:

1. Любое измерение пакета превышает 90% baseline-лимита или приближается к жёсткому лимиту
   (для `quic` — 220 файлов/220 типов/46 000 LOC; для `application-bindings` — 105/100/18 000).
2. Возникла потребность в независимом версионировании или независимой поставке слоя
   (например, TLS/X.509 нужен вне QUIC, HTTP/3 или WebTransport выделяются в отдельный релиз).
3. Пакет стал узким местом сопровождения: частые конфликты в PR, невозможно изолировать
   изменения протокольного слоя от интеграционного, или новый протокол (финальный
   WebTransport over HTTP/3/H2, новый RFC HTTP/3) требует отдельной зоны ответственности.
4. Пакет нарушает дисциплину зависимостей или не проходит guard иначе, чем управляемым
   переносом кода в подпакет.

Обычное добавление класса/файла в пределах baseline-лимита триггером не является.

## Поэтапная декомпозиция `renesans/quic`

Цель — разделить монолит на слои с однонаправленными зависимостями, сохранив публичный
namespace `Renesans\Quic\...` и все существующие FQCN. Метапакет `renesans/quic` остаётся
точкой входа и требует все подпакеты (аналог `renesans/http` → `http-core` + `http-server`).
Каждый этап — отдельный PR: перенос файлов, узкие PSR-4 префиксы в `composer.json` подпакетов,
перенос/разделение тестов, обновление `check-package-dependencies.php`, `generate-api-reference.php`
и `docs/reference/api`.

### Этап 1. TLS 1.3 и X.509 → `renesans/quic-tls`

- Перенести `Renesans\Quic\Tls\*` (`Tls13Client`/`Tls13Server`, handshake/record/key schedule,
  `TlsSignature`, session tickets, `Tls\Internal\*`, `X509`, `CertificateValidator`,
  `CertificateVerifier`, `FetchUrlPolicy`) в `renesans/quic-tls`.
- Подпакет объявляет PSR-4 `"Renesans\\Quic\\Tls\\": "src/"` (либо сохраняет общий префикс
  `Renesans\Quic\` с уникальными файлами, как в `http-core`/`http-server`); публичные FQCN
  `Renesans\Quic\Tls\...` не меняются.
- `quic-tls` не зависит от `Http3`/`WebTransport`/`Frame`; допустимые зависимости — крипто-примитивы
  (`Crypto`, OpenSSL), `event-loop`/`coroutine`, `dns`/`network-policy`/`http-client` только для
  OCSP/AIA-загрузки, `server` — при необходимости транспортного TLS-слоя. Граф проверяется
  `scripts/check-package-dependencies.php`.
- X.509/`CertificateValidator` выделяются внутри `quic-tls` как отдельный модуль
  (`Renesans\Quic\Tls\...`); если появится повторное использование вне TLS, следующим шагом
  допускается вынести их в `renesans/quic-x509` при условии сохранения ацикличности и FQCN.
- Критерии готовности: `quic` требует `quic-tls`, тесты TLS/X.509 перенесены и проходят,
  API reference не изменился по FQCN, guard-лимит `quic` понижен.

### Этап 2. QUIC-core → `renesans/quic-core`

- Выделить транспортное ядро: `QuicConnection`, `QuicServer`, `QuicClient`, `Packet\*`, `Frame\*`,
  `Crypto\*`, `Transport\*`, `Congestion\*`, `Internal\*`, наблюдаемость QUIC.
- Подпакет зависит от `event-loop`, `server`, `coroutine`, `network-policy`, `quic-tls`;
  `quic-tls` не должен зависеть от `quic-core` (цикл запрещён).
- `Renesans\Quic\*` (корневые классы) и `Renesans\Quic\Packet\...` сохраняют FQCN.
- Критерии готовности: HTTP/3 и WebTransport зависят только от `quic-core`, `quic` остаётся
  метапакетом, integration-тесты QUIC/HTTP3/WebTransport зелёные.

### Этап 3. HTTP/3 → `renesans/http3`

- Перенести `Renesans\Quic\Http3\*` (`Http3Connection`, frame parser/codec, QPACK, priorities,
  push, exceptions) в `renesans/http3`; зависимость только от `quic-core`, `http2` (для
  HPACK Huffman/общих примитивов при необходимости), `http-message`.
- Namespace `Renesans\Quic\Http3\...` сохраняется на первом этапе; если позже потребуется
  переименование в `Renesans\Http3\...`, оно делается только с BC-алиасами (`class_alias` из
  `aliases.php`/`suggest` guard), старые FQCN удаляются не раньше мажорного релиза.
- Критерии готовности: `quic-core` не содержит HTTP/3-кода, WebTransport-h3 использует
  `http3`, QPACK-тесты и HTTP/3 integration-тесты проходят.

### Этап 4. WebTransport → `renesans/webtransport`

- Выделить `Renesans\Quic\WebTransport\*`, включая h3-сессии/капсулы и
  `WebTransport\Http2\*` (адаптер WebTransport over HTTP/2). Зависимости: `http3` (для h3),
  `http2` (для h2-адаптера), `quic-core`/`server`, `http-message`, `event-loop`.
- Если h2-адаптер логичнее принадлежит `renesans/http2`, допустим перенос с BC-алиасами;
  предпочтительно оставить его в `webtransport` с узким PSR-4 префиксом, чтобы не расширять
  `http2` и сохранить FQCN `Renesans\Quic\WebTransport\Http2\...`.
- После этапа `renesans/quic` — метапакет (type `metapackage`, без `src/`) с `require` на
  `quic-tls`, `quic-core`, `http3`, `webtransport` и сохранённым namespace-контрактом.

## Поэтапная декомпозиция `renesans/application-bindings`

Цель — разделить интеграционный слой по доменам, не меняя FQCN
`Renesans\Bindings\...` и BC-алиасы провайдеров в старом namespace `Renesans\*`.
`renesans/application-bindings` остаётся совместимым фасадом (библиотека или метапакет с
`aliases.php`, загружаемым через `autoload.files`) и требует подпакеты.

### Этап 1. Низкосвязанные сервисы → `renesans/application-bindings-services`

- Вынести провайдеры без собственных `Internal\*`-хелперов и команд: `Cache`, `Session`, `Csrf`,
  `Events`, `Logger`, `Mailer`, `Filesystem`, `Webhooks`, `WebSocket`, `Security`.
- Сохранить namespace `Renesans\Bindings\...` и BC-алиасы через `aliases.php`
  (`Renesans\Cache\CacheServiceProvider` → `Renesans\Bindings\Cache\CacheServiceProvider` и т.п.);
  новые подпакеты объявляют узкие PSR-4 префиксы и `files` с alias-файлом только для своих
  старых FQCN, либо алиасы остаются в фасаде.
- Каждый новый интеграционный подпакет добавляется в allowlist слоёв
  `scripts/check-package-dependencies.php` (зависимость от `application`/`console` разрешена
  только интеграционным пакетам, baseline слоёв остаётся пустым).

### Этап 2. Observability/Features/RateLimit → `renesans/application-bindings-observability`

- Перенести провайдеры с декомпозированными `Internal\*`-хелперами: `Observability`,
  `Features`, `RateLimit` (6–10 helper-классов каждый) в отдельный подпакет; публичные FQCN
  `Renesans\Bindings\Observability\...` и т.д. сохраняются.

### Этап 3. Консоль → `renesans/application-bindings-console`

- Вынести `ConsoleKernel`, команды `about`/`route:list`/`make:*`, генераторы и
  `Console\Command\*` в `renesans/application-bindings-console`; фасад подключает подпакет и
  сохраняет классы `Renesans\Bindings\Console\*`.

### Этап 4. Data-провайдеры → `renesans/application-bindings-data`

- Вынести `Orm` (включая `Orm\Command`, `Orm\Provider` и алиас `OrmServiceProvider`),
  `Migrations`, `Queue`, `Scheduler`; после этапа фасад `application-bindings` не содержит
  `src/` (или содержит только `aliases.php`) и требует подпакеты.

Критерии готовности каждого этапа: BC-алиасы покрыты тестами (включая `class_exists` старых
FQCN), `skeleton` и интеграционные тесты проходят, `scripts/check-package-dependencies.php`
зеленеет, API reference и `docs/reference/packages.md` синхронизированы, guard-лимит
`application-bindings` понижен.

## Правила BC-алиасов и namespace-преемственности

- **Предпочтительно сохранять namespace и FQCN** при переносе (как в `http-core`/`http-server`:
  оба пакета делят `Renesans\Http\` без одноимённых классов). Для этого подпакеты объявляют
  узкие PSR-4 префиксы; дублирование FQCN между пакетами запрещено и проверяется тестами/CI.
- **Если FQCN меняется** (например, новый namespace `Renesans\Http3\...`), старый FQCN
  сохраняется через `class_alias` в `aliases.php`, подключаемом через `autoload.files`; алиас
  должен быть идемпотентным (`class_exists`/`interface_exists` guard) и не попадать в
  сгенерированный API reference как отдельный публичный тип.
- **Старые FQCN удаляются только в мажорном релизе** после минимум одного минорного релиза с
  алиасами и записи в `CHANGELOG.md`; до этого они входят в BC-контракт.
- Провайдеры и команды, перенесённые из доменных пакетов, сохраняют алиасы старого
  namespace (`Renesans\*` → `Renesans\Bindings\*`) в `application-bindings` согласно
  существующему `src/aliases.php`.

## Проверки и последствия

- Guard: `php scripts/check-package-size.php` (в CI job `static-analysis`, локально
  `make size-check`), self-test `php scripts/check-package-size.php --self-test`.
- После каждого этапа: `composer validate --strict`, `php scripts/check-package-dependencies.php`,
  `php scripts/check-code-hygiene.php`, PHPStan level 8, полный PHPUnit (включая `skeleton`),
  `php scripts/generate-api-reference.php` и `mkdocs build --strict --config-file docs/mkdocs.yml`,
  затем `php scripts/check-package-size.php`.
- Риск: преждевременная декомпозиция усложняет навигацию и дублирует метапакеты; поэтому
  этапы выполняются только по триггерам, а не «большим взрывом». Обратимость: перенос файлов в
  рамках сохранённого namespace обратим без BC-лома; алиасы снимаются только мажорным релизом.

## Ссылки

- [`docs/architecture/overview.md`](overview.md) — обзор слоёв и дисциплины зависимостей.
- [`docs/reference/packages.md`](../reference/packages.md) — справочник пакетов и namespace.
- `scripts/check-package-size.php` — guard размера пакетов.
- `scripts/check-package-dependencies.php` — граф зависимостей, расширения, слои.
