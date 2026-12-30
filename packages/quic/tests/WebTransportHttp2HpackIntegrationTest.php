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
use Renesans\Http2\GoAway;
use Renesans\Http2\Hpack\HpackEncoder;
use Renesans\Http2\Settings;
use Renesans\Quic\WebTransport\Http2\ByteTransport;
use Renesans\Quic\WebTransport\Http2\Http2Connection;

final class WebTransportHttp2HpackIntegrationTest extends TestCase
{
    #[Test]
    public function headerCountLimitMapsToEnhanceYourCalmBeforeListenerDelivery(): void
    {
        $transport = new HpackTestByteTransport();
        $connection = new Http2Connection($transport, true, null, 262144, 4, 64);
        $this->handshake($connection, $transport);
        $transport->outbound = '';
        $headersSeen = 0;
        $connection->onHeaders(static function () use (&$headersSeen): void {
            $headersSeen++;
        });
        $transport->inbound .= FrameCodec::encode(Frame::headers(
            1,
            \str_repeat("\x82", 5),
            Flags::END_HEADERS | Flags::END_STREAM,
        ));
        $connection->pump();
        self::assertTrue($connection->isFailed());
        self::assertSame(ErrorCode::ENHANCE_YOUR_CALM, $connection->failureCode());
        self::assertSame('Header list exceeds maximum header count', $connection->failureMessage());
        self::assertSame(0, $headersSeen);
    }

    #[Test]
    public function headerSizeLimitMapsToEnhanceYourCalm(): void
    {
        $transport = new HpackTestByteTransport();
        $connection = new Http2Connection($transport, true, null, 128, 64, 64);
        $this->handshake($connection, $transport);
        $transport->outbound = '';
        $transport->inbound .= FrameCodec::encode(Frame::headers(
            1,
            "\x82\x87\x84\x88",
            Flags::END_HEADERS | Flags::END_STREAM,
        ));
        $connection->pump();
        self::assertTrue($connection->isFailed());
        self::assertSame(ErrorCode::ENHANCE_YOUR_CALM, $connection->failureCode());
        self::assertSame('Header list exceeds maximum size', $connection->failureMessage());
    }

    #[Test]
    public function malformedHpackMapsToCompressionError(): void
    {
        $transport = new HpackTestByteTransport();
        $connection = new Http2Connection($transport, true);
        $this->handshake($connection, $transport);
        $transport->outbound = '';
        $encoder = new HpackEncoder();
        $valid = $encoder->encode([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', '/'],
        ]);
        $transport->inbound .= FrameCodec::encode(Frame::headers(
            1,
            $valid . "\x40",
            Flags::END_HEADERS | Flags::END_STREAM,
        ));
        $connection->pump();
        self::assertTrue($connection->isFailed());
        self::assertSame(ErrorCode::COMPRESSION_ERROR, $connection->failureCode());
        $goAway = $this->findFrame($transport->outbound, FrameType::GOAWAY);
        self::assertNotNull($goAway);
        self::assertSame(ErrorCode::COMPRESSION_ERROR->value, GoAway::decode($goAway)['errorCode']);
    }

    private function handshake(Http2Connection $connection, HpackTestByteTransport $transport): void
    {
        $transport->inbound = ConnectionPreface::BYTES . FrameCodec::encode((new Settings())->toFrame());
        $connection->pump();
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

            $frame = FrameCodec::decode(
                \substr($bytes, $offset, FrameCodec::HEADER_SIZE + $length),
            );

            if ($frame->type === $type->value) {
                return $frame;
            }

            $offset += FrameCodec::HEADER_SIZE + $length;
        }

        return null;
    }
}

final class HpackTestByteTransport implements ByteTransport
{
    public string $inbound = '';

    public string $outbound = '';

    private bool $closed = false;

    public function read(): string
    {
        $chunk = $this->inbound;
        $this->inbound = '';

        return $chunk;
    }

    public function write(string $data): int
    {
        $this->outbound .= $data;

        return \strlen($data);
    }

    public function isEof(): bool
    {
        return false;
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
