# renesans/http2

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

HTTP/2-кодек и общий переиспользуемый connection-слой для Renesans: фреймы, инкрементальный парсер потока фреймов, HPACK (кодирование/декодирование заголовков, Huffman, целочисленное кодирование, статическая таблица), служебные кадры управления, валидация заголовков, а также общие state machine-компоненты для HTTP/2-сервера, HTTP/2-клиента и WebTransport over HTTP/2. Без внешних зависимостей (только PHP 8.6) и без I/O — транспорт/PSR-диспетчеризация остаются в `renesans/http`, `renesans/http-client` и `renesans/quic`.

Пространство имён: `Renesans\Http2` (кодек) и `Renesans\Http2\Connection` (общий connection-слой).

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/http2":"0.1.0"}}}'
composer require renesans/http2:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Http2\ConnectionPreface;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameParser;
use Renesans\Http2\FrameType;
use Renesans\Http2\GoAway;
use Renesans\Http2\Hpack\HpackDecoder;
use Renesans\Http2\Hpack\HpackEncoder;
use Renesans\Http2\Ping;
use Renesans\Http2\Server\RequestHeaderValidator;
use Renesans\Http2\Settings;

$encoder = new HpackEncoder();
$decoder = new HpackDecoder();

$headerBlock = $encoder->encode([
    [':method', 'GET'],
    [':scheme', 'https'],
    [':authority', 'example.test'],
    [':path', '/items?x=1'],
    ['accept', 'application/json'],
]);
$headers = $decoder->decode($headerBlock);

$head = RequestHeaderValidator::validate($headers);
echo $head->method, ' ', $head->path, ' (', $head->authority, ")\n";

$settings = new Settings(initialWindowSize: 131072, maxFrameSize: 16384);
$settingsFrame = $settings->toFrame();
$settingsFrame->payload; // payload SETTINGS для отправки

$dataFrame = Frame::data(1, 'hello', true);
$wire = FrameCodec::encode($dataFrame);

$parser = new FrameParser();
$frames = $parser->push($wire);
echo $frames[0]->is(FrameType::DATA) ? "DATA\n" : "other\n";
echo $frames[0]->hasFlag(Flags::END_STREAM) ? "END_STREAM\n" : "no end\n";

$ping = Ping::decode(Ping::encode("12345678"));
echo $ping['ack'] ? "ack\n" : "ping\n";

