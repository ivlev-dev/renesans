# QUIC, HTTP/3 и WebTransport: статус и фундамент

Пакет: [`renesans/quic`](../../packages/quic/README.md), UDP-транспорт —
[`renesans/server`](../../packages/server/README.md).

Направление развития: собственный QUIC/HTTP-3 транспорт поверх UDP для будущего WebTransport.
Пока реализован фундамент; полноценный QUIC-стек и HTTP/3 ещё не заявлены как готовые.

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
  OpenSSL (ECDSA P-256/P-384, Ed25519).
- `UdpSocket`/`UdpDatagram` в `renesans/server` — неблокирующий UDP-сокет с watcher'ом
  `EventLoop`.

## Что ещё НЕ реализовано

- Валидация цепочки сертификатов/trust store/имени хоста, клиентская аутентификация, RSA-PSS,
  KeyUpdate, PSK/0-RTT/session tickets.
- Связывание QUIC-соединения с UDP-датаграммами: CRYPTO-фреймы, packet number spaces и ключи
  по `EncryptionLevel`, Connection ID routing, таймеры, Retry и version negotiation на сервере.
- Loss detection/recovery, congestion control, потоки, flow control и connection state machine.
- HTTP/3 (control/QPACK/request streams) и WebTransport (extended CONNECT/HTTP Datagrams).
- Coalesced-датаграммы с защищёнными пакетами и шифры кроме AES-128-GCM.

## Проверка

```bash
php vendor/bin/phpunit packages/quic/tests
php -d opcache.enable_cli=1 benchmarks/bin/run-micro.php quic
```
