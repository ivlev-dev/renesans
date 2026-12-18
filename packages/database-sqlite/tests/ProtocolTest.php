<?php

declare(strict_types=1);

namespace Renesans\Database\Sqlite\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\Sqlite\Internal\Protocol;
use Renesans\Database\Sqlite\Internal\ProtocolException;

final class ProtocolTest extends TestCase
{
    #[Test]
    public function encodeAndDecodeRoundTrip(): void
    {
        $message = [
            'id' => 7,
            'op' => 'query',
            'sql' => 'SELECT * FROM users WHERE name = ?',
            'params' => ['Иван', 42, 3.5, null, true],
        ];
        $frame = Protocol::encode($message);
        $length = \unpack('N', \substr($frame, 0, 4));

        $this->assertIsArray($length);
        $this->assertSame(\strlen($frame) - 4, $length[1]);
        $this->assertSame($message, Protocol::decode($frame));
    }

    #[Test]
    public function tryParseReturnsNullForIncompleteHeaderOrPayload(): void
    {
        $frame = Protocol::encode(['id' => 1, 'ok' => true]);

        $this->assertNull(Protocol::tryParse(''));
        $this->assertNull(Protocol::tryParse(\substr($frame, 0, 3)));
        $this->assertNull(Protocol::tryParse(\substr($frame, 0, 4)));
        $this->assertNull(Protocol::tryParse(\substr($frame, 0, -1)));
    }

    #[Test]
    public function tryParseSplitsConcatenatedFrames(): void
    {
        $first = Protocol::encode(['id' => 1, 'ok' => true]);
        $second = Protocol::encode(['id' => 2, 'ok' => true, 'rows' => [['a' => 1]]]);

        $parsed = Protocol::tryParse($first . $second);
        $this->assertNotNull($parsed);
        $this->assertSame(['id' => 1, 'ok' => true], $parsed['message']);

        $next = Protocol::tryParse($parsed['remainder']);
        $this->assertNotNull($next);
        $this->assertSame(['id' => 2, 'ok' => true, 'rows' => [['a' => 1]]], $next['message']);
        $this->assertSame('', $next['remainder']);
    }

    #[Test]
    public function decodeRejectsTruncatedFrame(): void
    {
        $this->expectException(ProtocolException::class);
        Protocol::decode('short');
    }

    #[Test]
    public function decodeRejectsLengthMismatch(): void
    {
        $frame = Protocol::encode(['id' => 1]);

        $this->expectException(ProtocolException::class);
        Protocol::decode(\substr($frame, 0, -1));
    }

    #[Test]
    public function decodeRejectsInvalidPayload(): void
    {
        $payload = 'not-serialized';
        $frame = \pack('N', \strlen($payload)) . $payload;

        $this->expectException(ProtocolException::class);
        Protocol::decode($frame);
    }

    #[Test]
    public function decodeRejectsZeroLengthAndOversizedFrames(): void
    {
        try {
            Protocol::decode(\pack('N', 0));
            $this->fail('Expected ProtocolException');
        } catch (ProtocolException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(ProtocolException::class);
        Protocol::decode(\pack('N', Protocol::MAX_FRAME_SIZE + 1));
    }

    #[Test]
    public function tryParseRejectsInvalidHeaderLengthEvenWhenPayloadIncomplete(): void
    {
        $this->expectException(ProtocolException::class);
        Protocol::tryParse(\pack('N', 0));
    }

    #[Test]
    public function decodeDisallowsObjects(): void
    {
        $payload = \serialize(new \stdClass());
        $frame = \pack('N', \strlen($payload)) . $payload;

        $this->expectException(ProtocolException::class);
        Protocol::decode($frame);
    }
}
