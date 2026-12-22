# QUIC, HTTP/3 и WebTransport: статус и фундамент

Пакет: [`renesans/quic`](../../packages/quic/README.md), UDP-транспорт —
[`renesans/server`](../../packages/server/README.md).

Направление развития: собственный QUIC/HTTP-3 транспорт поверх UDP для будущего WebTransport.
Реализованы QUIC v1 connection поверх UDP, TLS 1.3 1-RTT handshake с 0-RTT и PSK, RFC 5280 validation, HTTP/3 (QPACK dynamic/Huffman, GOAWAY/cancel), WebTransport-h3 (draft-17) с flow-control/blocked capsules и адаптер WebTransport over HTTP/2; ограничения перечислены ниже.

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
- `CertificateValidator` — trust store из PEM/файла/системного хранилища, проверка
  цепочки/сроков/CA Basic Constraints/SAN/wildcard/CN, pathLen, keyUsage/EKU, name
  constraints (DNS/IP/email/URI/directoryName), политик (anyPolicy/mappings/constraints),
  CRL/delta CRL и OCSP (direct/delegated, загрузка через fetcher); включается явно вместе с
  `serverName`; SNI (`server_name`) отправляется в ClientHello.
- `CertificateRequest` + mTLS: сервер запрашивает и проверяет клиентский сертификат
  (`clientCertificateValidator`), клиент отправляет `Certificate`/`CertificateVerify` с
  контекстом client и завершает handshake своим `Finished`.
- `TransportParameters` — QUIC transport parameters RFC 9000 §18 + `max_datagram_frame_size`.
- `QuicConnection`, `QuicServer`, `QuicClient` — QUIC v1 connection поверх UDP: Initial/Handshake/
  1-RTT packet protection, CRYPTO/STREAM reassembly, ACK, Version Negotiation, DATAGRAM,
  handshake и обмен потоками/датаграммами (проверено интеграционным тестом через loopback UDP).
  Retry (`requireRetry`), anti-amplification 3×, проверка transport parameters, подавление
  duplicate PN, PTO/повтор неподтверждённых пакетов (`nextTimeout`/`onTimeout`) с таймерами
  event loop, flow control (`MAX_DATA`/`MAX_STREAM_DATA`/`MAX_STREAMS`), `RESET_STREAM`/
  `STOP_SENDING` (`resetStream`/`stopSending`).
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
  потерянного 0-RTT STREAM в 1-RTT, `isEarlyDataAccepted()`, `issueNewSessionTicket()`,
  `resumptionTicket()`, `client(resumptionTicket: ...)`/`server(ticketStore: ...)`;
  `ServerTicketStore::consumeEarlyData()` + `EarlyDataReplayCache`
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
- WebTransport over HTTP/2 — адаптер `Http2WebTransportAdapter` (`StreamTransport` +
  `DatagramTransport` + `SessionAwareTransport`) и wire-слой `Http2Connection` поверх
  примитивов `renesans/http2` (`FrameParser`/`FrameCodec`/`Settings`/`WindowUpdate`/
  `RstStream`/`GoAway`/`Ping`/`HpackEncoder`/`HpackDecoder`/`ConnectionPreface`):
  client/server preface, SETTINGS handshake + ACK и применение peer settings, HEADERS +
  CONTINUATION (PADDED/PRIORITY), HPACK, DATA chunking, per-stream и connection flow
  control, WINDOW_UPDATE, RST_STREAM, GOAWAY, PING ACK, PRIORITY (encode/decode/сохранение),
  игнорирование unknown frames. Non-blocking duplex `ByteTransport` + `StreamByteTransport`
  поверх stream resource. Адаптер поднимает extended CONNECT `:protocol webtransport`,
  принимает/отклоняет сессии (`acceptSession`/`rejectSession`), открывает клиентские
  bidi/uni HTTP/2-потоки через HEADERS с привязкой к session ID, маршрутизирует
  DATA/RST_STREAM/close/drain в `Http2WebTransportSession`/`Http2WebTransportStream`,
  передаёт DATAGRAM capsules (type 0x00) на CONNECT stream и безопасно обрабатывает
  unknown/malformed capsules; сессия подключается через `SessionAwareTransport::bindSession()`.
  Транспортно-независимый слой `Http2WebTransportSession`/`Http2WebTransportStream` +
  `StreamTransport`/`DatagramTransport` сохранён, `InMemoryStreamTransport` остаётся
  тестовым/простейшим транспортом. Hardening: проверка `maxConcurrentStreams`
  (`REFUSED_STREAM`), overflow удалённых потоков и закрытая сессия отклоняются до отправки
  `:status 200` (`assertCanAcceptRemoteStream()` → `RST_STREAM(REFUSED_STREAM)` без
  `HEADERS`), опциональный лимит сессий `maxSessions`, очистка закрытых/сброшенных
  потоков и adapter-карт по close/reset/GOAWAY/EOF, валидация заголовков/pseudo-заголовков
  CONNECT и `:status` дочерних потоков (ошибки → `RST_STREAM(PROTOCOL_ERROR)` без вызова
  listener), backpressure DATA credit только после доставки приложению
  (`releaseStreamCredit()`), ограниченные очереди `pendingEvents`/`pendingDatagrams`
  (переполнение потока → reset `ENHANCE_YOUR_CALM`, лишние датаграммы отбрасываются),
  state machine (SETTINGS первым кадром, DATA только после HEADERS), HPACK-прескан и
  маппинг ошибок длин кадров на `FRAME_SIZE_ERROR`. `HeaderValidator` строго проверяет
  имена/значения по RFC 9113 (control-символы 0x00–0x1F/0x7F и ведущие/замыкающие SP/HTAB
  запрещены) во входящих HEADERS, отправке и `validateConnectHeaders()`. 1xx-ответы (кроме
  `101`: он отклоняется — `markRejected()` на сессии и `RST_STREAM(PROTOCOL_ERROR)` на
  дочернем потоке адаптера) пропускаются до финального ответа; partial SETTINGS
  сохраняют прежние значения, delta `INITIAL_WINDOW_SIZE` считается от актуального
  значения, отсутствие `MAX_CONCURRENT_STREAMS` = unlimited, явный `0` блокирует новые
  потоки. Закрытие/сброс потоков и сессии возвращают connection flow-control credit и
  очищают таблицы; лимиты сессии — `MAX_TRACKED_STREAMS=1024`,
  `MAX_PENDING_INCOMING_STREAMS=256`, `MAX_PENDING_RESETS=256` (переполнение →
  `Http3Exception`/reset).
