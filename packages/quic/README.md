# renesans/quic

QUIC v1, TLS 1.3, HTTP/3, WebTransport over HTTP/3 и HTTP/2 для Renesans: проводной кодек, packet/header
protection AES-128-GCM, Retry integrity, X25519/TLS handshake, QUIC connection поверх UDP,
HTTP/3 (QPACK dynamic/Huffman, GOAWAY/cancel) и WebTransport-h3 (draft-17), а также адаптер
WebTransport over HTTP/2. X25519 считается через libsodium при наличии
`ext-sodium` (иначе OpenSSL fallback), публичный ключ сертификата кэшируется в
`CertificateVerifier` (LRU на 64 DER-сертификата).

Пространство имён: `Renesans\Quic`.

Требования: PHP 8.6, `ext-openssl` (AES-128-GCM/AES-ECB header protection и X25519 fallback),
пакеты `renesans/server` (UDP-транспорт), `renesans/event-loop` (таймеры PTO) и
`renesans/http2` (примитивы HTTP/2 для адаптера WebTransport over HTTP/2). `ext-sodium` опционален и ускоряет X25519; при его
отсутствии автоматически используется OpenSSL fallback (`X25519OpenSsl`).

## Установка

```bash
composer require renesans/quic
```

## Что уже реализовано

- `VarInt` — переменная длина 1/2/4/8 байт (RFC 9000 §16), значения `0..2^62-1`,
  `encode`/`decode`/`decodeAt`/`read`.
- `ConnectionId` — валидация длины 0..20 байт, hex-преобразование.
- `PacketNumber` — выбор длины, кодирование усечённого номера и восстановление по окну
  (`decode`, RFC 9000 Appendix A).
- `PacketCodec` — сериализация/разбор заголовков `InitialPacket`, `ZeroRttPacket`,
  `HandshakePacket`, `RetryPacket`, `VersionNegotiationPacket` и `ShortPacket`, включая
  coalesced-датаграммы (`decodeDatagram()`).
- `FrameCodec` — кодирование/декодирование фреймов RFC 9000 §19: `PADDING`, `PING`, `ACK`
  (включая ECN), `RESET_STREAM`, `STOP_SENDING`, `CRYPTO`, `NEW_TOKEN`, `STREAM` (с
  `OFF/LEN/FIN`), `MAX_DATA`, `MAX_STREAM_DATA`, `MAX_STREAMS`, `DATA_BLOCKED`,
  `STREAM_DATA_BLOCKED`, `STREAMS_BLOCKED`, `NEW_CONNECTION_ID`, `RETIRE_CONNECTION_ID`,
  `PATH_CHALLENGE`, `PATH_RESPONSE`, `CONNECTION_CLOSE` (transport/application) и
  `HANDSHAKE_DONE`.
- `Hkdf` — HKDF-SHA256 и TLS 1.3 `HKDF-Expand-Label`.
- `InitialSecrets` — вывод Initial secrets/keys по RFC 9001 §5.2 (проверено на векторах A.1).
- `PacketCipher` — AES-128-GCM packet protection и header protection (sample/AES-ECB) для
  Initial/Handshake/0-RTT/Short пакетов; `protect()`/`open()` с проверкой тега.
- `RetryIntegrity` — Retry integrity tag (RFC 9000 §5.8): `sign()`/`verify()`/`computeTag()`.
- `X25519`/`X25519KeyPair` — генерация/импорт X25519-ключей и ECDHE shared secret через OpenSSL
  (libsodium при наличии `ext-sodium`, иначе OpenSSL fallback `X25519OpenSsl`).
- `Tls13KeySchedule`/`Transcript` — TLS 1.3 key schedule для `TLS_AES_128_GCM_SHA256`:
  early/derived/handshake/master/c hs/s hs/ap traffic secrets, finished key/verify_data,
  traffic upd и QUIC packet keys через `quic key`/`quic iv`/`quic hp`.