$goAway = GoAway::decode(GoAway::encode(0, ErrorCode::NO_ERROR));
echo $goAway['errorCode'], "\n";
echo strlen(ConnectionPreface::BYTES), "\n";
```

## Фреймы

### Frame

[`Frame`](src/Frame.php) — неизменяемый value-объект: `new Frame(int $type, int $flags, int $streamId, string $payload)`. `$type` — `0..255`, `$flags` — `0..255`, `$streamId` — `0..0x7FFFFFFF`, payload — до 24-битной длины (`0xFFFFFF`). Невалидные значения отклоняются `InvalidArgumentException`.

Методы: `is(FrameType $type): bool`, `hasFlag(int $flag): bool`, `getFrameType(): ?FrameType` (`null` для неизвестных типов). Фабрики: `Frame::data(int $streamId, string $payload, bool $endStream = false)`, `Frame::headers(int $streamId, string $payload, int $flags = 0)`, `Frame::pushPromise(int $streamId, int $promisedStreamId, string $payload = '', int $flags = 0)`, `Frame::settings(string $payload = '', bool $ack = false)`, `Frame::ping(string $opaqueData, bool $ack = false)`, `Frame::goAway(string $payload = '')`, `Frame::rstStream(int $streamId, string $payload)`, `Frame::windowUpdate(int $streamId, string $payload)`.

`Frame::pushPromise()` создаёт `PUSH_PROMISE`: `$streamId` — родительский stream, `$promisedStreamId` — положительный чётный stream ID обещанного потока (`2..0x7FFFFFFF`, иначе `InvalidArgumentException`); в начало payload упаковывается 4-байтовый promised stream ID (big-endian), за ним следует переданный `$payload` (блок заголовков HPACK). Флаги передаются как есть (например `Flags::END_HEADERS`; `END_STREAM` для `PUSH_PROMISE` не используется).

### FrameCodec

[`FrameCodec`](src/FrameCodec.php) — полный кодек 9-байтового заголовка (big-endian: 24-битная длина, 8-битный тип, 8-битные флаги, 32-битный stream ID с маской `0x7FFFFFFF`):

- `FrameCodec::encode(Frame $frame, int $maxFrameSize = FrameCodec::MAX_FRAME_SIZE): string` — сериализует фрейм. Если payload превышает `$maxFrameSize` (или лимит 24-битной длины), бросает `FrameSizeException`.
- `FrameCodec::decode(string $data): Frame` — декодирует ровно один фрейм из строки.
- `FrameCodec::decodeHeader(string $header): array` — разбирает 9-байтовый заголовок.
- Константы: `HEADER_SIZE = 9`, `DEFAULT_MAX_FRAME_SIZE = 16384`, `MAX_FRAME_SIZE = 16777215`.

Неизвестные типы фреймов не считаются ошибкой кодека: возвращается `Frame` с числовым `type` и `getFrameType() === null`.

### FrameParser

[`FrameParser`](src/FrameParser.php) — инкрементальный парсер TCP-потока:

```text
new FrameParser(int $maxFrameSize = FrameCodec::DEFAULT_MAX_FRAME_SIZE)
$parser->push(string $chunk): list<Frame>
```

- Принимает произвольные фрагменты данных (в том числе середину заголовка/фрейма), буферизует остаток и возвращает все полностью полученные фреймы.
- Парсер хранит состояние (до 9 байт заголовка и текущий payload) и не пересканирует ранее полученные байты: каждый байт входного потока обрабатывается один раз, буфер компактизируется без копирования накопленных чанков. `parse()` с callback также сохраняет остаток входных данных при остановке (`return false`).
- Если объявленная длина payload превышает `$maxFrameSize` (`0..16777215`), бросает `FrameSizeException` (наследник `ProtocolException`).
- `getBufferedBytes(): int`, `hasBufferedData(): bool`, `reset(): void`.
- Парсер не проверяет семантику фреймов (порядок, stream ID, флаги) — это задача вызывающего кода.

### Перечисления

- [`FrameType`](src/FrameType.php): `DATA=0`, `HEADERS=1`, `PRIORITY=2`, `RST_STREAM=3`, `SETTINGS=4`, `PUSH_PROMISE=5`, `PING=6`, `GOAWAY=7`, `WINDOW_UPDATE=8`, `CONTINUATION=9`.
- [`Flags`](src/Flags.php): `END_STREAM=0x1`, `ACK=0x1`, `END_HEADERS=0x4`, `PADDED=0x8`, `PRIORITY=0x20`.
- [`ErrorCode`](src/ErrorCode.php): `NO_ERROR=0`, `PROTOCOL_ERROR=1`, `INTERNAL_ERROR=2`, `FLOW_CONTROL_ERROR=3`, `SETTINGS_TIMEOUT=4`, `STREAM_CLOSED=5`, `FRAME_SIZE_ERROR=6`, `REFUSED_STREAM=7`, `CANCEL=8`, `COMPRESSION_ERROR=9`, `CONNECT_ERROR=10`, `ENHANCE_YOUR_CALM=11`, `INADEQUATE_SECURITY=12`, `HTTP_1_1_REQUIRED=13`.

### ConnectionPreface

[`ConnectionPreface`](src/ConnectionPreface.php): `ConnectionPreface::BYTES` — клиентский префейс HTTP/2 `"PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n"` (24 байта).

### Служебные кадры

- [`Settings`](src/Settings.php): неизменяемый объект с опциями `headerTableSize` (`4096`), `enablePush` (`true`), `maxConcurrentStreams` (`Settings::UNLIMITED = 4294967295` — изменилось с `0`), `initialWindowSize` (`65535`), `maxFrameSize` (`16384`), `maxHeaderListSize` (`0`). `toFrame(bool $ack = false): Frame` — кодирует все параметры (при `ack: true` — пустой `SETTINGS` с флагом `ACK`). `Settings::fromFrame(Frame $frame): self` — строго проверяет тип, stream ID 0, отсутствие `ACK` (`ACK` не несёт настроек и отклоняется исключением `ProtocolException`, раньше возвращались defaults/игнорировался), кратность payload 6 байтам (`FrameSizeException`) и диапазоны значений (`ENABLE_PUSH` 0/1, `INITIAL_WINDOW_SIZE <= 2147483647`, `MAX_FRAME_SIZE` 16384..16777215); неизвестные идентификаторы игнорируются. `Settings::isAck(Frame $frame): bool`.
  - **BC:** проверяйте `Settings::isAck($frame)` до `Settings::fromFrame()`; дефолтный `maxConcurrentStreams` теперь `UNLIMITED` (`0xFFFFFFFF`), при необходимости явно ограничивайте его в `Settings`/`HttpServerOptions`.
- [`Ping`](src/Ping.php): `encode(string $opaqueData = '', bool $ack = false): Frame` — пустая строка заменяется 8 нулевыми байтами, неверная длина — `InvalidArgumentException`. `decode(Frame $frame): array{opaqueData: string, ack: bool}` — проверяет тип, stream ID 0 и длину 8.
- [`GoAway`](src/GoAway.php): `encode(int $lastStreamId, ErrorCode|int $errorCode, string $debugData = ''): Frame` (code — до `0xFFFFFFFF`); `decode(Frame $frame): array{lastStreamId: int, errorCode: int, debugData: string}` — stream ID 0, payload не меньше 8 байт.
- [`RstStream`](src/RstStream.php): `encode(int $streamId, ErrorCode|int $errorCode): Frame` (stream ID `1..0x7FFFFFFF`); `decode(Frame $frame): int` — stream ID не 0, payload ровно 4 байта.
- [`WindowUpdate`](src/WindowUpdate.php): `encode(int $streamId, int $increment): Frame` (increment `1..0x7FFFFFFF`, stream ID 0 — всё соединение); `decode(Frame $frame): array{streamId: int, increment: int}` — payload 4 байта, нулевой increment — ошибка протокола.

Все `decode*` при нарушении формата/типа/области применения бросают `ProtocolException`.

## Общий connection-слой

Пространство имён `Renesans\Http2\Connection` содержит переиспользуемый движок состояния HTTP/2-соединения, на который переведены `renesans/http`, `renesans/http-client` и `renesans/quic` (WebTransport over HTTP/2 draft-16). Транспорт, PSR-диспетчеризация, PSR-18 и WebTransport capsules/session events остаются в соответствующих стек-пакетах.

- [`Role`](src/Connection/Role.php) — ролевая политика `Server`, `Client`, `WebTransportServer`, `WebTransportClient`: parity локальных/удалённых stream ID, ожидание preface, допустимость Server Push и extended CONNECT.
- [`ConnectionError`](src/Connection/ConnectionError.php) — ошибка соединения/потока с `ErrorCode`, `streamId` и признаком `streamError`; наследует `Http2Exception`. [`FrameValidator::mapException()`](src/Connection/FrameValidator.php) единообразно отображает исключения на `PROTOCOL_ERROR`, `FRAME_SIZE_ERROR`, `COMPRESSION_ERROR`, `FLOW_CONTROL_ERROR` и т.п.
- [`SettingsState`](src/Connection/SettingsState.php) — стандартные и raw/extension SETTINGS, частичные локальные обновления, валидация значений, ACK-упорядоченные снимки локальных настроек (`ackedLocalSetting()`, `ackedLocalExtraSettings()`), применение входящих SETTINGS с сохранением неуказанных значений и корректными кодами ошибок (`FRAME_SIZE_ERROR` для ACK с payload/некратной длины, `FLOW_CONTROL_ERROR` для `INITIAL_WINDOW_SIZE > 2^31-1`, `PROTOCOL_ERROR` для недопустимых значений). [`SettingsUpdate`](src/Connection/SettingsUpdate.php) и [`LocalSettingsSnapshot`](src/Connection/LocalSettingsSnapshot.php) — результаты применения и ACK-снимки.
- [`Stream`](src/Connection/Stream.php) и [`StreamState`](src/Connection/StreamState.php) — общие поля потока (id, `localInitiated`, окна `sendWindow`/`receiveWindow`, pending credit, headers/end-stream флаги, reset) и переходы `Idle` → `Open` → `HalfClosedLocal`/`HalfClosedRemote` → `Closed` с helpers `markHeadersSent/Received`, `markLocalEnd`, `markRemoteEnd`, `markReset`.
- [`StreamRegistry`](src/Connection/StreamRegistry.php) — таблица активных потоков с роль-зависимыми проверками parity/idle/previously-opened, выделением локальных ID, учётом `lastPeerStreamId`/`lastLocalStreamId` и подсчётом активных локальных/удалённых потоков.
- [`FlowControl`](src/Connection/FlowControl.php), [`FlowControlConfig`](src/Connection/FlowControlConfig.php) — send/receive окна соединения и потоков, `WINDOW_UPDATE` credit accounting с настраиваемыми threshold/low-watermark, backpressure-удержанием, overflow-проверками, применением `INITIAL_WINDOW_SIZE` delta ко всем потокам и реестром withheld-credit (`withholdStreamCredit`/`releaseStreamCredit`/`clearStreamCredit`).
- [`HeaderBlockAssembler`](src/Connection/HeaderBlockAssembler.php), [`HeaderBlock`](src/Connection/HeaderBlock.php), [`HeaderBlockType`](src/Connection/HeaderBlockType.php) — сборка `HEADERS`/`PUSH_PROMISE` + `CONTINUATION`, снятие padding/priority, лимиты размера блока и числа CONTINUATION, `reset()`.
- [`HeaderValidator`](src/Connection/HeaderValidator.php) — проверка имён/значений полей, запрещённых connection-specific заголовков, `TE`, валидация списков request/response/trailers и extended CONNECT, размер header list; [`HpackBlockScanner`](src/Connection/HpackBlockScanner.php) — лёгкий pre-scan HPACK-блока до декодирования для ограничения amplification и раннего отсечения обрезанных представлений.
- [`FrameValidator`](src/Connection/FrameValidator.php) — общие проверки/декодирование `PING`, `RST_STREAM`, `GOAWAY`, `WINDOW_UPDATE`, `DATA` padding, `PRIORITY`/HEADERS priority; [`PriorityStore`](src/Connection/PriorityStore.php) — ограниченное (по умолчанию 256 записей) хранилище приоритетов.
- [`ConnectionCore`](src/Connection/ConnectionCore.php) — агрегат `Role` + `SettingsState` + `StreamRegistry` + `FlowControl` + `HeaderBlockAssembler` + `PriorityStore` для проводных connection-классов.

Пример:

```php
use Renesans\Http2\Connection\ConnectionCore;
use Renesans\Http2\Connection\Role;
use Renesans\Http2\Settings;

