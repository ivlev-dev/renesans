<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebSocket\Exception\MessageTooBigException;
use Renesans\WebSocket\Exception\ProtocolException;
use Renesans\WebSocket\Internal\Frame;
use Renesans\WebSocket\Internal\FrameCodec;
use Renesans\WebSocket\Internal\FrameParser;
use Renesans\WebSocket\Opcode;

final class FrameCodecTest extends TestCase
{
    /**
     * @return iterable<string, array{int}>
     */
    public static function payloadLengthProvider(): iterable
    {
        foreach ([0, 1, 125, 126, 127, 65535, 65536, 1_048_576] as $size) {
            yield 'size ' . $size => [$size];
        }
    }

    #[Test]
    #[DataProvider('payloadLengthProvider')]
    public function encodeDecodeRoundTripForAllPayloadLengths(int $size): void
    {
        $payload = self::payload($size);

        foreach ([false, true] as $masked) {
            $encoded = FrameCodec::encode(Opcode::Binary, $payload, true, $masked);
            $parser = new FrameParser($masked);
            $frames = $parser->push($encoded);

            $this->assertCount(1, $frames);
            $this->assertSame(Opcode::Binary, $frames[0]->opcode);
            $this->assertTrue($frames[0]->fin);
            $this->assertSame($payload, $frames[0]->payload);
            $this->assertSame(0, $parser->getBufferedLength());
        }
    }

    #[Test]
    public function lengthHeaderUsesMinimalEncoding(): void
    {
        $this->assertSame("\x81\x00", FrameCodec::encode(Opcode::Text, ''));
        $this->assertSame("\x81\x7D", \substr(FrameCodec::encode(Opcode::Text, \str_repeat('a', 125)), 0, 2));
        $this->assertSame("\x81\x7E\x00\x7E", \substr(FrameCodec::encode(Opcode::Text, \str_repeat('a', 126)), 0, 4));
        $this->assertSame(
            "\x81\x7F" . \pack('NN', 0, 65536),
            \substr(FrameCodec::encode(Opcode::Text, \str_repeat('a', 65536)), 0, 10),
        );

        $maskedHeader = FrameCodec::encode(Opcode::Binary, 'abc', true, true, "\x01\x02\x03\x04");
        $this->assertSame(0x82, \ord($maskedHeader[0]));
        $this->assertSame(0x83, \ord($maskedHeader[1]));
        $this->assertSame("\x01\x02\x03\x04", \substr($maskedHeader, 2, 4));
        $this->assertSame('abc', FrameCodec::xorPayload(\substr($maskedHeader, 6), "\x01\x02\x03\x04"));
    }

    #[Test]
    public function encodeWithMaskGeneratesKeyAndMasksPayload(): void
    {
        $first = FrameCodec::encode(Opcode::Text, 'hello world', true, true);
        $second = FrameCodec::encode(Opcode::Text, 'hello world', true, true);

        $this->assertSame(0x81, \ord($first[0]));
        $this->assertSame(0x8B, \ord($first[1]));
        $this->assertNotSame(\substr($first, 2, 4), \substr($second, 2, 4));
        $this->assertSame('hello world', (new FrameParser(true))->push($first)[0]->payload);
        $this->assertSame('hello world', (new FrameParser(true))->push($second)[0]->payload);
    }

    #[Test]
    public function encodeRejectsInvalidArguments(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        FrameCodec::encode(Opcode::Ping, \str_repeat('a', 126));
    }

    #[Test]
    public function encodeRejectsFragmentedControlFrame(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        FrameCodec::encode(Opcode::Close, '', false);
    }