- `HandshakeMessage`/`HandshakeCodec`/`HandshakeType` — 24-битный handshake framing без record layer
  (QUIC CRYPTO stream).
- `ClientHello`/`ServerHello`/`EncryptedExtensions`/`CertificateMessage`/`CertificateEntry`/
  `CertificateVerify`/`Finished` — кодирование/разбор TLS 1.3 handshake-сообщений.
- `TlsExtension`/`ExtensionCodec`/`ExtensionType`/`Tls13Extensions` — расширения TLS 1.3:
  supported_versions, supported_groups, key_share X25519, signature_algorithms, ALPN (h3),
  quic_transport_parameters и парсеры.
- `Tls13Client`/`Tls13Server` — state machine 1-RTT handshake для QUIC CRYPTO stream:
  ClientHello → ServerHello → EncryptedExtensions → Certificate → CertificateVerify → Finished,
  `HandshakeBuffer` для фрагментированных сообщений, `HandshakeOutput` с `EncryptionLevel`
  (`INITIAL`/`HANDSHAKE`/`APPLICATION`), вывод handshake/application `TrafficSecrets` с
  `PacketKeys` (готовы для `PacketCipher`). Проверена взаимная расшифровка application-пакета
  ключами, выведенными из handshake.
- `CertificateSigner`/`CertificateVerifier`/`TlsSignature` — подпись и проверка
  `CertificateVerify` через OpenSSL: ECDSA P-256 (SHA-256), ECDSA P-384 (SHA-384), Ed25519,
  RSA-PSS RSAE/PSS SHA-256/SHA-384 (`openssl_sign`/`openssl_verify` с PSS padding).
