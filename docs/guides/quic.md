# QUIC, HTTP/3 и WebTransport: статус и фундамент

Пакет: [`renesans/quic`](https://github.com/ivlev-dev/renesans/blob/main/packages/quic/README.md), UDP-транспорт —
[`renesans/server`](https://github.com/ivlev-dev/renesans/blob/main/packages/server/README.md).

Направление развития: собственный QUIC/HTTP-3 транспорт поверх UDP для WebTransport.
Реализованы QUIC v1 connection поверх UDP, TLS 1.3 1-RTT handshake с 0-RTT и PSK, RFC 5280 validation, HTTP/3 (QPACK dynamic/Huffman, GOAWAY/cancel), WebTransport-h3 (draft-17) с flow-control/blocked capsules и WebTransport over HTTP/2 по draft-ietf-webtrans-http2-16 (capsules на одном extended CONNECT stream, `WebTransportHttp2Settings`/`WebTransportInit`, `Http2WebTransportServer` поверх `Connection`/event loop и `HttpServer::onWebTransport()`); ограничения перечислены ниже.

## Что уже реализовано

- `VarInt`, `ConnectionId`, `PacketNumber`, `PacketCodec` — проводной кодек QUIC v1/v2
  (RFC 9000): long/short заголовки, coalesced-датаграммы.
- `FrameCodec` — фреймы RFC 9000 §19 (`PING`, `ACK`/ECN, `CRYPTO`, `STREAM`, flow-control,
  connection ID, `CONNECTION_CLOSE`, `HANDSHAKE_DONE` и др.).
- `Hkdf`, `InitialSecrets`, `PacketKeys`, `PacketCipher` — Initial secrets по RFC 9001 §5.2
  (векторы Appendix A.1), AES-128-GCM packet protection и header protection.
- `RetryIntegrity` — Retry integrity tag (RFC 9000 §5.8).
- `X25519`/`X25519KeyPair` — ECDHE через OpenSSL (векторы RFC 8448 проверены).
- `Tls13KeySchedule`/`Transcript` — TLS 1.3 key schedule и Finished для
  `TLS_AES_128_GCM_SHA256` (векторы RFC 8448: early/handshake/master/c hs/s hs, traffic keys).
- `ClientHello`, `ServerHello`, `EncryptedExtensions`, `CertificateMessage`,
  `CertificateVerify`, `Finished`, `Tls13Extensions` — кодирование и разбор handshake-сообщений
  без TLS record layer (QUIC CRYPTO stream); RFC 8448 ClientHello/ServerHello разбираются и
  собираются байт-в-байт.
- `Tls13Client`/`Tls13Server` — state machine 1-RTT handshake (включая фрагментацию CRYPTO
  потока через `HandshakeBuffer`), выдача `EncryptionLevel` для исходящих сообщений и
  `TrafficSecrets` с QUIC `PacketKeys`; проверка `CertificateVerify` и Finished через
  OpenSSL (ECDSA P-256/P-384, Ed25519, RSA-PSS SHA-256/384).
- `CertificateValidator` — trust store из PEM/файла/системного хранилища (`fromSystemStore()` по умолчанию), проверка
  цепочки/сроков/CA Basic Constraints/SAN/wildcard/CN, pathLen, keyUsage/EKU, name
  constraints (DNS/IP/email/URI/directoryName), политик (anyPolicy/mappings/constraints),
  CRL/delta CRL и OCSP (direct/delegated, загрузка через fetcher); на клиенте включается по
  умолчанию (системный trust store), `serverName` обязателен; SNI (`server_name`) отправляется в
  ClientHello.
- `CertificateRequest` + mTLS: сервер запрашивает и проверяет клиентский сертификат
  (`clientCertificateValidator`), клиент отправляет `Certificate`/`CertificateVerify` с
  контекстом client и завершает handshake своим `Finished`.
- `TransportParameters` — QUIC transport parameters RFC 9000 §18 + `max_datagram_frame_size`;
  `TransportParameters::defaults()` задаёт безопасные дефолты (по 1 MiB `initial_max_data`/
  `initial_max_stream_data`, `initial_max_streams_bidi`/`uni` = 100, `max_datagram_frame_size` =
  65 527, `reset_stream_at` = true).
- `QuicConnection`, `QuicServer`, `QuicClient` — QUIC v1 connection поверх UDP: Initial/Handshake/
  1-RTT packet protection, CRYPTO/STREAM reassembly, ACK, Version Negotiation, DATAGRAM,
  handshake и обмен потоками/датаграммами (проверено интеграционным тестом через loopback UDP).
  Retry (`requireRetry`), anti-amplification 3×, проверка transport parameters, подавление
  duplicate PN, PTO/повтор неподтверждённых пакетов (`nextTimeout`/`onTimeout`) с таймерами
  event loop, flow control (`MAX_DATA`/`MAX_STREAM_DATA`/`MAX_STREAMS`), `RESET_STREAM`/
  `STOP_SENDING` (`resetStream`/`stopSending`); поддерживаются коалесцированные датаграммы
  (Initial+Handshake+1-RTT) и packet number > 2³² (nonce/header protection). Входящие
  peer-стримы сверяются с локальными `initial_max_streams_bidi`/`uni` (превышение отклоняется),
  `maxIdleTimeout` принудительно закрывает соединение (не менее 3×PTO по RFC 9000 §10.1), а
  после `MAX_CONSECUTIVE_PTO` последовательных PTO соединение закрывается `NO_VIABLE_PATH`
  (0x10). `ConnectionAckState` хранит не более 256 диапазонов ACK и не пересортировывает весь
  список на каждый пакет.

  **Security defaults (обязательно учитывать при деплое):**

  - Клиент QUIC (`Tls13Client`, `QuicConnection::client()`, `QuicClient::connect()`) по умолчанию
    проверяет сертификат сервера через системное хранилище CA (`CertificateValidator::fromSystemStore()`);
    `serverName` обязателен (SNI и проверка имени) при включённой проверке. Отключение проверки
    возможно только явным `insecure: true` (несовместим с переданным `certificateValidator`).
  - `QuicServer` по умолчанию `requireRetry: true`, per-IP token-bucket rate-limit
    (`rateLimitPerSecond: 100.0`, `rateLimitBurst: 200`), `maxConnections: 1024`,
    `maxConnectionsPerPeer: 8`, `maxIdleTimeout = 30_000` мс, если параметры не переданы явно,
    отбрасывает слишком короткие (<1200) и мусорные Initial-датаграммы,
    вызывает пользовательские `onConnection` callbacks только после валидации пакета/адреса (или
    аутентифицированного 0-RTT) и очищает невалидированные соединения старше 60 с.
  - `QuicConnection` на сервере всегда стартует с `addressValidated = false` (даже при
    `requireRetry: false`) и до валидации адреса не отправляет больше 3× полученных байт
    (лишние пакеты остаются в очереди); допустимые frame types проверяются по encryption level
    (нарушение → `PROTOCOL_VIOLATION` 0x0A до доставки); application callbacks для 0-RTT
    вызываются только после проверки ticket/replay-cache; 1-RTT application-фреймы до завершения
    handshake буферизуются (лимит 256 фреймов / 1 MiB). HTTP/3 `onRequest` вызывается только после
    `isReady`/готовности соединения, при этом аутентифицированные 0-RTT STREAM/запросы принимаются
    после проверки ticket/replay-cache (`QuicConnection::isEarlyDataAuthenticated()`); pre-auth
    Initial/Handshake STREAM не доставляются. `HANDSHAKE_DONE`/`NEW_TOKEN` принимаются только
    клиентом.
  - `CertificateValidator`: hostname по умолчанию сверяется **только по SAN** (CN fallback —
    только явный legacy `allowCommonNameFallback: true`); неподдерживаемые critical-расширения
    отклоняются; CRL/delta CRL/OCSP проверяются для leaf **и всех промежуточных CA** цепочки;
    URL отзыва/AIA проходят `FetchUrlPolicy` (построена на общем
    `Renesans\NetworkPolicy\IpAddressPolicy` из `renesans/network-policy`, как и SSRF-политики
    OIDC/webhooks; HTTPS-only и только global unicast по умолчанию:
    special-purpose IPv4 ranges, включая `192.31.196.0/24`, `192.88.99.0/24`, `192.175.48.0/24`,
    private/loopback/link-local/metadata/CGNAT/multicast, а также IPv6 вне `2000::/3` —
    ULA/link-local/site-local/multicast, IPv4-mapped `::ffff:0:0/96`, IPv4-translated
    `::ffff:0:0:0/96`, NAT64 `64:ff9b::/96` и `64:ff9b:1::/48`, 6to4 `2002::/16`, Teredo
    `2001::/32`, ORCHID/ORCHIDv2, documentation `2001:db8::/32`/`3fff::/20`, AS112
    `2620:4f:8000::/48`, SRv6 `5f00::/16`, и decimal/octal/hex формы IPv4 — блокируются;
    проверяются все A/AAAA-ответы DNS и выполняется IP pinning; `file`/`http` и
    private/loopback допускаются только явным dev opt-in `allowInsecureRevocationUrls: true`;
    редиректы по умолчанию запрещены (`maxRedirects: 0`), запросы rate-limit'ятся).
  - 0-RTT replay-cache: `InMemoryEarlyDataReplayCache` подходит только для одного процесса
    (single-worker/тесты). В multi-worker деплое используйте
    `ServerTicketStore::forMultiWorker($sharedCache)` или
    `new ServerTicketStore($cache, requireSharedReplayCache: true)` — они fail-fast при
    in-memory кэше; пример shared cache — `RedisEarlyDataReplayCache` (callable-адаптер).
- `Http3Connection`, `Http3FrameParser`, `Http3Settings`, `QPack` — HTTP/3: control SETTINGS,
  request/response HEADERS/DATA, HTTP Datagrams, QPACK dynamic/Huffman, GOAWAY/cancel.
- `WebTransportSession`/`WebTransportStream` — WebTransport over HTTP/3 draft-17:
  extended CONNECT `:protocol webtransport-h3`, WT_STREAM 0x41, uni stream type 0x54,
  потоки и HTTP Datagrams с Quarter Stream ID, WT_CLOSE_SESSION.

- `KeyUpdate` — TLS 1.3 post-handshake KeyUpdate и ротация application traffic secret
  (`QuicConnection::sendKeyUpdate()`, автоматический ответ на `request_update`).
- PSK и session tickets — `NewSessionTicket`, `ClientResumptionTicket`, `ServerTicketStore`,
  `PreSharedKey`; PSK-binder в ClientHello, возобновление handshake с пропуском серверных
  Certificate/CertificateVerify.
- 0-RTT — `early_data` extension, early keys, `ZeroRttPacket`, общий Application Data packet
  number space, ранние STREAM/DATAGRAM, учёт в congestion/pacer/loss recovery и переотправка
  потерянного 0-RTT STREAM в 1-RTT, `isEarlyDataAccepted()`, `isEarlyDataAuthenticated()`
  (сервер: ticket/replay-cache проверены и выведены early traffic keys), `issueNewSessionTicket()`,
  `resumptionTicket()`, `client(resumptionTicket: ...)`/`server(ticketStore: ...)`;
  HTTP/3 принимает аутентифицированные 0-RTT STREAM/запросы до завершения handshake (буферизует
  потоки до SETTINGS и обрабатывает их без потери), а Initial/Handshake STREAM без аутентификации
  по-прежнему отклоняет; `ServerTicketStore::consumeEarlyData()` + `EarlyDataReplayCache`
  (`InMemoryEarlyDataReplayCache`/`RedisEarlyDataReplayCache` callable adapter).
- `CertificateValidator` — RFC 5280: `pathLenConstraint`, `keyUsage`/`extendedKeyUsage`,
  политики (`certificatePolicies`/`anyPolicy`/`policyMappings`/`policyConstraints`/
  `inhibitAnyPolicy`), name constraints для DNS/IP/email/URI/directoryName, CRL и delta CRL,
  OCSP BasicResponse direct/delegated responder, загрузка CRL/OCSP по CDP/AIA через
  опциональный fetcher/`Internal\RevocationFetcher` (OCSP POST + GET fallback,
  `OcspRequest`), AIA caIssuers issuer fetching, persistent `RevocationCache`
  (`ArrayRevocationCache`/`FileRevocationCache` с TTL), strict freshness/`strictRevocation`.
- Loss detection и congestion control — оценка RTT, loss detection по packet/time
  threshold, `CongestionController` (NewReno-подобные slow start/congestion avoidance,
  `bytesInFlight` по 1-RTT ack-eliciting пакетам), ограничение очереди отправки по cwnd,
  `Pacer` (token bucket, rate 1.25 × cwnd / smoothed_rtt) и ACK-only пакеты;
  `NEW_CONNECTION_ID`/`RETIRE_CONNECTION_ID` и ротация CID (`issueNewConnectionId()`,
  `rotatePeerConnectionId()`); `PATH_CHALLENGE`/`PATH_RESPONSE` (`initiatePathChallenge()`,
  `isPathValidated()`); маршрутизация `QuicServer` по destination CID и проверка нового
  пути при миграции peer-адреса.
- WebTransport — `Capsule`/`CapsuleCodec`, `WT_MAX_DATA`/`WT_MAX_STREAMS_BIDI`/`UNI` с
  ограничением отправки и `grantMaxData()`/`grantMaxStreams()`, отправка/обработка
  `WT_DATA_BLOCKED`/`WT_STREAMS_BLOCKED_*`, DRAIN/CLOSE, reset propagation
  (`onReset()`/`onStreamReset()`/`onStopSending()`), `RESET_STREAM_AT` (фрейм 0x24,
  transport param 0x1d, `resetStream()`/`resetStreamAt()`), буферизация ранних потоков и
  датаграмм до регистрации сессии/CONNECT response.
- QPACK — `QPack`/`QPackEncoder`/`QPackDecoder`/`QPackDynamicTable`/`QPackHuffman`:
  Huffman, dynamic table/eviction, encoder/decoder streams, blocked streams; HTTP/3
  GOAWAY и отмена request/response потоков с автоматической propagation reset/STOP_SENDING.
- HTTP/3 server push и приоритизация — `PUSH_PROMISE`, push streams, `MAX_PUSH_ID`/
  `CANCEL_PUSH`, `Http3Push`, `Http3Priority` (RFC 9218); приоритеты пробрасываются в
  `QuicConnection` (`setStreamPriority()`, `pendingStreamOrder()`), где работает планировщик
  pending-пакетов: control первыми, data по urgency, non-incremental → incremental, FIFO,
  round-robin для incremental, перестроение при смене приоритета и приоритетные ретрансмиссии;
  control/QPACK streams имеют `u=0`.
- WebTransport over HTTP/2 (draft-ietf-webtrans-http2-16) — wire-слой `Http2Connection`
  на примитивах `renesans/http2` (`FrameParser`/`FrameCodec`/`Settings`/`WindowUpdate`/
  `RstStream`/`GoAway`/`Ping`/`HpackEncoder`/`HpackDecoder`/`ConnectionPreface`):
  client/server preface, SETTINGS handshake + ACK и применение peer settings, HEADERS +
  CONTINUATION (PADDED/PRIORITY), HPACK, DATA chunking, per-stream и connection flow
  control, WINDOW_UPDATE, RST_STREAM, GOAWAY, PING ACK, PRIORITY (encode/decode/сохранение),
  игнорирование unknown frames. Одна WebTransport-сессия занимает ровно один
  bidirectional extended CONNECT stream (`:protocol webtransport`); все логические потоки,
  датаграммы, flow-control, reset и close/drain мультиплексируются capsules в DATA-фреймах
  этого CONNECT stream. Старый wire-подход с отдельными дочерними HTTP/2-потоками и
  `wt-session-id`/`wt-stream-type` удалён. Логические WT stream ID по QUIC-правилам:
  client bidi 0,4,...; server bidi 1,5,...; client uni 2,6,...; server uni 3,7,...;
  неявно открытые младшие ID учитываются в лимитах. `WebTransportCapsule` типы:
  `PADDING` 0x190B4D38, `RESET_STREAM` 0x190B4D39, `STOP_SENDING` 0x190B4D3A,
  `STREAM_FIN` 0x190B4D3B (FIN bit), `STREAM` 0x190B4D3C, `MAX_DATA` 0x190B4D3D,
  `MAX_STREAM_DATA` 0x190B4D3E, `MAX_STREAMS_BIDI`/`UNI` 0x190B4D3F/40,
  `DATA_BLOCKED` 0x190B4D41, `STREAM_DATA_BLOCKED` 0x190B4D42,
  `STREAMS_BLOCKED_BIDI`/`UNI` 0x190B4D43/44, `DATAGRAM` 0x00, `CLOSE_SESSION` 0x2843,
  `DRAIN_SESSION` 0x78AE. Семантика: `RESET_STREAM` с reliable size, равным числу
  отправленных/полученных байт `STREAM` (иначе `WT_STREAM_STATE_ERROR`), `STOP_SENDING` и
  ответный reset, flow-control сессии/потоков/количества потоков (`MAX_*`, blocked
  capsules, запрет non-increasing MAX), state validation, `CLOSE_SESSION` (UTF-8 reason
  ≤1024 байт + END_STREAM), `DRAIN_SESSION`, clean END_STREAM close, `DATAGRAM` без
  flow-control и с payload не больше `CapsuleCodec::MAX_CAPSULE_SIZE` (1 MiB; превышение →
  `Http3Exception`, сессия остаётся открытой, ровно 1 MiB поддерживается),
  `PADDING`/unknown capsules игнорируются. Для локально инициированного ещё не открытого
  потока `WT_STREAM_DATA_BLOCKED`/`WT_RESET_STREAM`/`WT_STOP_SENDING`/`WT_MAX_STREAM_DATA`
  сначала отправляют пустой `WT_STREAM` (type `0x190B4D3C`, payload varint streamId);
  `Http2WebTransportStream` отслеживает это через `isOpenedOnTransport()`/
  `markOpenedOnTransport()` и не дублирует открытие.
- WebTransport over HTTP/2 settings/handshake — `WebTransportHttp2Settings`: `WT_ENABLED`
  0x2b67, `ENABLE_CONNECT_PROTOCOL` 0x08, `WT_INITIAL_MAX_DATA` 0x2b61,
  `WT_INITIAL_MAX_STREAM_DATA_UNI` 0x2b62, `WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL` 0x2b63,
  `WT_INITIAL_MAX_STREAMS_UNI` 0x2b64, `WT_INITIAL_MAX_STREAMS_BIDI` 0x2b65,
  `WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE` 0x2b66; `defaultInitialLimits()` задаёт
  дефолты (1 MiB data/stream data, 100 bidi/uni streams), `webTransportServerExtras()`/
  `webTransportClientExtras()` добавляют к ним `WT_ENABLED=1` и
  `ENABLE_CONNECT_PROTOCOL=1` и принимают overrides; raw/extra SETTINGS при старте,
  обновлении и частичном обновлении, ACK-снапшоты для initial limits новых сессий;
  значение >1 у `WT_ENABLED`/`ENABLE_CONNECT_PROTOCOL` от peer → connection
  `PROTOCOL_ERROR`; клиент не шлёт CONNECT до получения `ENABLE_CONNECT_PROTOCOL=1` и
  `WT_ENABLED=1`, сервер рекламирует их автоматически. Клиентские интеграции/тесты должны
  рекламировать согласованный набор `webTransportClientExtras()`, серверные —
  `webTransportServerExtras()`. `WebTransportInit` — RFC 9651
  Dictionary parser/encoder заголовка `WebTransport-Init` (`u`/`bl`/`br`, unknown
  keys/params игнорируются, невалидный → reject 4xx/ошибка сессии), merge
  `max(SETTINGS, header)`. `CapsuleDecoder::pushDetailed()` обрабатывает несколько
  крупных capsules в одном chunk и отдаёт байты для flow-control; HTTP/2 credit CONNECT
  stream удерживается до consume буферов WT-потоков и освобождается через
  `StreamTransport::releaseStreamCredit()`; лимиты pending buffers/streams/sessions.
  `WebTransportHttp2ProtocolException` и явные коды ошибок `WT_ERROR=0x100`,
  `WT_STREAM_STATE_ERROR=0x101`, `WT_FLOW_CONTROL_ERROR=0x102` (в draft-16 HTTP/2 error
  codes помечены `0xTBD`; перед RST_STREAM делается best-effort `WT_CLOSE_SESSION`).
- Адаптер и hardening WebTransport over HTTP/2 — `Http2WebTransportAdapter`
  (`acceptSession`/`rejectSession`/`openSession`/`onConnectRequest`, интерфейсы
  `StreamTransport` + `DatagramTransport` + `SessionAwareTransport`) и
  транспортно-независимый слой `Http2WebTransportSession`/`Http2WebTransportStream`;
  `StreamByteTransport` (stream resource) и `ServerConnectionByteTransport`
  (кооперативный `Connection::read($chunkSize, 0.0)` внутри корутины, запись через
  `Connection::write()`, optional initialData, без второго watcher/busy-wait);
  `InMemoryStreamTransport` остаётся тестовым транспортом. `ServerConnectionByteTransport::read()`
  всегда сначала читает `Connection::read()` (даже если watcher уже видел EOF), чтобы
  забрать буфер; `eof` выставляется только после пустого чтения при `isReadEof()`/closed/
  `ConnectionClosedException`, а `isEof()` возвращает `false`, пока не отдан
  initialData/буфер. Аргументы `openSession()`/`acceptSession()` `initialMaxData`/
  `initialMaxStreamsBidi`/`initialMaxStreamsUni` могут только понижать send-лимиты
  относительно рекламированных peer SETTINGS (`min(peer, arg)`, `null` — как у peer,
  отрицательное значение → `Http3Exception`); receive-лимиты берутся из собственных
  advertised/acked SETTINGS и `WebTransport-Init` (`max`) и аргументами не поднимаются.
  Hardening: проверка
  `maxConcurrentStreams`, overflow потоков и закрытая сессия отклоняются до `:status 200`,
  опциональный лимит сессий `maxSessions`, очистка закрытых/сброшенных потоков и
  adapter-карт по close/reset/GOAWAY/EOF, валидация заголовков/pseudo-заголовков RFC 9113
  (`HeaderValidator`) и `:status`, backpressure credit только после доставки приложению
  (`releaseStreamCredit()`): если `WT_CLOSE_SESSION` без END_STREAM закрыл сессию
  синхронно в listener, `handleDataReceived()` возвращает полный `strlen($data)`, кредит
  возвращается и байты не остаются в `unackedReceiveBytes`; ограниченные очереди
  `pendingEvents`/`pendingDatagrams`,
  state machine (SETTINGS первым кадром, DATA только после HEADERS), HPACK-прескан,
  маппинг ошибок длин кадров на `FRAME_SIZE_ERROR`, 1xx-ответы (кроме `101` — он
  отклоняется) пропускаются до финального ответа, partial SETTINGS сохраняют прежние
  значения, `MAX_CONCURRENT_STREAMS=0` блокирует потоки. Лимиты сессии —
  `MAX_TRACKED_STREAMS=1024`, `MAX_PENDING_INCOMING_STREAMS=256` (переполнение →
  `WebTransportHttp2ProtocolException`/`WT_ERROR`-reset; локальное открытие сверх
  `MAX_TRACKED_STREAMS` → `Http3Exception`), `MAX_PENDING_DATAGRAMS=1024`/
  `MAX_PENDING_DATAGRAM_BYTES=1 MiB`; у `Http2WebTransportStream` —
  `MAX_PENDING_EVENTS=1024`/`MAX_PENDING_BYTES=1 MiB`; в адаптере — pending
  CONNECT-запросов 256 / 1 MiB.
- Событийный сервер WebTransport over HTTP/2 — `Http2WebTransportServer` поверх
  `Renesans\Server\Connection`/`EventLoop`: `serve(Connection $connection, string
  $initialData = '')` (в корутине до EOF/close), `attach()`, `pump()`,
  `onConnectRequest(callable(int $streamId, array $headers, Http2WebTransportAdapter
  $adapter))`, `adapterFor()`, `connectionCount()`, `close()`, `connectionFactory` и
  опциональный последний параметр конструктора `array $extraSettings = []`; по умолчанию
  рекламирует полный набор
  `WebTransportHttp2Settings::webTransportServerExtras($extraSettings)` —
  `ENABLE_CONNECT_PROTOCOL=1`, `WT_ENABLED=1` и все `WT_INITIAL_*` из
  `defaultInitialLimits()`. Если передан `connectionFactory`, он сам отвечает за
  `extraSettings` при создании `Http2Connection`. Важно:
  `serve($connection)` без второго аргумента ожидает raw-поток с HTTP/2 preface
  (например из `TcpServer::onConnection`); `serve($connection, '')` или строка означают,
  что preface уже прочитан вызывающим (например `HttpServer`); пустая строка — валидный
  случай.
- Интеграция с `HttpServer` — `HttpServer::onWebTransport(callable $handler): self`
  (handler `callable(Connection $connection, string $initialData)`): для TLS ALPN h2 и
  cleartext prior-knowledge после проверки/чтения preface вызывается handler с
  `Connection` и `$reader->takeBuffered()` вместо встроенного `runHttp2()`. Без handler
  поведение не меняется; HTTP/1.1 и h2c upgrade работают как раньше (h2c upgrade НЕ
  маршрутизируется в WebTransport handler). Ограничение: при установленном
  `onWebTransport` все HTTP/2-соединения этого `HttpServer` маршрутизируются в
  WebTransport-стек; обычные PSR HTTP/2-запросы по h2 на этом сервере одновременно не
  обслуживаются (HTTP/1.1 — обслуживаются), совместное мультиплексирование обычного
  HTTP/2 и WebTransport на одном h2-соединении не реализовано.
  `packages/http-server/src/Internal/Http2Connection.php` не расширялся (серверный HTTP/2
  вынесен в `renesans/http-server`). `WebTransport-Init` и
  проверка `Origin` адаптером автоматически не добавляются/не выполняются — приложение
  передаёт/проверяет заголовки и отклоняет запрос через `rejectSession()`/обработчик.
  Пример:
  ```php
  use Renesans\Http\HttpServer;
  use Renesans\Http2\Settings;
  use Renesans\Quic\WebTransport\Http2\Http2WebTransportAdapter;
  use Renesans\Quic\WebTransport\Http2\Http2WebTransportServer;
  use Renesans\Server\Connection;

  $serverSettings = new Settings(maxConcurrentStreams: 64);

  $wt = new Http2WebTransportServer($serverSettings);
  $wt->onConnectRequest(function (int $streamId, array $headers, Http2WebTransportAdapter $adapter): void {
      $session = $adapter->acceptSession($streamId);
      $session->onDatagram(static function (string $data) use ($session): void {
          $session->sendDatagram('echo:' . $data);
      });
  });
  $http = new HttpServer('127.0.0.1:0');
  $http->onWebTransport(static function (Connection $connection, string $initialData) use ($wt): void {
      $wt->serve($connection, $initialData);
  });
  ```
  `Http2WebTransportServer` по умолчанию рекламирует полный набор WT SETTINGS (см.
  `webTransportServerExtras()`); лимиты переопределяются последним аргументом
  `extraSettings` (например `new Http2WebTransportServer($serverSettings, extraSettings:
  [WebTransportHttp2Settings::WT_INITIAL_MAX_DATA => 2_097_152])`).
- HTTP/2-тесты WebTransport:
  `WebTransportHttp2Draft16Test` — константы draft-16, coalesced крупные capsules в
  `CapsuleDecoder::pushDetailed()`, `WebTransport-Init` parse/encode/fromHeaders, raw
  SETTINGS/partial update/ACK-снапшоты, отклонение `WT_ENABLED>1` (3 tests / 87 assertions);
  `WebTransportHttp2Test` — extended CONNECT headers, logical capsule streams/datagrams/
  blocked/session lifecycle, resets/close validation, flow-control, STREAM/FIN encoding
  (7 tests / 206 assertions);
  `WebTransportHttp2HardeningTest` — лимиты потоков/сессий/adapter-карт, очистка,
  header/pseudo-валидация, backpressure/лимиты очередей, state machine, HPACK-прескан,
  `FRAME_SIZE_ERROR`, partial SETTINGS, 1xx/101, ACK-снапшот лимитов
  (23 tests / 1455 assertions);
  `WebTransportHttp2WireTest` — реальный loopback TCP и настоящие HTTP/2 байты: SETTINGS,
  extended CONNECT success/403, фрагментация HEADERS/CONTINUATION, bidi/uni логические
  потоки без дочерних HEADERS, payload 200 KB с flow control/WINDOW_UPDATE, reset
  propagation, drain/close/GOAWAY, DATAGRAM capsules, merge `WebTransport-Init` с
  SETTINGS, stream state/STOP_SENDING/flow-control ошибки, неявно открытые ID, close
  validation, 1xx/101, clean END_STREAM (13 tests / 248 assertions);
  `WebTransportHttp2EventLoopTest` — `TcpServer` + `Http2WebTransportServer`: сессия и
  echo датаграмм через `Connection`, несколько соединений, EOF и фрагментированные
  read-chunks (2 tests / 42 assertions);
  `WebTransportHttp2HttpServerTest` — `HttpServer::onWebTransport()`: cleartext
  prior-knowledge уходит в WT handler при работающем HTTP/1.1 и TLS ALPN h2
  (2 tests / 43 assertions);
  `WebTransportHttp2ReviewRegressionTest` — регрессии по ревью: дефолтные/настраиваемые
  SETTINGS, clamping send-лимитов, пустой `WT_STREAM` перед blocked/reset/stop/max,
  возврат HTTP/2 credit при `WT_CLOSE_SESSION` без END_STREAM, лимит DATAGRAM 1 MiB и
  дочитывание буфера `ServerConnectionByteTransport` до EOF (6 tests / 159 assertions).
  Полный профильный прогон `packages/quic/tests packages/http2/tests` — 462 tests /
  44064 assertions.
- Retry/stateless reset и миграция — Retry-токен с TTL/ODCID/peer binding, `StatelessReset`
  helper, серверный reset на неизвестный short packet, клиентская проверка reset и
  UDP-интеграционный тест миграции 4-tuple (смена локального порта + PATH_CHALLENGE).
- Метрики — `QuicConnection::metrics(): Observability\QuicMetrics` (RTT, cwnd, in-flight,
  packets/bytes, lost, retransmissions, early-data/path flags, pending frames).
- Capsules/fuzz — `CapsuleDecoder` (лимит 1 MiB, partial/coalesced/unknown) и
  `ParserFuzzTest` (varint, frame/packet codecs, transport parameters, TLS handshake/
  extensions, QPACK/Huffman, capsules/HTTP3, DER/X.509/CRL/OCSP).

## Что ещё НЕ реализовано

- TLS: 0-RTT anti-replay — встроенный in-memory store (только single-worker; для multi-worker
  используйте `ServerTicketStore::forMultiWorker()`/`requireSharedReplayCache: true` с внешним
  shared callable backend, например `RedisEarlyDataReplayCache`), готового сетевого адаптера
  distributed replay-cache нет; RFC 5280 — `strictRevocation` опционален, OCSP nonce не
  добавляется, неизвестные digest OID в CertID проверяются только по serial. `CertificateValidator`
  подключается к клиенту по умолчанию через системное хранилище CA; для приватного CA передайте
  свой валидатор (`fromFile`/`fromPem`) вместе с `serverName`, а `insecure: true` — явный
  opt-out только для тестов/локальной отладки.
- QUIC: нет ECN-congestion response, persistent congestion и slow-start pacing до первого
  RTT-замера; только QUIC v1 и AES-128-GCM в connection.
- HTTP/3: нет полного backpressure очереди запросов и ограничения одновременных открытых
  потоков сверх QUIC transport limits; per-stream priority scheduler в `QuicConnection`
  при этом реализован.
- WebTransport: draft-ietf-webtrans-http3-17 и draft-ietf-webtrans-http2-16 не финальные RFC.
  WebTransport over HTTP/2 реализован по draft-16: одна extended CONNECT stream и capsules
  (WT_STREAM/...); старый подход с отдельными HTTP/2-потоками и HEADERS-привязкой удалён и
  не поддерживается. Коды ошибок в draft-16 помечены `0xTBD` — выбраны явные
  `WT_ERROR`/`WT_STREAM_STATE_ERROR`/`WT_FLOW_CONTROL_ERROR` 0x100..0x102.
  Сервер-инициируемые обычные HTTP/2-потоки не поддерживаются (`Http2Connection::openStream()`
  на сервере бросает `Http2TransportException`; RFC 7540 не позволяет серверу открывать
  потоки вне PUSH_PROMISE), но серверные WebTransport-логические потоки создаются через
  WT_STREAM capsules. PRIORITY/веса принимаются, валидируются и сохраняются, но полного
  приоритетного scheduler на HTTP/2-уровне нет. Стандартные SETTINGS, обновлённые
  mid-connection, сохраняются в `localSettings`, но `FrameParser`/`HpackDecoder` не
  пересоздаются под новый `MAX_FRAME_SIZE`/`HEADER_TABLE_SIZE` (WT-лимиты через extra
  SETTINGS работают). Для очень маленького HTTP/2 stream window (<4096) возможна
  деградация из-за буфера decoder (типичные 8192/16384/65535 проверены на 200 KB payload).
  Вне корутины на non-blocking транспорте нужен явный `pump()`; в корутине `serve()`/
  `pump()` кооперативно читают `Connection::read($chunkSize, 0.0)` без второго watcher'а.
  При установленном `HttpServer::onWebTransport()` h2-соединения сервера полностью уходят
  в handler (обычные PSR HTTP/2-запросы одновременно не обслуживаются; HTTP/1.1 и h2c
  upgrade не затрагиваются, h2c upgrade в WT handler не маршрутизируется).
  `InMemoryStreamTransport` — тестовый транспорт; реальные — `Http2WebTransportAdapter` +
  `Http2Connection` + `StreamByteTransport`/`ServerConnectionByteTransport`.
  `WebTransport-Init` и `Origin` адаптер автоматически не добавляет/не проверяет — это
  делает приложение. `packages/http-server/src/Internal/Http2Connection.php` не расширялся —
  адаптер использует отдельное соединение на примитивах `packages/http2`.
- Retry/stateless reset: нет per-CID карты reset-токенов/rate-limit на reset-ответы; сервер
  не обрабатывает входящие Stateless Reset (только отправляет, клиент проверяет).

## Проверка и замеры

```bash
php vendor/bin/phpunit packages/quic/tests
php vendor/bin/phpunit packages/quic/tests/WebTransportHttp2Draft16Test.php
php vendor/bin/phpunit packages/quic/tests/WebTransportHttp2Test.php
php vendor/bin/phpunit packages/quic/tests/WebTransportHttp2WireTest.php
php vendor/bin/phpunit packages/quic/tests/WebTransportHttp2HardeningTest.php
php vendor/bin/phpunit packages/quic/tests/WebTransportHttp2EventLoopTest.php
php vendor/bin/phpunit packages/quic/tests/WebTransportHttp2HttpServerTest.php
php vendor/bin/phpunit packages/quic/tests/WebTransportHttp2ReviewRegressionTest.php
php -d opcache.enable_cli=1 benchmarks/bin/run-micro.php quic
php -d opcache.enable_cli=1 benchmarks/bin/run-micro.php webtransport
php -d opcache.enable_cli=1 benchmarks/bin/run-micro.php quic-features
```