- HTTP/2 hardening-тест `WebTransportHttp2HardeningTest` — лимиты потоков/сессий и
  adapter-карт, overflow-потоки до ответа 200, очистка, header/pseudo-валидация CONNECT,
  `:status`, backpressure/лимиты очередей, state machine, HPACK-прескан, `FRAME_SIZE_ERROR`,
  close при EOF/reset, возврат flow-control credit при закрытии, partial SETTINGS, строгая
  валидация заголовков и 1xx-ответы с отклонением 101 (21 tests / 322 assertions).
- HTTP/2 wire-тест `WebTransportHttp2WireTest` — реальный loopback TCP с настоящими HTTP/2
  байтами: SETTINGS handshake, extended CONNECT success/403, фрагментация
  HEADERS/CONTINUATION, несколько одновременных bidi/uni потоков, серверный echo, payload
  200 KB с flow control/WINDOW_UPDATE, RST_STREAM reset propagation, drain/close capsules,
  unknown/malformed capsule, повторная сессия и GOAWAY, DATAGRAM capsules, PRIORITY
  (7 tests / 127 assertions).
- Retry/stateless reset и миграция — Retry-токен с TTL/ODCID/peer binding, `StatelessReset`
  helper, серверный reset на неизвестный short packet, клиентская проверка reset и
  UDP-интеграционный тест миграции 4-tuple (смена локального порта + PATH_CHALLENGE).
- Метрики — `QuicConnection::metrics(): Observability\QuicMetrics` (RTT, cwnd, in-flight,
  packets/bytes, lost, retransmissions, early-data/path flags, pending frames).
- Capsules/fuzz — `CapsuleDecoder` (лимит 1 MiB, partial/coalesced/unknown) и
  `ParserFuzzTest` (varint, frame/packet codecs, transport parameters, TLS handshake/
  extensions, QPACK/Huffman, capsules/HTTP3, DER/X.509/CRL/OCSP).

## Что ещё НЕ реализовано

- TLS: 0-RTT anti-replay — встроенный in-memory store или внешний callable backend
  (`RedisEarlyDataReplayCache`), сетевого адаптера нет; RFC 5280 — `strictRevocation`
  опционален, OCSP nonce не добавляется, неизвестные digest OID в CertID проверяются только
  по serial; `CertificateValidator` подключается явно (по умолчанию trust store не проверяется).
- QUIC: нет ECN-congestion response, persistent congestion и slow-start pacing до первого
  RTT-замера; coalesced защищённые датаграммы; только QUIC v1 и AES-128-GCM в connection.
- HTTP/3: нет полного backpressure очереди запросов и ограничения одновременных открытых
  потоков сверх QUIC transport limits; per-stream priority scheduler в `QuicConnection`
  при этом реализован.
- WebTransport: draft-ietf-webtrans-http3-17 и draft-ietf-webtrans-http2-16 не финальные RFC.
  WebTransport over HTTP/2 реализован как отдельные HTTP/2-потоки с HEADERS-привязкой
  (session/stream type), а не через WT_STREAM capsules draft-ietf-webtrans-http2-16, поэтому
  не wire-совместим с этим черновиком; сервер-инициируемые HTTP/2-потоки не поддерживаются
  (`Http2WebTransportAdapter::openStream()` при серверной стороне и непустом `$sessionId`
  бросает `Http3Exception`, при `$sessionId === 0` делегирует в
  `Http2Connection::openStream()`, который на сервере бросает `Http2TransportException`;
  RFC 7540 не позволяет серверу открывать потоки вне PUSH_PROMISE); PRIORITY/веса принимаются, валидируются и сохраняются,
  но полноценного приоритетного scheduler на HTTP/2-уровне нет; на non-blocking транспорте
  требуется явный `pump()`, событийного адаптера `ByteTransport` к
  `Renesans\Server\Connection`/event loop нет (есть `StreamByteTransport`); существующий
  `packages/http/src/Internal/Http2Connection.php` не расширялся — адаптер использует
  отдельное соединение на примитивах `packages/http2`; `InMemoryStreamTransport` —
  тестовый/простейший транспорт, реальный адаптер — `Http2WebTransportAdapter` +
  `Http2Connection` + `StreamByteTransport`.
- Retry/stateless reset: нет per-CID карты reset-токенов/rate-limit на reset-ответы; сервер
  не обрабатывает входящие Stateless Reset (только отправляет, клиент проверяет).

## Проверка и замеры

```bash
php vendor/bin/phpunit packages/quic/tests
php vendor/bin/phpunit packages/quic/tests/WebTransportHttp2WireTest.php
php vendor/bin/phpunit packages/quic/tests/WebTransportHttp2HardeningTest.php
php -d opcache.enable_cli=1 benchmarks/bin/run-micro.php quic
php -d opcache.enable_cli=1 benchmarks/bin/run-micro.php webtransport
php -d opcache.enable_cli=1 benchmarks/bin/run-micro.php quic-features
```