$core = new ConnectionCore(Role::Client, new Settings(enablePush: false));
$stream = new \Renesans\Http2\Connection\Stream(1, true, $core->flow->peerInitialWindowSize());
$core->streams->add($stream);
$core->streams->markLocalStreamId(1);
$frame = $core->settings->initialLocalFrame();
```

## HPACK

Пространство имён `Renesans\Http2\Hpack`. Кодирование и декодирование заголовков представлены в виде списка пар `array{0: string, 1: string}` (порядок сохраняется, имена не нормализуются).

### HpackEncoder / HpackDecoder

- `new HpackEncoder(int $maxTableSize = 4096)` и `new HpackDecoder(int $maxTableSize = 4096)`; отрицательный размер — `InvalidArgumentException`.
- `HpackEncoder::encode(array $headers): string` — применяет статическую таблицу (61 запись), динамическую таблицу с инкрементальной индексацией, эвристическое Huffman-кодирование (только если строка получается короче) и literal-представления. Заголовки `authorization`, `proxy-authorization`, `cookie` всегда кодируются literal without indexing и не попадают в динамическую таблицу. Значения чувствительных заголовков (`authorization`, `proxy-authorization`, `cookie`, `set-cookie`) не помещаются в общий статический кеш строковых представлений. При изменённом максимальном размере таблицы первым в блоке выводится dynamic table size update.
- `HpackDecoder::decode(string $headerBlock, ?int $maxFieldCount = null, ?int $maxHeaderListBytes = null): array` — декодирует индексированные и литеральные поля, Huffman и не-Huffman строки, обновления размера динамической таблицы (только в начале блока, значение не больше разрешённого максимума; иначе `CompressionException`). По умолчанию действуют лимиты `DEFAULT_MAX_FIELD_COUNT` (65536 полей) и `DEFAULT_MAX_HEADER_LIST_BYTES` (16 МиБ); их можно задать в конструкторе (`new HpackDecoder(int $maxTableSize = 4096, int $maxFieldCount = 65536, int $maxHeaderListBytes = 16777216)`), через `setLimits()` или аргументы `decode()` (0 — без лимита). Повреждённые/оборванные данные, выход за границы таблицы и превышение лимитов дают `CompressionException`; при ошибке состояние динамической таблицы и счётчики последнего блока откатываются к состоянию до вызова.
- Управление таблицей: `setMaxTableSize(int $size): void`, `getMaxTableSize(): int`, `getTableSize(): int`, `getDynamicTable(): array`; у декодера дополнительно `reset(): void`. Размер записи считается как `strlen(name) + strlen(value) + 32` (`ENTRY_OVERHEAD`).
- Экземпляры stateful: для каждого направления соединения (клиент→сервер и сервер→клиент) нужен свой encoder/decoder, сохраняющий динамическую таблицу между блоками заголовков.
- Encoder **не** приводит имена к нижнему регистру и не валидирует их — это ответственность протокольного слоя.

### Вспомогательные классы

- [`HpackInteger`](src/Hpack/HpackInteger.php): `encode(int $value, int $prefixBits, int $prefix = 0): string`, `decode(string $data, int &$offset, int $prefixBits): int` — префиксное целочисленное кодирование HPACK (используется всеми полями).
- [`HpackHuffman`](src/Hpack/HpackHuffman.php): `encode(string $data): string`, `decode(string $data): string`; константа `EOS = 256`. Декодер проверяет корректность кодов, padding и завершение EOS-префиксом, при ошибке бросает `CompressionException`.
- [`HpackStaticTable`](src/Hpack/HpackStaticTable.php): `SIZE = 61`, `get(int $index): ?array`, `findName(string $name): ?int`, `findExact(string $name, string $value): ?int`.

## Валидация серверных заголовков

Пространство имён `Renesans\Http2\Server`.

[`RequestHeaderValidator::validate(array $headers): RequestHead`](src/Server/RequestHeaderValidator.php) принимает декодированный список пар `[name, value]` (как из `HpackDecoder`) и проверяет правила HTTP/2 для запроса:

- каждая запись — `[string, string]`; имя не пустое, значение проверяется строго по RFC 9113 через общий `Connection\HeaderValidator` (без NUL/CR/LF/управляющих символов и ведущих/завершающих SP/HT);
- псевдозаголовки `:method`, `:scheme`, `:authority`, `:path` допустимы только до обычных заголовков, не дублируются, неизвестные псевдозаголовки запрещены;
- `:method` — непустой валидный token; `:scheme` — только `http` или `https` (для обычных и extended CONNECT запросов); `:path` — непустой, без пробелов/управляющих символов и `#`, начинается с `/`, либо ровно `*` для `OPTIONS`; поддерживаются CONNECT (только authority, без `:scheme`/`:path`) и extended CONNECT (`:protocol`-token + `:scheme` + `:path`);
- обычные имена только в нижнем регистре и состоят из допустимых token-символов;
- запрещены `connection`, `keep-alive`, `proxy-connection`, `transfer-encoding`, `upgrade`; `te` допускается только со значением `trailers`;
- `content-length` — только цифры, ведущие нули нормализуются, конфликтующие значения и переполнение `int` запрещены;
- authority берётся из `:authority` и/или единственного `Host`; дублирующиеся `Host` запрещены, при наличии обоих значения должны совпадать без учёта регистра и дефолтного порта схемы; проверяется синтаксис host/port, включая IPv6 в `[...]`, порт `1..65535`; authority обязателен.

