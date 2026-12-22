<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\ConnectionPreface;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameType;
use Renesans\Http2\Settings;
use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleCodec;
use Renesans\Quic\Http3\CapsuleDecoder;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\WebTransport\Http2\ByteTransport;
use Renesans\Quic\WebTransport\Http2\Http2Connection;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportSession;
use Renesans\Quic\WebTransport\Http2\WebTransportHttp2Settings;
use Renesans\Quic\WebTransport\Http2\WebTransportInit;
use Renesans\Quic\WebTransport\WebTransportCapsule;

final class WebTransportHttp2Draft16Test extends TestCase
{
    #[Test]
    public function draft16ConstantsAndCapsuleDecoderHandleCoalescedLargeCapsules(): void
    {
        self::assertSame(0x190B4D38, WebTransportCapsule::PADDING);
        self::assertSame(0x190B4D39, WebTransportCapsule::RESET_STREAM);
        self::assertSame(0x190B4D3A, WebTransportCapsule::STOP_SENDING);
        self::assertSame(0x190B4D3B, WebTransportCapsule::STREAM_FIN);
        self::assertSame(0x190B4D3C, WebTransportCapsule::STREAM);
        self::assertSame(0x190B4D3D, WebTransportCapsule::MAX_DATA);
        self::assertSame(0x190B4D3E, WebTransportCapsule::MAX_STREAM_DATA);
        self::assertSame(0x190B4D3F, WebTransportCapsule::MAX_STREAMS_BIDI);
        self::assertSame(0x190B4D40, WebTransportCapsule::MAX_STREAMS_UNI);
        self::assertSame(0x190B4D41, WebTransportCapsule::DATA_BLOCKED);
        self::assertSame(0x190B4D42, WebTransportCapsule::STREAM_DATA_BLOCKED);
        self::assertSame(0x190B4D43, WebTransportCapsule::STREAMS_BLOCKED_BIDI);
        self::assertSame(0x190B4D44, WebTransportCapsule::STREAMS_BLOCKED_UNI);
        self::assertSame(0x2B67, WebTransportHttp2Settings::WT_ENABLED);
        self::assertSame(0x08, WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL);
        self::assertSame(0x2B61, WebTransportHttp2Settings::WT_INITIAL_MAX_DATA);

        $decoder = new CapsuleDecoder();
        $payloads = [\str_repeat('a', 400000), \str_repeat('b', 400000), \str_repeat('c', 400000)];
        $stream = '';

        foreach ($payloads as $index => $payload) {
            $stream .= CapsuleCodec::encode(new Capsule(WebTransportCapsule::STREAM, $payload));
        }

        $detailed = $decoder->pushDetailed($stream);
        self::assertCount(3, $detailed);
        self::assertSame(0, $decoder->bufferedBytes());

        foreach ($detailed as $index => $entry) {
            self::assertSame(WebTransportCapsule::STREAM, $entry['capsule']->type);
            self::assertSame($payloads[$index], $entry['capsule']->value);
            self::assertSame(\strlen(CapsuleCodec::encode(new Capsule(WebTransportCapsule::STREAM, $payloads[$index]))), $entry['bytes']);
        }

        $split = CapsuleCodec::encode(new Capsule(WebTransportCapsule::MAX_DATA, '12345'));
        $first = $decoder->pushDetailed(\substr($split, 0, 2));
        self::assertSame([], $first);
        self::assertGreaterThan(0, $decoder->bufferedBytes());
        $second = $decoder->pushDetailed(\substr($split, 2));
        self::assertCount(1, $second);
        self::assertSame('12345', $second[0]['capsule']->value);
        self::assertSame(\strlen($split), $second[0]['bytes']);

        try {
            $decoder->pushDetailed(
                VarIntTestHelper::encode(WebTransportCapsule::MAX_DATA) . VarIntTestHelper::encode(CapsuleCodec::MAX_CAPSULE_SIZE + 1),
            );
            self::fail('Oversized capsule must be rejected');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function parsesAndEncodesWebTransportInitDictionary(): void
    {
        self::assertSame(['u' => 100, 'bl' => 200, 'br' => 300], WebTransportInit::parse('u=100, bl=200, br=300'));
        self::assertSame(['u' => 42], WebTransportInit::parse('u=42;foo="bar", unknown=token;x=?1, other=:AQID:'));
        self::assertSame([], WebTransportInit::parse(''));
        self::assertSame(
            ['u' => 7],
            WebTransportInit::fromHeaders([
                ['webtransport-init', 'unknown=1'],
                ['WebTransport-Init', 'u=7'],
            ]),
        );
        self::assertSame('u=1, bl=2, br=3', WebTransportInit::encode(['br' => 3, 'u' => 1, 'bl' => 2]));

        foreach (['u', 'u=abc', 'u=-1', 'u="1"', 'u=1.5', 'bl=1, br', 'bl=1,', 'bl=1 br=2', 'U=1'] as $invalid) {
            try {
                WebTransportInit::parse($invalid);
                self::fail('Invalid WebTransport-Init must be rejected: ' . $invalid);
            } catch (Http3Exception) {
                $this->addToAssertionCount(1);
            }
        }

        $valid = Http2WebTransportSession::connectHeaders('example.test', '/wt', [
            'webtransport-init' => 'u=10, bl=20, br=30, unknown=ignored',
        ]);
        Http2WebTransportSession::validateConnectHeaders($valid);

        $invalidHeaders = Http2WebTransportSession::connectHeaders('example.test', '/wt', [
            'webtransport-init' => 'u=not-an-int',
        ]);
        self::assertFalse(Http2WebTransportSession::isWebTransportConnect($invalidHeaders));
    }

    #[Test]
    public function tracksRawSettingsPartialUpdatesAndAcknowledgements(): void
    {
        $transport = new DraftByteTransport();
        $connection = new Http2Connection(
            $transport,
            true,
            new Settings(maxConcurrentStreams: 16),
            extraSettings: [
                WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL => 1,
                WebTransportHttp2Settings::WT_ENABLED => 1,
                WebTransportHttp2Settings::WT_INITIAL_MAX_DATA => 1000,
                WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI => 5,
            ],
        );

        self::assertSame(1, $connection->localSetting(WebTransportHttp2Settings::WT_ENABLED));
        self::assertSame(1000, $connection->localSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_DATA));
        self::assertSame(0, $connection->ackedLocalSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_DATA));

        $initialSettings = $this->findFrame($transport->outbound, FrameType::SETTINGS);
        self::assertNotNull($initialSettings);
        $entries = $this->settingsEntries($initialSettings);
        self::assertSame(1, $entries[WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL] ?? null);
        self::assertSame(1, $entries[WebTransportHttp2Settings::WT_ENABLED] ?? null);
        self::assertSame(1000, $entries[WebTransportHttp2Settings::WT_INITIAL_MAX_DATA] ?? null);
        self::assertSame(5, $entries[WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI] ?? null);
        self::assertSame(16, $entries[Settings::MAX_CONCURRENT_STREAMS] ?? null);

        $transport->outbound = '';
        $transport->inbound .= ConnectionPreface::BYTES
            . FrameCodec::encode((new Settings())->toFrame())
            . FrameCodec::encode(Frame::settings('', true));
        $connection->pump();
        self::assertSame(1000, $connection->ackedLocalSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_DATA));
        self::assertSame(5, $connection->ackedLocalSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI));
        $transport->outbound = '';

        $connection->updateLocalSettings([WebTransportHttp2Settings::WT_INITIAL_MAX_DATA => 2000]);
        self::assertSame(2000, $connection->localSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_DATA));
        self::assertSame(1000, $connection->ackedLocalSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_DATA));
        $update = $this->findFrame($transport->outbound, FrameType::SETTINGS);
        self::assertNotNull($update);
        self::assertSame([WebTransportHttp2Settings::WT_INITIAL_MAX_DATA => 2000], $this->settingsEntries($update));

        $connection->updateLocalSettings([WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_UNI => 9]);
        $transport->inbound .= FrameCodec::encode(Frame::settings('', true));
        $connection->pump();
        self::assertSame(2000, $connection->ackedLocalSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_DATA));
        self::assertSame(0, $connection->ackedLocalSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_UNI));

        $transport->inbound .= FrameCodec::encode(Frame::settings('', true));
        $connection->pump();
        self::assertSame(9, $connection->ackedLocalSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_UNI));
        self::assertSame(5, $connection->ackedLocalSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI));

        $transport->inbound .= FrameCodec::encode(Frame::settings(
            \pack('nN', WebTransportHttp2Settings::WT_INITIAL_MAX_DATA, 500)
            . \pack('nN', Settings::MAX_CONCURRENT_STREAMS, 32),
        ));
        $connection->pump();
        self::assertSame(500, $connection->peerSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_DATA));
        self::assertSame(0, $connection->peerSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI));
        self::assertSame(32, $connection->peerSettings()->maxConcurrentStreams);

        $transport->inbound .= FrameCodec::encode(Frame::settings(
            \pack('nN', WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI, 777),
        ));
        $connection->pump();
        self::assertSame(500, $connection->peerSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_DATA));
        self::assertSame(777, $connection->peerSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI));
        self::assertFalse($connection->isFailed());

        $invalidTransport = new DraftByteTransport();
        $client = new Http2Connection($invalidTransport, false);
        $invalidTransport->outbound = '';
        $invalidTransport->inbound .= FrameCodec::encode(Frame::settings(
            \pack('nN', WebTransportHttp2Settings::WT_ENABLED, 2),
        ));
        $client->pump();
        self::assertTrue($client->isFailed());
        self::assertSame(ErrorCode::PROTOCOL_ERROR, $client->failureCode());

        try {
            new Http2Connection(new DraftByteTransport(), true, extraSettings: [
                WebTransportHttp2Settings::WT_ENABLED => 2,
            ]);
            self::fail('Local WT_ENABLED value above 1 must be rejected');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @return array<int, int>
     */
    private function settingsEntries(Frame $frame): array
    {
        $entries = [];
        $length = \strlen($frame->payload);

        for ($offset = 0; $offset < $length; $offset += 6) {
            $entry = \unpack('nid/Nvalue', $frame->payload, $offset);
            self::assertIsArray($entry);
            $entries[$entry['id']] = $entry['value'];
        }

        return $entries;
    }

    private function findFrame(string $bytes, FrameType $type): ?Frame
    {
        $offset = 0;
        $total = \strlen($bytes);

        while ($offset + FrameCodec::HEADER_SIZE <= $total) {
            $length = (\ord($bytes[$offset]) << 16)
                | (\ord($bytes[$offset + 1]) << 8)
                | \ord($bytes[$offset + 2]);

            if ($offset + FrameCodec::HEADER_SIZE + $length > $total) {
                return null;
            }

            $frame = FrameCodec::decode(\substr($bytes, $offset, FrameCodec::HEADER_SIZE + $length));

            if ($frame->type === $type->value) {
                return $frame;
            }

            $offset += FrameCodec::HEADER_SIZE + $length;
        }

        return null;
    }
}

final class DraftByteTransport implements ByteTransport
{
    public string $inbound = '';

    public string $outbound = '';

    public bool $eof = false;

    public bool $closed = false;

    public function read(): string
    {
        if ($this->closed || $this->eof) {
            return '';
        }

        $chunk = $this->inbound;
        $this->inbound = '';

        return $chunk;
    }

    public function write(string $data): int
    {
        if ($this->closed || $this->eof) {
            return 0;
        }

        $this->outbound .= $data;

        return \strlen($data);
    }

    public function isEof(): bool
    {
        return $this->eof;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function close(): void
    {
        $this->closed = true;
    }
}

final class VarIntTestHelper
{
    public static function encode(int $value): string
    {
        return \Renesans\Quic\VarInt::encode($value);
    }
}
