# renesans/quic

Проводной кодек QUIC v1/v2 для Renesans: varint, packet number, заголовки пакетов и фреймы
(RFC 9000). Без внешних зависимостей; это фундамент будущего QUIC/HTTP-3/WebTransport
транспорта, а не полноценный QUIC-стек.

Пространство имён: `Renesans\Quic`.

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

- TLS 1.3 handshake (ClientHello/ServerHello, key schedule для Handshake/1-RTT ключей).
- UDP-транспорт: базовый `UdpSocket`/`UdpDatagram` добавлен в [`renesans/server`](../server/README.md),
  но связывание QUIC-соединения с датаграммами/таймерами ещё не реализовано.
- Потеря пакетов, congestion control, потоки, flow control и connection state machine.
- Coalesced-датаграммы с защищёнными пакетами и IPv6/ECN на QUIC-уровне.
- HTTP/3 (QFrames, QPACK) и WebTransport (extended CONNECT/HTTP Datagrams).

Планируемый порядок: (1) wire codec — готово; (2) packet protection/Retry integrity и UDP-сокет —
готово; (3) TLS 1.3 handshake; (4) recovery/streams/flow control; (5) HTTP/3;
(6) WebTransport поверх HTTP/3.

## Тесты

```bash
php vendor/bin/phpunit packages/quic/tests
```

Покрыты граничные значения varint, векторы packet number из RFC 9000 Appendix A, точные
байтовые раскладки заголовков/фреймов, coalesced-датаграммы, ECN и ошибки усечения.