Любое нарушение бросает `HeaderException` (наследник `ProtocolException`).

[`RequestHead`](src/Server/RequestHead.php) — результат валидации: публичные readonly-поля `method`, `scheme`, `authority`, `path`, `headers` (`list<array{0: string, 1: string}>`), методы `getHeaderValues(string $name): array` и `getContentLength(): ?int` (первое значение `content-length`, приведённое к `int`, либо `null`).

## Исключения

- `Http2Exception extends RuntimeException` — базовое.
- `ProtocolException extends Http2Exception` — нарушение протокола/формата.
- `FrameSizeException extends ProtocolException` — превышение допустимого размера фрейма.
- `HeaderException extends ProtocolException` — невалидные заголовки запроса.
- `CompressionException extends Http2Exception` — ошибки HPACK/Huffman.

## Особенности и ограничения

- `FrameParser` — низкоуровневый парсер кадров; сборку `HEADERS`/`PUSH_PROMISE` + `CONTINUATION`, проверку порядка фреймов и stream state выполняет общий слой `Renesans\Http2\Connection` (или вызывающий код).
- Транспорт, таймауты, PSR-диспетчеризация, PSR-18 и WebTransport capsules/session events не входят в пакет: это I/O- и role-specific части стеков.
- HPACK-кодек поддерживает только целочисленное кодирование и Huffman из стандартной таблицы RFC 7541, без внешних таблиц.
- Все операции CPU-bound и синхронные, без I/O; потокобезопасность не обеспечивается.