- `X509` — преобразования PEM/DER сертификатов.
- `CertificateValidator` — trust store из PEM/файла/системного хранилища, проверка подписи
  цепочки (leaf → intermediates → trust anchor), сроков действия, Basic Constraints CA,
  SAN DNS/IP и wildcard (`*.example.com`), fallback на CN; RFC 5280-проверки:
  `pathLenConstraint`, `keyUsage` (`digitalSignature` для leaf, `keyCertSign` для издателей),
  `extendedKeyUsage` (`serverAuth`/`clientAuth` по назначению); name constraints для DNS,
  IP (IPv4/IPv6 CIDR), email, URI и directoryName (permitted/excluded); обработка политик:
  `certificatePolicies`, `anyPolicy`, `policyMappings`, `policyConstraints`
  (`requireExplicitPolicy`/`inhibitPolicyMapping`) и `inhibitAnyPolicy`; CRL и delta CRL
  (`CRLNumber`/`DeltaCRLIndicator`/`removeFromCRL`, объединение base+delta); OCSP
  BasicResponse direct issuer и delegated responder (цепочка responder-сертификата,
  `id-kp-OCSPSigning`, responderID, CertID issuer hashes, сроки); загрузка CRL/OCSP по CDP/
  FreshestCRL/AIA URI через опциональный callable или `Internal\RevocationFetcher`
  (http/https/file, timeout, OCSP POST `application/ocsp-request` с GET-fallback,
  `Internal\OcspRequest`); подгрузка недостающих issuer-сертификатов по AIA caIssuers
  (PEM/DER/PKCS#7, лимиты глубины/числа fetch); кэширование CRL/OCSP/AIA через
  `Internal\RevocationCache` (`ArrayRevocationCache`/`FileRevocationCache` с TTL);
  strict-проверка свежести (`thisUpdate`/`nextUpdate`, `strictRevocation`).
  Конструктор: `new CertificateValidator($trustedPem, $crlsPem = [], $allowedPolicies = [],
  $revocationFetcher = null, $strictRevocation = false, $revocationCache = null)`,
  `validate(..., $purpose = 'server', $ocspResponseDer = null)`. Включается явно:
  `new Tls13Client(..., certificateValidator: $validator, serverName: 'host')` или
  `QuicConnection::client(..., certificateValidator: $validator, serverName: 'host')` /
  `QuicClient::connect(..., certificateValidator: $validator, serverName: 'host')`.
  Также отправляется SNI (`server_name` extension).
- **Mutual TLS (mTLS):** `CertificateRequest` с `signature_algorithms`; сервер при передаче
  `clientCertificateValidator` запрашивает клиентский сертификат, проверяет цепочку через
  `CertificateValidator::validateChain()` и подпись `CertificateVerify` с контекстом client;
  клиент передаёт сертификат/ключ через `clientPrivateKey`, `clientCertificatePem`,
  `clientSignatureScheme` (`Tls13Client`, `QuicConnection::client`, `QuicClient::connect`).
  Серверный сертификат клиента доступен через `clientCertificate()`/`server->clientCertificate()`.
- `TransportParameters` — кодирование/декодирование QUIC transport parameters (RFC 9000 §18),
  включая `initial_source_connection_id`, `original_destination_connection_id`,
  `retry_source_connection_id`, `max_datagram_frame_size` (RFC 9221).
- `QuicConnection` — состояние QUIC v1 соединения: Initial/Handshake/1-RTT spaces, защита
  пакетов, CRYPTO-фрагментация и reassembly, ACK-обработка, Version Negotiation, STREAM
  reassembly, закрытие соединения, callback-события и QUIC DATAGRAM
  (`sendDatagram`/`onDatagram`).
  - **Retry:** серверный Retry с токеном и `RetryIntegrity`, проверка `retry_source_connection_id`,
    повтор ClientHello с новым DCID/ключами; `QuicServer(..., requireRetry: true)`.
  - **Anti-amplification:** сервер до подтверждения адреса не отправляет больше 3× полученных
    байт; адрес подтверждается Handshake-пакетом или валидным Retry-токеном.
  - **Потери/PTO:** ACK удаляет подтверждённые пакеты из `sentPackets`; loss detection по
    packet threshold (3) и time threshold (9/8 RTT) с оценкой RTT (`smoothed_rtt`/`rttvar`),
    повтор потерянных CRYPTO/STREAM/HandshakeDone/Reset/Stop; PTO с RTT-based backoff;
    `nextTimeout()`, `onTimeout()` и `retransmitUnacked()`; отдельные ACK-only пакеты при
    отсутствии исходящих данных; `QuicServer`/`QuicClient` планируют таймеры через
    `EventLoop::delay()`.
  - **Flow control:** `MAX_DATA`, `MAX_STREAM_DATA`, `MAX_STREAMS`, проверка лимитов на
    отправку и приём, автоматическая выдача обновлений окна.
  - **Reset/stop:** `RESET_STREAM`, `STOP_SENDING`, `resetStream()`, `stopSending()`,
    `isStreamReset()`; запись в остановленный/сброшенный поток отклоняется.
  - **KeyUpdate:** `KeyUpdate` (TLS 1.3 post-handshake), `sendKeyUpdate()`, ротация
    send application secret и `KeyPhase`; при `request_update` встречная сторона
    автоматически отвечает своим `KeyUpdate`.
  - **Сессии/PSK:** `NewSessionTicket`, `ClientResumptionTicket`, `ServerTicketStore`,
    `PreSharedKey` — сервер выдаёт `NewSessionTicket` (`Tls13Server::issueNewSessionTicket()`,
    `QuicConnection::issueNewSessionTicket()`), клиент хранит resumption ticket/PSK и делает
    PSK-binder в ClientHello; возобновлённый handshake выбирает PSK и пропускает серверные
    `Certificate`/`CertificateVerify`.
  - **0-RTT:** `early_data` extension в ClientHello/EncryptedExtensions, early traffic keys,
    `ZeroRttPacket`, ранние STREAM/DATAGRAM до завершения handshake, общий Application Data
    packet number space с 1-RTT, учёт 0-RTT в congestion/pacer/loss recovery (потерянный
    принятый 0-RTT STREAM переотправляется в 1-RTT), `QuicConnection::client(resumptionTicket: ...)`,
    `QuicConnection::server(ticketStore: ...)`, `isEarlyDataAccepted()`, `resumptionTicket()`.
    Replay protection: `ServerTicketStore::consumeEarlyData()` через подключаемый
    `EarlyDataReplayCache` (`InMemoryEarlyDataReplayCache` по умолчанию,
    `Internal\RedisEarlyDataReplayCache` через callable-контракт `SET NX PX`).
  - **Congestion control:** `CongestionController` (NewReno-подобные slow start/congestion
    avoidance, учёт `bytesInFlight` по 1-RTT ack-eliciting пакетам, реакция на loss/PTO),
    ограничение очереди отправки по congestion window, `Pacer` (byte token bucket, rate =
    1.25 × cwnd / smoothed_rtt) с таймером в `nextTimeout()`; доступны
    `congestionWindow()`/`bytesInFlight()`.
  - **CID и миграция:** `issueNewConnectionId()`, `rotatePeerConnectionId()`
    (`NEW_CONNECTION_ID`/`RETIRE_CONNECTION_ID`), `PATH_CHALLENGE`/`PATH_RESPONSE`
    (`initiatePathChallenge()`, `isPathValidated()`); `QuicServer` маршрутизирует пакеты по
    destination CID и при смене peer-адреса инициирует проверку нового пути.
  - **Retry/stateless reset:** Retry-токен с версией, TTL (60 сек), привязкой к ODCID и
    peer-адресу, HMAC constant-time; `Crypto\StatelessReset` для reset-токена/пакета,
    сервер отвечает Stateless Reset на неизвестный short packet, клиент закрывает соединение
    по валидному reset; `retryPeerAddress`, `retryTokenTtl`, `statelessResetSecret`.
  - **Метрики:** `metrics(): Observability\QuicMetrics` — RTT (`smoothed/latest/min`),
    cwnd/slow-start threshold, `bytesInFlight`, packet/byte counters, `packetsLost`,
    `retransmissions`, early-data/path-validation flags, `pendingSendFrames`, `toArray()`.
  - **Прочее:** подавление duplicate packet numbers, проверка серверных transport parameters
    (`original_destination_connection_id`, `initial_source_connection_id`,
    `retry_source_connection_id`), `RESET_STREAM_AT` (0x24, transport param 0x1d
    `reset_stream_at`), миграция 4-tuple (`QuicServer` по destination CID, PATH_CHALLENGE).
- `QuicServer`/`QuicClient` — UDP-обёртки над `renesans/server::UdpSocket` и `QuicConnection`:
  сервер маршрутизирует соединения по peer-адресу, клиент устанавливает QUIC-соединение.
- `Http3Frame`/`Http3FrameCodec`/`Http3FrameParser`, `Http3Settings`, `Http3Setting`,
  `Http3Connection` — HTTP/3: control stream SETTINGS, request/response HEADERS/DATA
  на client-initiated bidi streams, HTTP/3 Datagrams (Quarter Stream ID), QPACK
  dynamic/Huffman, GOAWAY (`goAway()`/`onGoAway()`/`isGoingAway()`), отмена потоков
  (`cancelStream()`, `stopStream()`, `onCancel()`, `pollStreamCancellations()`) и
  автоматическая propagation `RESET_STREAM`/`RESET_STREAM_AT`/`STOP_SENDING`.
  - **Server push:** `PUSH_PROMISE` (0x05), push streams (0x01), `MAX_PUSH_ID` (0x0D),
    `CANCEL_PUSH` (0x03); `pushPromise()`, `onPushPromise()`, `onPush()`, `pushes()`,
    `Http3Push`, отмена push и проверка GOAWAY/лимитов.
  - **Приоритизация RFC 9218:** `Http3Priority` (u=0..7, incremental, default u=3/i=0),
    `setStreamPriority()`/`streamPriority()`/`priority` в request/response; QUIC-планировщик
    `QuicConnection` (`setStreamPriority()`/`streamPriority()`/`pendingStreamOrder()`):
    control/ACK первыми, затем data по urgency, non-incremental раньше incremental, FIFO и
    round-robin для incremental; смена приоритета перестраивает очередь, ретрансмиссии
    используют актуальный приоритет; HTTP/3 control/QPACK streams имеют `u=0`; отложенные
    записи `request(..., defer: true)`/`queueStreamData()`/`flushPendingWrites()`.
  - **Capsules:** `CapsuleDecoder` с лимитом размера capsule (1 MiB), partial/coalesced
    буферы, unknown capsules игнорируются, close/drain payload валидируется.
- `QPack`/`QPackDynamicTable`/`QPackEncoder`/`QPackDecoder`/`QPackHuffman` — QPACK:
  Huffman, static/dynamic table с eviction и защитой незавершённых ссылок, encoder/decoder
  streams (0x02/0x03), capacity/insert/duplicate/section ack/stream cancellation/insert
  count increment, blocked streams и `QPackBlockedException`.
- `WebTransportSession`/`WebTransportStream` — WebTransport over HTTP/3 по
  draft-ietf-webtrans-http3-17: расширенный CONNECT (`:protocol webtransport-h3`), сигнал
  `WT_STREAM` 0x41, unidirectional тип 0x54, двунаправленные/однонаправленные потоки,
  HTTP Datagrams с Quarter Stream ID, `WT_CLOSE_SESSION` при закрытии.
  - **Capsules и flow control:** `Capsule`/`CapsuleCodec` (HTTP/3 capsule framing),
    `WebTransportCapsule` — разбор `WT_MAX_DATA`, `WT_MAX_STREAMS_BIDI`/`UNI` и
    ограничение отправки, `grantMaxData()`/`grantMaxStreams()`; отправка и обработка
    `WT_DATA_BLOCKED`/`WT_STREAMS_BLOCKED_BIDI`/`UNI` (`sendDataBlocked()`,
    `sendStreamsBlocked()`, `onBlocked()`, геттеры лимитов).
  - **DRAIN/CLOSE и reset propagation:** `drain()`, `close()`, `markRemoteDraining()`,
    `isDraining()`, `onDraining()`; `RESET_STREAM_AT`/`RESET_STREAM`/`STOP_SENDING`
    доставляются в `WebTransportStream::onReset()/isReset()/resetErrorCode()/
    resetReliableSize()` и `QuicConnection::onStreamReset()/onStopSending()`.
  - **RESET_STREAM_AT:** `ResetStreamAtFrame`, `TransportParameters::$resetStreamAt`,
    `QuicConnection::resetStreamAt()`, `WebTransportSession::resetStream()`.
  - **Ранние потоки/датаграммы:** потоки и датаграммы, пришедшие до регистрации сессии/
    CONNECT response, буферизуются и доставляются после установления; колбэки ранних
    потоков вызываются после регистрации.
  - **WebTransport over HTTP/2:** реальный адаптер
    `WebTransport\Http2\Http2WebTransportAdapter` (`StreamTransport` + `DatagramTransport` +
    `SessionAwareTransport`) и wire-слой `Http2Connection` поверх примитивов `renesans/http2`
    (`FrameParser`/`FrameCodec`/`Settings`/`WindowUpdate`/`RstStream`/`GoAway`/`Ping`/
    `HpackEncoder`/`HpackDecoder`/`ConnectionPreface`): client/server preface, SETTINGS
    handshake + ACK и применение peer settings (initial window delta, max frame size, HPACK
    table size), HEADERS + CONTINUATION (PADDED/PRIORITY), HPACK, DATA chunking, per-stream и
    connection flow control, WINDOW_UPDATE, RST_STREAM, GOAWAY, PING ACK, PRIORITY
    (encode/decode/сохранение), unknown frames игнорируются; non-blocking duplex
    `ByteTransport` + `StreamByteTransport` поверх stream resource (TCP loopback и т.п.).
    Адаптер поднимает extended CONNECT `:protocol webtransport` для сессии, принимает/отклоняет
    её (`acceptSession`/`rejectSession`), открывает клиентские bidi/uni HTTP/2-потоки через
    HEADERS с привязкой к session ID, обрабатывает серверные ответы/данные на bidi,
    маршрутизирует DATA/RST_STREAM/close/drain в
    `Http2WebTransportSession`/`Http2WebTransportStream`, передаёт DATAGRAM capsules (type
    0x00) на CONNECT stream и безопасно обрабатывает unknown/malformed capsules; сессия
    подключается через `SessionAwareTransport::bindSession()`, поддержан capsule `DATAGRAM`.
    Транспортно-независимый слой `Http2WebTransportSession`/`Http2WebTransportStream` +
    `StreamTransport`/`DatagramTransport` сохранён; `InMemoryStreamTransport` — тестовый/
    простейший транспорт, реальный адаптер — `Http2WebTransportAdapter` + `Http2Connection` +
    `StreamByteTransport`.
  - **Hardening HTTP/2:** проверка `maxConcurrentStreams` (`REFUSED_STREAM` при превышении),
    лимит сессий адаптера (опциональный `maxSessions`), очистка закрытых/сброшенных потоков
    и adapter-карт (`sessions`, `requestHeaders`, `streamSessions`, `pending*`) по
    close/reset/GOAWAY/EOF с ограничением их размеров и очистка `$priorities`. Overflow
    удалённых потоков и закрытая сессия отклоняются до отправки `:status 200`: адаптер
    вызывает `assertCanAcceptRemoteStream()`, при ошибке отправляется
    `RST_STREAM(REFUSED_STREAM)` без `HEADERS` (пустой uni-поток с END_STREAM в пределах
    лимита принимается). Валидация
    заголовков и pseudo-заголовков CONNECT/extended CONNECT (порядок, дубли, обязательные
    pseudo, запрет connection-specific и TE кроме `trailers`) и `:status` дочерних потоков;
    ошибки → `RST_STREAM(PROTOCOL_ERROR)`/reset без вызова listener. Backpressure: DATA
    credit возвращается только после доставки приложению (`releaseStreamCredit()`), очереди
    `pendingEvents` потока (по байтам/числу; переполнение → reset `ENHANCE_YOUR_CALM`) и
    `pendingDatagrams` ограничены (лишние датаграммы отбрасываются). State machine (SETTINGS
    первым кадром, DATA только после HEADERS, HEADERS после remote END_STREAM отклоняются),
    HPACK-прескан блока до декодирования, маппинг ошибок длин кадров на `FRAME_SIZE_ERROR`
    и корректное завершение close при EOF/closed/broken pipe. `HeaderValidator` строго
    проверяет имена/значения по RFC 9113 (control-символы 0x00–0x1F/0x7F и ведущие/
    замыкающие SP/HTAB запрещены) во входящих HEADERS, отправке и `validateConnectHeaders()`.
    1xx-ответы (кроме `101`: он отклоняется — `markRejected()` на сессии и
    `RST_STREAM(PROTOCOL_ERROR)` на дочернем потоке адаптера) пропускаются до финального
    ответа; partial SETTINGS сохраняют прежние значения, delta
    `INITIAL_WINDOW_SIZE` считается от актуального значения, отсутствие
    `MAX_CONCURRENT_STREAMS` = unlimited, явный `0` блокирует новые потоки. Закрытие/сброс
    потоков и сессии возвращают connection flow-control credit и очищают таблицы; лимиты
    сессии — `MAX_TRACKED_STREAMS=1024`, `MAX_PENDING_INCOMING_STREAMS=256`,
    `MAX_PENDING_RESETS=256` (переполнение → `Http3Exception`/reset).
  - **Hardening-тест HTTP/2:** `packages/quic/tests/WebTransportHttp2HardeningTest.php` —
    лимиты потоков/сессий и adapter-карт, overflow-потоки до ответа 200, очистка,
    header/pseudo-валидация CONNECT, `:status` дочерних потоков, backpressure/лимиты
    очередей, state machine, HPACK-прескан, `FRAME_SIZE_ERROR`, close при EOF/reset, возврат
    flow-control credit при закрытии, partial SETTINGS, строгая валидация заголовков,
    отклонение 101 и 1xx-ответы; 21 tests / 322 assertions.
  - **Wire-тест HTTP/2:** `packages/quic/tests/WebTransportHttp2WireTest.php` — реальный
    loopback TCP с настоящими HTTP/2 байтами (SETTINGS handshake, extended CONNECT
    success/403, фрагментация HEADERS/CONTINUATION, одновременные bidi/uni потоки, серверный
    echo, payload 200 KB с flow control/WINDOW_UPDATE, RST_STREAM reset propagation,
    drain/close capsules, unknown/malformed capsule, повторная сессия и GOAWAY, DATAGRAM
    capsules, PRIORITY); 7 tests / 127 assertions.

```php
use Renesans\Quic\ConnectionId;
use Renesans\Quic\Frame\PingFrame;
use Renesans\Quic\FrameCodec;
use Renesans\Quic\Packet\InitialPacket;
use Renesans\Quic\PacketCodec;
use Renesans\Quic\VarInt;

$wire = VarInt::encode(1_073_741_824); // 0xc000000040000000
$offset = 0;
$value = VarInt::decode($wire, $offset); // 1073741824

$packet = new InitialPacket(
    PacketCodec::VERSION_1,
    ConnectionId::fromHex('8394c8f03e515708'),
    ConnectionId::empty(),
    payload: FrameCodec::encode(new PingFrame()),
);
$datagram = PacketCodec::encode($packet);
$decoded = PacketCodec::decode($datagram);
```

## Что ещё НЕ реализовано

- TLS: распределённый anti-replay для 0-RTT требует внешнего backend через callable-контракт
  (`RedisEarlyDataReplayCache`), встроенного сетевого адаптера нет; ключ backend производный,
  raw ticket не хранится. RFC 5280: `strictRevocation` включается явно
  (иначе ошибка fetch откатывается к статическим CRL/OCSP), OCSP nonce не добавляется,
  для неизвестных digest OID в CertID остаётся сверка только serial; `fromFile()`/
  `fromSystemStore()` не принимают revocation cache; `CertificateValidator` нужно
  подключать явно (по умолчанию проверяется только `CertificateVerify` без trust store).
- QUIC: только QUIC v1 в `QuicConnection` (кодек заголовков умеет v2), только AES-128-GCM;
  нет ECN-congestion response, persistent congestion и полноценного slow-start pacing
  (pacing включается после первого RTT-замера); coalesced защищённые датаграммы не
  реализованы.
- HTTP/3: нет полного backpressure очереди запросов и ограничения на число одновременных
  открытых потоков сверх QUIC transport limits; per-stream priority scheduler в
  `QuicConnection` при этом реализован.
- WebTransport: спецификации draft-ietf-webtrans-http3-17 и draft-ietf-webtrans-http2-16 (не
  финальные RFC). WebTransport over HTTP/2 реализует потоки как отдельные HTTP/2-потоки с
  HEADERS-привязкой (session/stream type), а не через WT_STREAM capsules
  draft-ietf-webtrans-http2-16 — не wire-совместимо с этим черновиком, но работает поверх
  абстракции `StreamTransport`/`Http2WebTransportSession`. Сервер-инициируемые HTTP/2-потоки
  не поддерживаются (RFC 7540 не позволяет серверу открывать потоки вне PUSH_PROMISE:
  `Http2WebTransportAdapter::openStream()` при серверной стороне и непустом `$sessionId`
  бросает `Http3Exception`, при `$sessionId === 0` делегирует в
  `Http2Connection::openStream()`, который на сервере бросает `Http2TransportException`).
  PRIORITY/веса принимаются,
  валидируются и сохраняются, но полноценного приоритетного scheduler на HTTP/2-уровне нет.
  `Http2WebTransportAdapter` требует явного `pump()` на non-blocking транспорте; событийного
  адаптера `ByteTransport` к `Renesans\Server\Connection`/event loop нет (есть
  `StreamByteTransport`). Существующий `packages/http/src/Internal/Http2Connection.php` не
  расширялся — адаптер использует отдельное соединение на примитивах `packages/http2`.
- Retry/stateless reset: нет per-CID карты reset-токенов (токен выводится HMAC(secret, DCID))
  и rate-limit на reset-ответы; сервер не обрабатывает входящие Stateless Reset (только
  отправляет, клиент проверяет).

## Пример WebTransport over UDP

```php
use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3Request;
use Renesans\Quic\QuicClient;
use Renesans\Quic\QuicServer;
use Renesans\Quic\WebTransport\WebTransportStream;

$server = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey);
$server->onConnection(static function ($connection): void {
    $http3 = new Http3Connection($connection, true);
    $http3->onRequest(static function (Http3Request $request) use ($http3): void {
        if ($request->protocol !== 'webtransport-h3') {
            $http3->respond($request->streamId, 405);
            return;
        }

        $session = $http3->acceptWebTransport($request);
        $session->onStream(static function (WebTransportStream $stream): void {
            $stream->onData(static function (string $data, bool $fin) use ($stream): void {
                if ($stream->canWrite()) {
                    $stream->write('echo:' . $data, $fin);
                }
            });
        });
    });
});
$server->start();

$client = new QuicClient();
$connection = $client->connect($server->getAddress());
$http3 = new Http3Connection($connection, false);
$http3->onReady(static function () use ($http3, $client): void {
    $session = $http3->openWebTransportSession('localhost', '/wt');
    $session->onEstablished(static function () use ($session, $client): void {
        $stream = $session->openBidirectionalStream();
        $stream->write('hello', true);
        $client->flush();
    });
});
```

## Проверка сертификатов

```php
use Renesans\Quic\QuicConnection;
use Renesans\Quic\Tls\CertificateValidator;

$validator = CertificateValidator::fromFile('/etc/ssl/certs/ca-certificates.crt');
$client = QuicConnection::client(
    parameters: null,
    alpn: 'h3',
    certificateValidator: $validator,
    serverName: 'api.example.com',
);
```

Без `CertificateValidator` клиент проверяет только подпись `CertificateVerify` листовым
сертификатом — для production нужно передавать trust store и `serverName`.

## Бенчмарки

```bash
php -d opcache.enable_cli=1 benchmarks/bin/run-micro.php webtransport
```

Кейсы: `quic:connection_handshake`, `http3:request_response`,
`webtransport:session_establish`, `webtransport:stream_roundtrip`,
`webtransport:datagram_roundtrip`; группа `quic-features` дополнительно измеряет
KeyUpdate, PSK-возобновление, 0-RTT с early stream+datagram, RFC 5280-валидацию цепочки,
congestion control/pacing/loss detection, CID rotation, PATH_CHALLENGE, WebTransport
capsules/flow-control, RESET_STREAM_AT и буферизацию ранних потоков/датаграмм.

## Тесты

```bash
php vendor/bin/phpunit packages/quic/tests
```

Покрыты граничные значения varint, векторы packet number из RFC 9000 Appendix A, точные
байтовые раскладки заголовков/фреймов, coalesced-датаграммы, ECN и ошибки усечения.
