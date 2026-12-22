# renesans/quic

QUIC v1, TLS 1.3, HTTP/3 и WebTransport over HTTP/3 для Renesans: проводной кодек, packet/header
protection AES-128-GCM, Retry integrity, X25519/TLS handshake, QUIC connection поверх UDP,
минимальный HTTP/3 и WebTransport-h3 (draft-17). X25519 считается через libsodium при наличии
`ext-sodium` (иначе OpenSSL fallback), публичный ключ сертификата кэшируется в
`CertificateVerifier` (LRU на 64 DER-сертификата).

Пространство имён: `Renesans\Quic`.

Требования: PHP 8.6, `ext-openssl` (AES-128-GCM/AES-ECB header protection и X25519 fallback),
пакет `renesans/server` (UDP-транспорт). `ext-sodium` опционален и ускоряет X25519; при его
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
- `X25519`/`X25519KeyPair` — генерация/импорт X25519-ключей и ECDHE shared secret через OpenSSL.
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
  `CertificateVerify` через OpenSSL: ECDSA P-256 (SHA-256), ECDSA P-384 (SHA-384), Ed25519.
- `X509` — преобразования PEM/DER сертификатов (без цепочки доверия).
- `TransportParameters` — кодирование/декодирование QUIC transport parameters (RFC 9000 §18),
  включая `initial_source_connection_id`, `original_destination_connection_id`,
  `max_datagram_frame_size` (RFC 9221).
- `QuicConnection` — состояние QUIC v1 соединения: Initial/Handshake/1-RTT spaces, защита
  пакетов, CRYPTO-фрагментация и reassembly, ACK, Version Negotiation, STREAM reassembly,
  закрытие соединения, callback-события и QUIC DATAGRAM (`sendDatagram`/`onDatagram`).
- `QuicServer`/`QuicClient` — UDP-обёртки над `renesans/server::UdpSocket` и `QuicConnection`:
  сервер маршрутизирует соединения по peer-адресу, клиент устанавливает QUIC-соединение.
- `Http3Frame`/`Http3FrameCodec`/`Http3FrameParser`, `Http3Settings`, `Http3Setting`,
  `Http3Connection` — минимальный HTTP/3: control stream SETTINGS, request/response HEADERS/DATA
  на client-initiated bidi streams, HTTP/3 Datagrams (Quarter Stream ID).
- `QPack` — минимальный QPACK: literal field lines без динамической таблицы и Huffman,
  декодирование static indexed/name-reference записей и статическая таблица основных полей.
- `WebTransportSession`/`WebTransportStream` — WebTransport over HTTP/3 по
  draft-ietf-webtrans-http3-17: расширенный CONNECT (`:protocol webtransport-h3`), сигнал
  `WT_STREAM` 0x41, unidirectional тип 0x54, двунаправленные/однонаправленные потоки,
  HTTP Datagrams с Quarter Stream ID, `WT_CLOSE_SESSION` при закрытии.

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

- Валидация цепочки сертификатов/trust store/имени хоста, клиентская аутентификация,
  RSA-PSS подписи, PSK/0-RTT/session tickets и KeyUpdate. Проверяется только
  `CertificateVerify` листового сертификата.
- QUIC: loss detection/retransmission по таймерам, congestion control, PTO, анти-амплификация,
  connection migration, ротация CID, Retry-state server (есть только `RetryIntegrity`),
  MAX_DATA/MAX_STREAM_DATA/MAX_STREAMS flow control, coalesced защищённые датаграммы, только
  QUIC v1 в `QuicConnection` (кодек заголовков умеет v2), только AES-128-GCM.
- HTTP/3: QPACK dynamic table/Huffman, push/GOAWAY/cancel semantics, полный HTTP/3
  flow control/backpressure, приоритизация; реализован минимальный request/response и
  control SETTINGS.
- WebTransport: спецификация draft-ietf-webtrans-http3-17 (не финальный RFC);
  не реализованы WT_MAX_DATA/WT_MAX_STREAMS/WT_DATA_BLOCKED flow-control capsules,
  `RESET_STREAM_AT` и reset propagation, connection migration, буферизация ранних
  потоков/датаграмм до CONNECT response.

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

## Бенчмарки

```bash
php -d opcache.enable_cli=1 benchmarks/bin/run-micro.php webtransport
```

Кейсы: `quic:connection_handshake`, `http3:request_response`,
`webtransport:session_establish`, `webtransport:stream_roundtrip`,
`webtransport:datagram_roundtrip`.

## Тесты

```bash
php vendor/bin/phpunit packages/quic/tests
```

Покрыты граничные значения varint, векторы packet number из RFC 9000 Appendix A, точные
байтовые раскладки заголовков/фреймов, coalesced-датаграммы, ECN и ошибки усечения.