## Интеграция

- [`renesans/http`](../http/README.md) — серверный HTTP/2 (TLS/ALPN `h2`, h2c prior knowledge и `Upgrade: h2c`, Server Push): использует `ConnectionCore`/`SettingsState`/`FlowControl`/`StreamRegistry`/`HeaderBlockAssembler`/`FrameValidator`/`HpackBlockScanner` и PSR-15 диспетчеризацию.
- [`renesans/http-client`](../http-client/README.md) — HTTP/2-клиент (HTTPS/ALPN `h2`, h2c prior knowledge и `Upgrade: h2c`, приём Server Push): использует тот же `ConnectionCore` и общий слой, плюс PSR-18/transport.
- [`renesans/quic`](../quic/README.md) — WebTransport over HTTP/2 (draft-16): использует `ConnectionCore`/extension SETTINGS/ACK snapshots/withheld credit/header validation, плюс WebTransport session/adapter.
- Пакет самодостаточен (только PHP 8.6) и не требует других пакетов монорепозитория.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/http2/tests
```

Тесты общего connection-слоя находятся в `packages/http2/tests/Connection/` (`SettingsStateTest`, `StreamFlowControlTest`, `HeaderBlockAssemblerTest`, `FrameValidationTest`); интеграционные conformance-сценарии для всех трёх стеков — в тестах `renesans/http` (`Http2*`), `renesans/http-client` (`Http2*`, `H2cUpgrade*`) и `renesans/quic` (`WebTransportHttp2*`, `ParserFuzzTest`).
