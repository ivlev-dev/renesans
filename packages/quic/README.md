# renesans/quic

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

QUIC v1, TLS 1.3, HTTP/3, WebTransport over HTTP/3 и WebTransport over HTTP/2
(draft-ietf-webtrans-http2-16) для Renesans: проводной кодек, packet/header
protection AES-128-GCM, Retry integrity, X25519/TLS handshake, QUIC connection поверх UDP,
HTTP/3 (QPACK dynamic/Huffman, GOAWAY/cancel), WebTransport-h3 (draft-17), а также
событийный сервер и адаптер WebTransport over HTTP/2 с capsules на одном CONNECT stream.
X25519 считается через libsodium при наличии
`ext-sodium` (иначе OpenSSL fallback), публичный ключ сертификата кэшируется в
`CertificateVerifier` (LRU на 64 DER-сертификата).

Пространство имён: `Renesans\Quic`.

Требования: PHP 8.6, `ext-openssl` (AES-128-GCM/AES-ECB header protection и X25519 fallback),
пакеты `renesans/network-policy` (общая SSRF-политика IP-адресов для `FetchUrlPolicy`),
`renesans/server` (UDP-транспорт и `Connection` для событийного HTTP/2 WebTransport),
`renesans/event-loop` (таймеры PTO и кооперативный `Connection::read()`) и
`renesans/http2` (примитивы HTTP/2 для адаптера WebTransport over HTTP/2). `ext-sodium` опционален и ускоряет X25519; при его
отсутствии автоматически используется OpenSSL fallback (`X25519OpenSsl`).

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/quic":"0.1.0"}}}'
composer require renesans/quic:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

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
  SAN DNS/IP и wildcard (`*.example.com`); hostname по умолчанию сверяется **только по SAN**,
  fallback на CN доступен только явной legacy-опцией `allowCommonNameFallback: true`;
  неподдерживаемые critical-расширения отклоняются; RFC 5280-проверки:
  `pathLenConstraint`, `keyUsage` (`digitalSignature` для leaf, `keyCertSign` для издателей),
  `extendedKeyUsage` (`serverAuth`/`clientAuth` по назначению); name constraints для DNS,
  IP (IPv4/IPv6 CIDR), email, URI и directoryName (permitted/excluded); обработка политик:
  `certificatePolicies`, `anyPolicy`, `policyMappings`, `policyConstraints`
  (`requireExplicitPolicy`/`inhibitPolicyMapping`) и `inhibitAnyPolicy`; CRL и delta CRL
  (`CRLNumber`/`DeltaCRLIndicator`/`removeFromCRL`, объединение base+delta); OCSP
  BasicResponse direct issuer и delegated responder (цепочка responder-сертификата,
  `id-kp-OCSPSigning`, responderID, CertID issuer hashes, сроки); отзыв проверяется для
  leaf **и всех промежуточных CA** цепочки (trust anchor не проверяется); загрузка CRL/OCSP по CDP/
  FreshestCRL/AIA URI через опциональный callable или `Internal\RevocationFetcher`;
  URL из сертификата проходят политику `Internal\FetchUrlPolicy` (построена на общем
  `Renesans\NetworkPolicy\IpAddressPolicy` из `renesans/network-policy`, том же блоклисте, что
  `EndpointAddressPolicy` OIDC и `SafeWebhookUrlPolicy`) до вызова fetcher:
  по умолчанию только `https://` и только глобальный unicast (2000::/3 для IPv6); блокируются
  private/loopback/link-local/metadata IPv4/IPv6, IPv4-mapped `::ffff:0:0/96`,
  IPv4-translated `::ffff:0:0:0/96`, NAT64 `64:ff9b::/96` и local-use `64:ff9b:1::/48`,
  6to4 `2002::/16`, Teredo `2001::/32`, ORCHID/ORCHIDv2, documentation `2001:db8::/32`/`3fff::/20`,
  site-local `fec0::/10`, ULA/link-local/multicast, а также decimal/octal/hex формы;
  проверяются все A/AAAA-ответы DNS и IP-пиннинг; редиректы по умолчанию запрещены (`maxRedirects: 0`), ответ ограничен по размеру,
  запросы rate-limit'ятся; `http://`/`file://` и приватные сети разрешаются только явным
  opt-in (`allowInsecureRevocationUrls: true` у валидатора; у `RevocationFetcher` —
  `allowInsecureSchemes`, `allowPrivateNetworks` или `RevocationFetcher::insecureForTests()`
  для локальных тестов). `RevocationFetcher` пиннит проверенный IP, проверяет имя/SNI,
  поддерживает ручной follow каждого redirect-hop с повторной проверкой политики, OCSP POST
  `application/ocsp-request` с GET-fallback, `Internal\OcspRequest`; подгрузка недостающих
  issuer-сертификатов по AIA caIssuers (PEM/DER/PKCS#7, лимиты глубины/числа fetch/размера);
  кэширование CRL/OCSP/AIA через `Internal\RevocationCache`
  (`ArrayRevocationCache`/`FileRevocationCache` с TTL); strict-проверка свежести
  (`thisUpdate`/`nextUpdate`, `strictRevocation`).
  Конструктор: `new CertificateValidator($trustedPem, $crlsPem = [], $allowedPolicies = [],
  $revocationFetcher = null, $strictRevocation = false, $revocationCache = null,
  $allowCommonNameFallback = false, $allowInsecureRevocationUrls = false)`,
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
  `retry_source_connection_id`, `max_datagram_frame_size` (RFC 9221). `TransportParameters::defaults()`
  задаёт 1 MiB `initial_max_data`/`initial_max_stream_data`, по 100 `initial_max_streams_bidi/uni`,
  `max_datagram_frame_size=65527`, `reset_stream_at=true`; `QuicServer` без явных параметров
  дополнительно выставляет `maxIdleTimeout=30_000` мс.
- `QuicConnection` — состояние QUIC v1 соединения: Initial/Handshake/1-RTT spaces, защита
  пакетов, CRYPTO-фрагментация и reassembly, ACK-обработка, Version Negotiation, STREAM
  reassembly, закрытие соединения, callback-события и QUIC DATAGRAM
  (`sendDatagram`/`onDatagram`).
  - **Retry:** серверный Retry с токеном и `RetryIntegrity`, проверка `retry_source_connection_id`,
    повтор ClientHello с новым DCID/ключами; `QuicServer` по умолчанию работает с
    `requireRetry: true` (безопасный дефолт против amplification/спуфинга), у
    `QuicConnection::server()` дефолт `requireRetry: false` сохранён для low-level/бенчмарков,
    но anti-amplification при этом всё равно действует.
  - **Anti-amplification и валидация адреса:** серверное соединение всегда стартует с
    `addressValidated = false` (в т.ч. при `requireRetry: false`); адрес подтверждается
    валидным Retry-токеном или успешно расшифрованным Handshake-пакетом
    (`isAddressValidated()`); до подтверждения сервер не отправляет больше 3× полученных
    байт (лишние пакеты не отправляются/остаются в очереди, а не обрывают соединение).
    `QuicServer` дополнительно применяет per-IP token-bucket rate-limit
    (`rateLimitPerSecond: 100.0`, `rateLimitBurst: 200`), лимиты
    `maxConnections: 1024` и `maxConnectionsPerPeer: 8`, `maxIdleTimeout: 30s` по умолчанию,
    отбрасывает мусорные/слишком
    короткие (<1200) Initial-датаграммы и вызывает пользовательские `onConnection`
    callbacks только после валидации пакета/адреса (или аутентифицированного 0-RTT),
    очищает невалидированные соединения старше 60 с.
  - **TLS по умолчанию:** `Tls13Client`/`QuicConnection::client()`/`QuicClient::connect()` при
    отсутствии `certificateValidator` создают `CertificateValidator::fromSystemStore()` и требуют
    непустой `serverName` (SNI + проверка имени); отключение проверки — только явный
    `insecure: true` (несовместим с переданным валидатором).
  - **Idle timeout, стримы, coalesced:** `maxIdleTimeout` (минимум из локальных/peer-параметров,
    не менее 3×PTO по RFC 9000 §10.1) закрывает соединение и уведомляет `onClose`; после
    `MAX_CONSECUTIVE_PTO` последовательных PTO соединение закрывается `NO_VIABLE_PATH` (0x10);
    входящие peer-стримы сверяются с локальными `initial_max_streams_bidi/uni`; поддерживаются
    coalesced-датаграммы (`PacketCodec::splitDatagram()`/`decodeDatagram()`) и PN>2³²
    (nonce/header protection); `ConnectionAckState` ограничивает историю 256 диапазонами.
  - **Frame-level enforcement и аутентификация:** допустимые frame types проверяются по
    encryption level (RFC 9000 Table 3): Initial/Handshake — только
    PADDING/PING/ACK/CRYPTO/CONNECTION_CLOSE (transport); 0-RTT — только
    STREAM/DATAGRAM/RESET_STREAM/STOP_SENDING/MAX_*/BLOCKED/PADDING/PING/CONNECTION_CLOSE;
    1-RTT — application-фреймы; нарушения закрывают соединение с `PROTOCOL_VIOLATION`
    (0x0A) до доставки фреймов. Application callbacks для 0-RTT вызываются только после
    валидации ticket/replay-cache, а 1-RTT application-фреймы до завершения handshake
    буферизуются (лимит 256 фреймов / 1 MiB) и доставляются только после аутентификации
    handshake. `HANDSHAKE_DONE` принимается только клиентом, `NEW_TOKEN` — только клиентом.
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
    HTTP/3 принимает аутентифицированные 0-RTT STREAM/запросы (`isEarlyDataAuthenticated()`,
    буферизует потоки до SETTINGS и обрабатывает их без потери после handshake); pre-auth
    Initial/Handshake STREAM по-прежнему не доставляются.
    Replay protection: `ServerTicketStore::consumeEarlyData()` через подключаемый
    `EarlyDataReplayCache` (`InMemoryEarlyDataReplayCache` по умолчанию — только для
    single-worker/тестов; `Internal\RedisEarlyDataReplayCache` через callable-контракт
    `SET NX PX`). **Для multi-worker/многонодового деплоя общий replay-cache обязателен:**
    используйте `ServerTicketStore::forMultiWorker($sharedCache)` или
    `new ServerTicketStore($cache, requireSharedReplayCache: true)` — они fail-fast
    отклоняют in-memory cache; `usesSharedReplayCache()` показывает режим.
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
- **Внутренняя декомпозиция (internal, не публичный API):** `QuicConnection` оставляет
  публичный фасад и делегирует подсистемы классам `Internal\Connection*` (send scheduler и
  приоритеты, ACK state, loss recovery/PTO/RTT, stream state/flow-control/reassembly,
  packet protection, retry tokens, path/CID state, TLS/crypto state, 0-RTT accounting,
  буфер application-фреймов до аутентификации, event listeners). `Http3Connection` аналогично
  делегирует `Http3\Internal\*` (нормализация заголовков/приоритеты, deferred writes,
  QPACK controller, push manager, чтение varint). Публичные методы и поведение не изменились.
- `QuicServer`/`QuicClient` — UDP-обёртки над `renesans/server::UdpSocket` и `QuicConnection`:
  сервер маршрутизирует соединения по peer-адресу, применяет безопасные дефолты
  (`requireRetry: true`, per-IP rate-limit, `maxConnections`/`maxConnectionsPerPeer`,
  `maxIdleTimeout=30s`, фильтрация невалидных датаграмм, callbacks после валидации), клиент
  проверяет TLS по системным CA с обязательным `serverName` и устанавливает QUIC-соединение.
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
  - **WebTransport over HTTP/2 (draft-ietf-webtrans-http2-16):** одна сессия занимает
    ровно один bidirectional extended CONNECT stream (`:protocol webtransport`); все
    логические WT-потоки, датаграммы, flow-control, reset и close/drain передаются
    capsules в DATA-фреймах этого CONNECT stream, отдельных дочерних HTTP/2-потоков и
    `wt-session-id`/`wt-stream-type` больше нет. Логические WT stream ID по QUIC-правилам:
    client bidi 0,4,...; server bidi 1,5,...; client uni 2,6,...; server uni 3,7,...;
    неявно открытые младшие ID учитываются в лимитах. `WebTransportCapsule`: `PADDING`
    0x190B4D38, `RESET_STREAM` 0x190B4D39, `STOP_SENDING` 0x190B4D3A, `STREAM_FIN`
    0x190B4D3B (FIN bit), `STREAM` 0x190B4D3C, `MAX_DATA` 0x190B4D3D, `MAX_STREAM_DATA`
    0x190B4D3E, `MAX_STREAMS_BIDI`/`UNI` 0x190B4D3F/40, `DATA_BLOCKED` 0x190B4D41,
    `STREAM_DATA_BLOCKED` 0x190B4D42, `STREAMS_BLOCKED_BIDI`/`UNI` 0x190B4D43/44,
    `DATAGRAM` 0x00, `CLOSE_SESSION` 0x2843, `DRAIN_SESSION` 0x78AE. Семантика:
    `RESET_STREAM` с reliable size, равным числу отправленных/полученных байт `STREAM`
    (иначе `WT_STREAM_STATE_ERROR`), `STOP_SENDING` и ответный reset, flow-control
    сессии/потоков/количества потоков (`MAX_*` и blocked capsules, запрет non-increasing
    MAX), state validation, `CLOSE_SESSION` (UTF-8 reason ≤1024 байт + END_STREAM),
    `DRAIN_SESSION`, clean END_STREAM close, `DATAGRAM` без flow-control и с payload не
    больше `CapsuleCodec::MAX_CAPSULE_SIZE` (1 MiB; превышение → `Http3Exception`, сессия
    остаётся открытой, ровно 1 MiB поддерживается), `PADDING`/unknown capsules
    игнорируются. Для локально инициированного ещё не открытого потока
    `WT_STREAM_DATA_BLOCKED`/`WT_RESET_STREAM`/`WT_STOP_SENDING`/`WT_MAX_STREAM_DATA`
    сначала отправляют пустой `WT_STREAM` (type `0x190B4D3C`, payload varint streamId);
    `Http2WebTransportStream` отслеживает это через `isOpenedOnTransport()`/
    `markOpenedOnTransport()` и не дублирует открытие.
  - **SETTINGS и WebTransport-Init:** `WebTransportHttp2Settings`: `WT_ENABLED` 0x2b67,
    `ENABLE_CONNECT_PROTOCOL` 0x08, `WT_INITIAL_MAX_DATA` 0x2b61,
    `WT_INITIAL_MAX_STREAM_DATA_UNI` 0x2b62, `WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL`
    0x2b63, `WT_INITIAL_MAX_STREAMS_UNI` 0x2b64, `WT_INITIAL_MAX_STREAMS_BIDI` 0x2b65,
    `WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE` 0x2b66; `defaultInitialLimits()` задаёт
    дефолты (1 MiB data/stream data, 100 bidi/uni streams), `webTransportServerExtras()`/
    `webTransportClientExtras()` добавляют к ним `WT_ENABLED=1` и
    `ENABLE_CONNECT_PROTOCOL=1` и принимают overrides; raw/extra SETTINGS при старте,
    обновлении и частичном обновлении, ACK-снапшоты initial limits новых сессий; значение
    >1 у `WT_ENABLED`/`ENABLE_CONNECT_PROTOCOL` от peer → connection `PROTOCOL_ERROR`;
    клиент не шлёт CONNECT до получения обоих `=1`, сервер рекламирует их автоматически.
    Клиентские интеграции/тесты должны рекламировать согласованный набор
    `webTransportClientExtras()`, серверные — `webTransportServerExtras()`.
    `WebTransportInit` — RFC 9651 Dictionary parser/encoder заголовка `WebTransport-Init`
    (`u`/`bl`/`br`, unknown keys/params игнорируются, невалидный → reject 4xx/ошибка
    сессии), merge `max(SETTINGS, header)`. `CapsuleDecoder::pushDetailed()` обрабатывает
    несколько крупных capsules в одном chunk и отдаёт байты для flow-control; HTTP/2 credit
    CONNECT stream удерживается до consume буферов WT-потоков и освобождается через
    `StreamTransport::releaseStreamCredit()`; лимиты pending buffers/streams/sessions.
    `WebTransportHttp2ProtocolException` и явные коды ошибок `WT_ERROR=0x100`,
    `WT_STREAM_STATE_ERROR=0x101`, `WT_FLOW_CONTROL_ERROR=0x102` (в draft-16 HTTP/2 error
    codes помечены `0xTBD`; перед RST_STREAM делается best-effort `WT_CLOSE_SESSION`).
  - **Wire-слой и адаптер:** `Http2Connection` поверх примитивов `renesans/http2`
    (`FrameParser`/`FrameCodec`/`Settings`/`WindowUpdate`/`RstStream`/`GoAway`/`Ping`/
    `HpackEncoder`/`HpackDecoder`/`ConnectionPreface`): client/server preface, SETTINGS
    handshake + ACK и применение peer settings (initial window delta, max frame size, HPACK
    table size), HEADERS + CONTINUATION (PADDED/PRIORITY), HPACK, DATA chunking, per-stream
    и connection flow control, WINDOW_UPDATE, RST_STREAM, GOAWAY, PING ACK, PRIORITY
    (encode/decode/сохранение), unknown frames игнорируются. `Http2WebTransportAdapter`
    (`StreamTransport` + `DatagramTransport` + `SessionAwareTransport`): `acceptSession`/
    `rejectSession`/`openSession`/`onConnectRequest`/`sessions`/`session`/
    `connectRequestHeaders`/`connection`/`pump`; `Http2WebTransportSession`/
    `Http2WebTransportStream` — транспортно-независимый слой (`bindSession()`),
    `InMemoryStreamTransport` остаётся тестовым транспортом. Реальные транспорты:
    `StreamByteTransport` (stream resource) и `ServerConnectionByteTransport` поверх
    `Renesans\Server\Connection` — кооперативный `Connection::read($chunkSize, 0.0)` внутри
    корутины, запись через `Connection::write()`, optional initialData и без второго
    watcher'а/busy-wait. `ServerConnectionByteTransport::read()` всегда сначала читает
    `Connection::read()` (даже если watcher уже видел EOF), чтобы забрать буфер;
    `eof` выставляется только после пустого чтения при `isReadEof()`/closed/
    `ConnectionClosedException`, а `isEof()` возвращает `false`, пока не отдан
    initialData/буфер. Аргументы `openSession()`/`acceptSession()` `initialMaxData`/
    `initialMaxStreamsBidi`/`initialMaxStreamsUni` могут только понижать send-лимиты
    относительно рекламированных peer SETTINGS (`min(peer, arg)`, `null` — как у peer,
    отрицательное значение → `Http3Exception`); receive-лимиты берутся из собственных
    advertised/acked SETTINGS и `WebTransport-Init` (`max`) и аргументами не поднимаются.
  - **Событийный сервер и HttpServer:** `Http2WebTransportServer` поверх
    `Connection`/`EventLoop`: `serve(Connection $connection, string $initialData = '')`
    (в корутине до EOF/close), `attach()`, `pump()`, `onConnectRequest(callable(int
    $streamId, array $headers, Http2WebTransportAdapter $adapter))`, `adapterFor()`,
    `connectionCount()`, `close()`, `connectionFactory` и опциональный последний параметр
    конструктора `array $extraSettings = []`; по умолчанию рекламирует полный набор
    `WebTransportHttp2Settings::webTransportServerExtras($extraSettings)` —
    `ENABLE_CONNECT_PROTOCOL=1`, `WT_ENABLED=1` и все `WT_INITIAL_*` из
    `defaultInitialLimits()`. Если передан `connectionFactory`, он сам отвечает за
    `extraSettings` при создании `Http2Connection`. `serve($connection)` без второго аргумента
    ожидает raw-поток с HTTP/2 preface (`TcpServer::onConnection`); `serve($connection, '')`
    или строка означают, что preface уже прочитан вызывающим (`HttpServer`); пустая строка —
    валидный случай. `HttpServer::onWebTransport(callable $handler)` вызывает handler
    `callable(Connection $connection, string $initialData)` для TLS ALPN h2 и cleartext
    prior-knowledge после чтения preface вместо встроенного `runHttp2()`; без handler
    поведение не меняется, HTTP/1.1 и h2c upgrade работают как раньше (h2c upgrade в WT
    handler не маршрутизируется). При установленном `onWebTransport` все h2-соединения
    сервера уходят в WebTransport-стек: обычные PSR HTTP/2-запросы по h2 на этом сервере
    одновременно не обслуживаются, совместного мультиплексирования нет.
    `WebTransport-Init` и `Origin` адаптер автоматически не добавляет/не проверяет —
    приложение передаёт/проверяет заголовки и отвечает через `rejectSession()`.
  - **Hardening HTTP/2:** проверка `maxConcurrentStreams` на CONNECT-потоках
    (`REFUSED_STREAM` при превышении), лимит сессий адаптера (`maxSessions`), очистка
    закрытых/сброшенных потоков и adapter-карт (`sessions`, `requestHeaders`,
    `connectRequests`, `clientOpenMeta`, `pending*`) по close/reset/GOAWAY/EOF с
    ограничением их размеров и очистка `$priorities`. Лимиты: pending CONNECT-запросов
    256 и 1 MiB данных до accept, `MAX_PENDING_INCOMING_STREAMS=256`,
    `MAX_TRACKED_STREAMS=1024`, `pendingDatagrams` (1024 / 1 MiB),
    `pendingEvents` потока (1024 / 1 MiB; переполнение → reset `ENHANCE_YOUR_CALM`).
    Валидация заголовков и pseudo-заголовков CONNECT (`HeaderValidator` по RFC 9113:
    control-символы 0x00–0x1F/0x7F, ведущие/замыкающие SP/HTAB запрещены) и `:status`;
    ошибки без вызова listener. Backpressure: DATA credit возвращается только после
    доставки приложению (`releaseStreamCredit()`); если `WT_CLOSE_SESSION` без END_STREAM
    закрыл сессию синхронно в listener, `handleDataReceived()` возвращает полный
    `strlen($data)`, кредит возвращается и байты не остаются в `unackedReceiveBytes`;
    state machine (SETTINGS первым кадром,
    DATA только после HEADERS и т.п.), HPACK-прескан, маппинг ошибок длин кадров на
    `FRAME_SIZE_ERROR`, корректное close при EOF/closed/broken pipe. 1xx-ответы (кроме
    `101` — отклоняется) пропускаются до финального ответа; partial SETTINGS сохраняют
    прежние значения, delta `INITIAL_WINDOW_SIZE` считается от актуального значения,
    `MAX_CONCURRENT_STREAMS=0` блокирует новые потоки.
  - **Тесты HTTP/2 WebTransport:** `WebTransportHttp2Draft16Test` — константы draft-16,
    coalesced крупные capsules в `CapsuleDecoder::pushDetailed()`, `WebTransport-Init`
    parser/encoder, raw SETTINGS/partial updates/ACK-снапшоты, отклонение `WT_ENABLED>1`
    (3 tests / 87 assertions); `WebTransportHttp2Test` — extended CONNECT headers,
    capsule streams/datagrams/blocked/session lifecycle, flow-control, resets/close
    (7 tests / 206 assertions); `WebTransportHttp2HardeningTest` — лимиты, очистка,
    header/pseudo-валидация, backpressure/очереди, state machine, HPACK-прескан,
    `FRAME_SIZE_ERROR`, partial SETTINGS, 1xx/101, ACK-снапшот (23 tests / 1455 assertions);
    `WebTransportHttp2WireTest` — loopback TCP и реальные HTTP/2 байты: SETTINGS, extended
    CONNECT success/403, фрагментация HEADERS/CONTINUATION, логические bidi/uni потоки без
    дочерних HEADERS, payload 200 KB с flow control/WINDOW_UPDATE, resets/drain/close/GOAWAY,
    DATAGRAM capsules, merge `WebTransport-Init`, неявно открытые ID, close validation,
    1xx/101, clean END_STREAM (13 tests / 248 assertions);
    `WebTransportHttp2EventLoopTest` — `TcpServer` + `Http2WebTransportServer` (2 tests /
    42 assertions); `WebTransportHttp2HttpServerTest` — `HttpServer::onWebTransport()` с
    prior-knowledge и TLS ALPN h2 (2 tests / 43 assertions);
    `WebTransportHttp2ReviewRegressionTest` — регрессии по ревью: дефолтные/настраиваемые
    SETTINGS, clamping send-лимитов, пустой `WT_STREAM` перед blocked/reset/stop/max,
    возврат HTTP/2 credit при `WT_CLOSE_SESSION` без END_STREAM, лимит DATAGRAM 1 MiB и
    дочитывание буфера `ServerConnectionByteTransport` до EOF (6 tests / 159 assertions).
    Полный профильный прогон `packages/quic/tests packages/http2/tests` — 462 tests /
    44064 assertions.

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
  raw ticket не хранится. Для multi-worker деплоя используйте
  `ServerTicketStore::forMultiWorker()`/`requireSharedReplayCache: true`; default in-memory
  cache рассчитан только на один процесс. RFC 5280: `strictRevocation` включается явно
  (иначе ошибка fetch откатывается к статическим CRL/OCSP), OCSP nonce не добавляется,
  для неизвестных digest OID в CertID остаётся сверка только serial; `fromFile()`/
  `fromSystemStore()` не принимают revocation cache/fetcher. Клиент по умолчанию проверяет
  сертификат через системное хранилище CA (`fromSystemStore()`); для приватного CA передайте
  свой `CertificateValidator`, а `insecure: true` — явный opt-out только для тестов/отладки.
  `RevocationFetcher` по умолчанию не ходит по `http://`/`file://` и в приватные сети —
  это требует явного opt-in.
- QUIC: только QUIC v1 в `QuicConnection` (кодек заголовков умеет v2), только AES-128-GCM;
  нет ECN-congestion response, persistent congestion и полноценного slow-start pacing
  (pacing включается после первого RTT-замера).
- HTTP/3: нет полного backpressure очереди запросов и ограничения на число одновременных
  открытых потоков сверх QUIC transport limits; per-stream priority scheduler в
  `QuicConnection` при этом реализован.
- WebTransport: спецификации draft-ietf-webtrans-http3-17 и draft-ietf-webtrans-http2-16 (не
  финальные RFC). WebTransport over HTTP/2 реализован по draft-16: одна extended CONNECT
  stream и capsules (WT_STREAM/...); старый format с отдельными HTTP/2-потоками и
  HEADERS-привязкой удалён и не поддерживается. Коды ошибок в draft-16 помечены `0xTBD` —
  выбраны явные `WT_ERROR`/`WT_STREAM_STATE_ERROR`/`WT_FLOW_CONTROL_ERROR` 0x100..0x102.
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
  `InMemoryStreamTransport` остаётся тестовым транспортом; реальные —
  `Http2WebTransportAdapter` + `Http2Connection` + `StreamByteTransport`/
  `ServerConnectionByteTransport`. `WebTransport-Init` и `Origin` адаптер автоматически не
  добавляет/не проверяет — это делает приложение. Существующий
  `packages/http-server/src/Internal/Http2Connection.php` не расширялся — адаптер использует
  отдельное соединение на примитивах `packages/http2`.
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

## Пример WebTransport over HTTP/2

Сервер поверх `TcpServer`/`Connection` (handler выполняется в корутине):

```php
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http2\Settings;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportAdapter;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportServer;
use Renesans\Server\Connection;
use Renesans\Server\TcpServer;

$loop = new EventLoop();
Loop::set($loop);

$wt = new Http2WebTransportServer(new Settings(maxConcurrentStreams: 64));
$wt->onConnectRequest(function (int $streamId, array $headers, Http2WebTransportAdapter $adapter): void {
    $session = $adapter->acceptSession($streamId);
    $session->onStream(static function ($stream): void {
        $stream->onData(static function (string $data, bool $fin) use ($stream): void {
            if ($stream->canWrite()) {
                $stream->write('echo:' . $data, $fin);
            }
        });
    });
    $session->onDatagram(static function (string $data) use ($session): void {
        $session->sendDatagram('echo:' . $data);
    });
});

$tcp = new TcpServer('127.0.0.1:0', null, $loop);
$tcp->onConnection(static function (Connection $connection) use ($wt): void {
    // Без второго аргумента serve() ожидает raw HTTP/2 preface.
    $wt->serve($connection);
});
```

`Http2WebTransportServer` по умолчанию рекламирует полный набор WT SETTINGS (см.
`webTransportServerExtras()`); лимиты можно переопределить последним аргументом,
например `new Http2WebTransportServer($settings, extraSettings:
[WebTransportHttp2Settings::WT_INITIAL_MAX_DATA => 2_097_152])`.

Прямая интеграция с `HttpServer` (HTTP/1.1 продолжает обслуживаться, h2-соединения
уходят в WebTransport handler):

```php
use Renesans\Http\HttpServer;

$http = new HttpServer('127.0.0.1:0', null, $loop);
$http->onWebTransport(static function (Connection $connection, string $initialData) use ($wt): void {
    // $initialData — буфер после уже прочитанного HttpServer preface (может быть пустым).
    $wt->serve($connection, $initialData);
});
```

Клиентская сторона использует `Http2WebTransportAdapter` + `Http2Connection` с
`StreamByteTransport` (или `ServerConnectionByteTransport` в корутине):
`openSession($authority, $path, $headers, ...)` отправляет extended CONNECT, затем
`openBidirectionalStream()`/`openUnidirectionalStream()` открывают логические WT-потоки
через `WT_STREAM` capsules, а `sendDatagram()` отправляет `DATAGRAM` capsules (payload
≤1 MiB). Обе стороны должны рекламировать согласованные WT SETTINGS:
`webTransportClientExtras()` у клиента и `webTransportServerExtras()` у сервера.
`openSession()`/`acceptSession()` аргументы `initialMax*` только понижают send-лимиты
относительно peer SETTINGS. Заголовок `WebTransport-Init` и проверка `Origin` —
ответственность приложения.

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

Если `CertificateValidator` не передан, клиент по умолчанию использует системное хранилище CA
(`fromSystemStore()`) и требует `serverName`; для приватного trust store передайте валидатор
явно. Полное отключение проверки сертификата — только явный `insecure: true` (несовместим с
`certificateValidator`), предназначен для тестов/локальной отладки.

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
php vendor/bin/phpunit packages/quic/tests/WebTransportHttp2Draft16Test.php
php vendor/bin/phpunit packages/quic/tests/WebTransportHttp2Test.php
php vendor/bin/phpunit packages/quic/tests/WebTransportHttp2WireTest.php
php vendor/bin/phpunit packages/quic/tests/WebTransportHttp2HardeningTest.php
php vendor/bin/phpunit packages/quic/tests/WebTransportHttp2EventLoopTest.php
php vendor/bin/phpunit packages/quic/tests/WebTransportHttp2HttpServerTest.php
php vendor/bin/phpunit packages/quic/tests/WebTransportHttp2ReviewRegressionTest.php
```

Профильный прогон `packages/quic/tests packages/http2/tests` — 462 tests / 44064
assertions.

Покрыты граничные значения varint, векторы packet number из RFC 9000 Appendix A, точные
байтовые раскладки заголовков/фреймов, coalesced-датаграммы, ECN и ошибки усечения.
