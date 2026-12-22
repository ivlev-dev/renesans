# QUIC, HTTP/3 и WebTransport: статус и фундамент

Пакет: [`renesans/quic`](../../packages/quic/README.md), UDP-транспорт —
[`renesans/server`](../../packages/server/README.md).

Направление развития: собственный QUIC/HTTP-3 транспорт поверх UDP для будущего WebTransport.
Реализованы QUIC v1 connection поверх UDP, TLS 1.3 1-RTT handshake, минимальный HTTP/3 и WebTransport-h3 (draft-17); часть QUIC/HTTP/3-механизмов пока минимальна (см. ограничения ниже).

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
- `CertificateValidator` — проверка цепочки сертификатов из PEM/файла/системного trust store,
  сроков действия, CA Basic Constraints, SAN DNS/IP/wildcard и CN; включается явно вместе с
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
- `Http3Connection`, `Http3FrameParser`, `Http3Settings`, `QPack` — минимальный HTTP/3:
  control SETTINGS, request/response HEADERS/DATA, HTTP Datagrams.
- `WebTransportSession`/`WebTransportStream` — WebTransport over HTTP/3 draft-17:
  extended CONNECT `:protocol webtransport-h3`, WT_STREAM 0x41, uni stream type 0x54,
  потоки и HTTP Datagrams с Quarter Stream ID, WT_CLOSE_SESSION.

- `KeyUpdate` — TLS 1.3 post-handshake KeyUpdate и ротация application traffic secret
  (`QuicConnection::sendKeyUpdate()`, автоматический ответ на `request_update`).
- PSK и session tickets — `NewSessionTicket`, `ClientResumptionTicket`, `ServerTicketStore`,
  `PreSharedKey`; PSK-binder в ClientHello, возобновление handshake с пропуском серверных
  Certificate/CertificateVerify. 0-RTT: только `max_early_data` и вывод `earlyTrafficSecret`.
- `CertificateValidator` — RFC 5280-проверки: `pathLenConstraint`, `keyUsage`/`extendedKeyUsage`,
  allowlist `certificatePolicies`, DNS `nameConstraints`, CRL из переданного списка и OCSP
  BasicResponse от прямого издателя (`validate(..., $purpose, $ocspDer)`).
- Congestion/congestion control — `CongestionController` (NewReno-подобные slow start/
  congestion avoidance, `bytesInFlight` по 1-RTT ack-eliciting пакетам, реакция на PTO);
  `NEW_CONNECTION_ID`/`RETIRE_CONNECTION_ID` и ротация CID (`issueNewConnectionId()`,
  `rotatePeerConnectionId()`); `PATH_CHALLENGE`/`PATH_RESPONSE` (`initiatePathChallenge()`,
  `isPathValidated()`); маршрутизация `QuicServer` по destination CID и проверка нового
  пути при миграции peer-адреса.
- WebTransport — `Capsule`/`CapsuleCodec`, `WT_MAX_DATA`/`WT_MAX_STREAMS_BIDI`/`UNI` с
  ограничением отправки и `grantMaxData()`/`grantMaxStreams()`, `RESET_STREAM_AT`
  (фрейм 0x24, transport param 0x1d, `resetStream()`/`resetStreamAt()`), буферизация
  ранних потоков и датаграмм до регистрации сессии/CONNECT response.

## Что ещё НЕ реализовано

- TLS: фактический 0-RTT-обмен (early data пакетами/данными) не реализован; RFC 5280
  validation частичная — нет IP/email/URI/DirName name constraints, policy mapping/anyPolicy,
  делегированного OCSP-респондера, сетевой загрузки CRL/OCSP и delta CRL;
  `CertificateValidator` подключается явно (по умолчанию trust store не проверяется).
- QUIC: congestion window считается, но пока не ограничивает очередь отправки; нет pacing;
  coalesced защищённые датаграммы; только QUIC v1 и AES-128-GCM в connection; PTO
  упрощённый (без отдельного loss detection).
- HTTP/3: QPACK dynamic table/Huffman, push/GOAWAY/cancel, полный flow control; реализован
  минимальный набор для request/response и WebTransport.
- WebTransport: draft-ietf-webtrans-http3-17, не финальный RFC; `WT_DATA_BLOCKED`/
  `WT_STREAMS_BLOCKED_*` не отправляются/не обрабатываются; нет полного reset propagation
  и миграции WebTransport-сессии.

## Проверка и замеры

```bash
php vendor/bin/phpunit packages/quic/tests
php -d opcache.enable_cli=1 benchmarks/bin/run-micro.php quic
php -d opcache.enable_cli=1 benchmarks/bin/run-micro.php webtransport
php -d opcache.enable_cli=1 benchmarks/bin/run-micro.php quic-features
```