    #[Test]
    public function encodeRejectsUnknownOpcodeAndBadMaskKey(): void
    {
        try {
            FrameCodec::encode(3, '');
            $this->fail('Expected invalid opcode exception');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            FrameCodec::encode(Opcode::Text, 'x', true, true, 'abc');
            $this->fail('Expected invalid mask key exception');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function controlFramesRoundTrip(): void
    {
        foreach ([Opcode::Ping, Opcode::Pong, Opcode::Close] as $opcode) {
            foreach (['', 'x', \str_repeat('z', 125)] as $payload) {
                $encoded = FrameCodec::encode($opcode, $payload, true, true);
                $frames = (new FrameParser(true))->push($encoded);
                $this->assertCount(1, $frames);
                $this->assertSame($opcode, $frames[0]->opcode);
                $this->assertSame($payload, $frames[0]->payload);
            }
        }
    }

    #[Test]
    public function parserHandlesMultipleFramesInOneChunk(): void
    {
        $parser = new FrameParser(false);
        $chunk = FrameCodec::encode(Opcode::Text, 'one')
            . FrameCodec::encode(Opcode::Ping, 'p')
            . FrameCodec::encode(Opcode::Text, 'two', false)
            . FrameCodec::encode(Opcode::Continuation, 'three', true);

        $frames = $parser->push($chunk);

        $this->assertCount(4, $frames);
        $this->assertSame(['one', 'p', 'two', 'three'], \array_map(static fn (Frame $f): string => $f->payload, $frames));
        $this->assertSame(Opcode::Ping, $frames[1]->opcode);
        $this->assertFalse($frames[2]->fin);
        $this->assertTrue($frames[3]->fin);
        $this->assertSame(Opcode::Continuation, $frames[3]->opcode);
    }

    #[Test]
    public function parserHandlesByteByByteAndArbitraryChunks(): void
    {
        $binaryPayload = \random_bytes(300);
        $expensive = FrameCodec::encode(Opcode::Binary, $binaryPayload, true, true);
        $message = FrameCodec::encode(Opcode::Text, 'hello', true, true) . $expensive . FrameCodec::encode(Opcode::Ping, 'p', true, true);
        $parser = new FrameParser(true);
        $frames = [];

        for ($i = 0; $i < \strlen($message); $i++) {
            foreach ($parser->push($message[$i]) as $frame) {
                $frames[] = $frame;
            }
        }

        $this->assertCount(3, $frames);
        $this->assertSame('hello', $frames[0]->payload);
        $this->assertSame(Opcode::Binary, $frames[1]->opcode);
        $this->assertSame($binaryPayload, $frames[1]->payload);
        $this->assertSame(Opcode::Ping, $frames[2]->opcode);
        $this->assertSame('p', $frames[2]->payload);

        $parser = new FrameParser(true);
        $frames = [];
        $chunks = [1, 2, 3, 5, 8, 13, 700, 3, 1];
        $payload = \str_repeat('Q', 300);
        $wire = FrameCodec::encode(Opcode::Text, 'first', true, true)
            . FrameCodec::encode(Opcode::Binary, $payload, true, true)
            . FrameCodec::encode(Opcode::Pong, 'last', true, true);
        $offset = 0;
        $index = 0;

        while ($offset < \strlen($wire)) {
            $take = $chunks[$index % \count($chunks)];
            $index++;
            $slice = \substr($wire, $offset, $take);
            $offset += \strlen($slice);

            foreach ($parser->push($slice) as $frame) {
                $frames[] = $frame;
            }
        }

        $this->assertCount(3, $frames);
        $this->assertSame('first', $frames[0]->payload);
        $this->assertSame($payload, $frames[1]->payload);
        $this->assertSame('last', $frames[2]->payload);
    }

    #[Test]
    public function parserRejectsReservedBits(): void
    {
        $encoded = FrameCodec::encode(Opcode::Text, 'x');
        $encoded[0] = \chr(\ord($encoded[0]) | 0x40);
        $error = $this->captureProtocolError(static fn () => (new FrameParser(false))->push($encoded));
        $this->assertSame(1002, $error->getCloseCode());
    }

    #[Test]
    public function parserRejectsUnknownOpcode(): void
    {
        $error = $this->captureProtocolError(static fn () => (new FrameParser(false))->push("\x83\x00"));
        $this->assertSame(1002, $error->getCloseCode());
    }

    #[Test]
    public function parserRejectsOversizedControlFrame(): void
    {
        $frame = "\x89\x7E" . \pack('n', 126) . \str_repeat('a', 126);
        $error = $this->captureProtocolError(static fn () => (new FrameParser(false))->push($frame));
        $this->assertSame(1002, $error->getCloseCode());
    }

    #[Test]
    public function parserRejectsFragmentedControlFrame(): void
    {
        $error = $this->captureProtocolError(static fn () => (new FrameParser(false))->push("\x09\x00"));
        $this->assertSame(1002, $error->getCloseCode());
    }

    #[Test]
    public function parserRejects64BitLengthWithMsbSet(): void
    {
        $frame = "\x82\x7F" . \pack('NN', 0x80000000, 0);
        $error = $this->captureProtocolError(static fn () => (new FrameParser(false))->push($frame));
        $this->assertSame(1002, $error->getCloseCode());
    }

    #[Test]
    public function parserRejectsNonMinimalLengthEncoding(): void
    {
        $frame16 = "\x81\x7E" . \pack('n', 10) . \str_repeat('a', 10);
        $error = $this->captureProtocolError(static fn () => (new FrameParser(false))->push($frame16));
        $this->assertSame(1002, $error->getCloseCode());

        $frame64 = "\x81\x7F" . \pack('NN', 0, 10) . \str_repeat('a', 10);
        $error = $this->captureProtocolError(static fn () => (new FrameParser(false))->push($frame64));
        $this->assertSame(1002, $error->getCloseCode());
    }

    #[Test]
    public function parserEnforcesMaskingAccordingToRole(): void
    {
        $masked = FrameCodec::encode(Opcode::Text, 'x', true, true);
        $unmasked = FrameCodec::encode(Opcode::Text, 'x', true, false);

        $error = $this->captureProtocolError(static fn () => (new FrameParser(false))->push($masked));
        $this->assertSame(1002, $error->getCloseCode());

        $error = $this->captureProtocolError(static fn () => (new FrameParser(true))->push($unmasked));
        $this->assertSame(1002, $error->getCloseCode());
    }

    #[Test]
    public function parserRejectsOversizedFrame(): void
    {
        $parser = new FrameParser(false, 10);

        try {
            $parser->push(FrameCodec::encode(Opcode::Binary, \str_repeat('a', 11)));
            $this->fail('Expected MessageTooBigException');
        } catch (MessageTooBigException $error) {
            $this->assertSame(1009, $error->getCloseCode());
            $this->assertInstanceOf(ProtocolException::class, $error);
        }
    }

    #[Test]
    public function parserWaitsForCompleteHeaderAndPayload(): void
    {
        $parser = new FrameParser(true);
        $wire = FrameCodec::encode(Opcode::Text, \str_repeat('a', 130), true, true);
        $this->assertSame([], $parser->push(\substr($wire, 0, 1)));
        $this->assertSame([], $parser->push(\substr($wire, 1, 3)));
        $frames = $parser->push(\substr($wire, 4));
        $this->assertCount(1, $frames);
        $this->assertSame(\str_repeat('a', 130), $frames[0]->payload);
    }

    #[Test]
    public function xorPayloadHandlesAllRemainderLengths(): void
    {
        $key = "\x10\x20\x30\x40";

        for ($length = 0; $length <= 12; $length++) {
            $payload = \substr(\str_repeat("\x01\x02\x03\x04\x05\x06\x07\x08", 2), 0, $length);
            $expected = '';

            for ($i = 0; $i < $length; $i++) {
                $expected .= \chr(\ord($payload[$i]) ^ \ord($key[$i & 3]));
            }

            $this->assertSame($expected, FrameCodec::xorPayload($payload, $key));
        }
    }

    #[Test]
    public function parserHandlesMaskedEmptyAndMultipleMaskedFramesInOneChunk(): void
    {
        $wire = FrameCodec::encode(Opcode::Text, '', true, true, "\x01\x02\x03\x04")
            . FrameCodec::encode(Opcode::Binary, 'abc', true, true, "\x05\x06\x07\x08")
            . FrameCodec::encode(Opcode::Text, 'def', false, true, "\x09\x0A\x0B\x0C");

        $parser = new FrameParser(true);
        $frames = $parser->push($wire);

        $this->assertCount(3, $frames);
        $this->assertSame(Opcode::Text, $frames[0]->opcode);
        $this->assertSame('', $frames[0]->payload);
        $this->assertSame(Opcode::Binary, $frames[1]->opcode);
        $this->assertSame('abc', $frames[1]->payload);
        $this->assertSame(Opcode::Text, $frames[2]->opcode);
        $this->assertSame('def', $frames[2]->payload);
        $this->assertFalse($frames[2]->fin);
        $this->assertSame(0, $parser->getBufferedLength());
    }

    private static function payload(int $size): string
    {
        if ($size === 0) {
            return '';
        }

        return \substr(\str_repeat("\xA5\x5A\x00\xFF", \intdiv($size + 3, 4)), 0, $size);
    }

    private function captureProtocolError(callable $callback): ProtocolException
    {
        try {
            $callback();
        } catch (ProtocolException $error) {
            return $error;
        }

        $this->fail('Expected ProtocolException');
    }
}
