<?php

declare(strict_types=1);

namespace Renesans\Redis\Tests;

require_once __DIR__ . '/RedisTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Redis\Internal\IncompleteFrameException;
use Renesans\Redis\Internal\ProtocolException;
use Renesans\Redis\Internal\RespDecoder;
use Renesans\Redis\Internal\RespEncoder;
use Renesans\Redis\Internal\RespError;
use Renesans\Redis\Internal\RespPush;
use Renesans\Redis\Internal\ResponseTooLargeException;

final class RespCodecTest extends RedisTestCase
{
    protected bool $requiresRedis = false;

    #[Test]
    public function decodesSimpleTypes(): void
    {
        self::assertSame('OK', RespDecoder::decode("+OK\r\n"));
        self::assertSame(42, RespDecoder::decode(":42\r\n"));
        self::assertSame(-5, RespDecoder::decode(":-5\r\n"));
        self::assertNull(RespDecoder::decode("_\r\n"));
        self::assertTrue(RespDecoder::decode("#t\r\n"));
        self::assertFalse(RespDecoder::decode("#f\r\n"));
        self::assertSame(1.5, RespDecoder::decode(",1.5\r\n"));
        self::assertSame(INF, RespDecoder::decode(",inf\r\n"));
        self::assertSame(-INF, RespDecoder::decode(",-inf\r\n"));
        self::assertNan(RespDecoder::decode(",nan\r\n"));
        self::assertSame('123456789012345678901234567890', RespDecoder::decode("(123456789012345678901234567890\r\n"));
    }

    #[Test]
    public function decodesIntegerBoundariesAndRejectsMalformedIntegers(): void
    {
        self::assertSame(0, RespDecoder::decode(":0\r\n"));
        self::assertSame(42, RespDecoder::decode(":00042\r\n"));
        self::assertSame(-1, RespDecoder::decode(":-1\r\n"));
        self::assertSame(PHP_INT_MAX, RespDecoder::decode(':' . PHP_INT_MAX . "\r\n"));
        self::assertSame(PHP_INT_MIN, RespDecoder::decode(':' . PHP_INT_MIN . "\r\n"));

        foreach ([":\r\n", ":-\r\n", ":+1\r\n", ":12x\r\n", ":-1a\r\n"] as $frame) {
            try {
                RespDecoder::decode($frame);
                self::fail('Expected protocol exception for: ' . $frame);
            } catch (ProtocolException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function decodesErrorsAndPushFrames(): void
    {
        $error = RespDecoder::decode("-WRONGTYPE Operation against a key\r\n");
        self::assertInstanceOf(RespError::class, $error);
        self::assertSame('WRONGTYPE', $error->type);
        self::assertSame('Operation against a key', $error->message);
        self::assertSame('WRONGTYPE', $error->toException()->errorType);
        self::assertSame('Operation against a key', $error->toException()->getMessage());

        $simpleError = RespDecoder::decode("-ERR\r\n");
        self::assertInstanceOf(RespError::class, $simpleError);
        self::assertSame('ERR', $simpleError->type);
        self::assertSame('', $simpleError->message);

        $push = RespDecoder::decode(">3\r\n+message\r\n+channel\r\n+payload\r\n");
        self::assertInstanceOf(RespPush::class, $push);
        self::assertSame(['message', 'channel', 'payload'], $push->items);
    }

    #[Test]
    public function decodesBulkStringsIncludingNullAndBinary(): void
    {
        self::assertSame('hello', RespDecoder::decode("$5\r\nhello\r\n"));
        self::assertNull(RespDecoder::decode("$-1\r\n"));
        self::assertSame('', RespDecoder::decode("$0\r\n\r\n"));

        $binary = "\x00\x01\r\n\xff\xfe";
        self::assertSame($binary, RespDecoder::decode('$6' . "\r\n" . $binary . "\r\n"));
    }

    #[Test]
    public function decodesNestedStructuresMapsSetsAndVerbatim(): void
    {
        self::assertSame(
            ['a', 1, null, ['x', 'y']],
            RespDecoder::decode("*4\r\n+a\r\n:1\r\n_\r\n*2\r\n+x\r\n+y\r\n"),
        );
        self::assertNull(RespDecoder::decode("*-1\r\n"));
        self::assertSame(
            ['name' => 'renesans', 'count' => 2],
            RespDecoder::decode("%2\r\n+name\r\n+renesans\r\n+count\r\n:2\r\n"),
        );
        self::assertSame(['a', 'b'], RespDecoder::decode("~2\r\n+a\r\n+b\r\n"));
        self::assertSame('hello', RespDecoder::decode("=9\r\ntxt:hello\r\n"));
    }

    #[Test]
    public function decodesIncrementalStreamByteByByte(): void
    {
        $stream = "+OK\r\n"
            . "$5\r\nhello\r\n"
            . "*3\r\n:1\r\n$3\r\nfoo\r\n_\r\n"
            . "%2\r\n+a\r\n:1\r\n+b\r\n~2\r\n+x\r\n+y\r\n"
            . ">3\r\n+message\r\n+channel\r\n+payload\r\n"
            . "|1\r\n+ttl\r\n:10\r\n+value\r\n"
            . "#t\r\n,1.5\r\n(123456789012345678901234567890\r\n=9\r\ntxt:hello\r\n";
        $decoder = new RespDecoder();
        $values = [];

        foreach (str_split($stream) as $byte) {
            $decoder->append($byte);

            try {
                while (true) {
                    $values[] = $decoder->read();
                }
            } catch (IncompleteFrameException) {
            }
        }

        self::assertCount(10, $values);
        self::assertSame('OK', $values[0]);
        self::assertSame('hello', $values[1]);
        self::assertSame([1, 'foo', null], $values[2]);
        self::assertSame(['a' => 1, 'b' => ['x', 'y']], $values[3]);
        self::assertInstanceOf(RespPush::class, $values[4]);
        self::assertSame(['message', 'channel', 'payload'], $values[4]->items);
        self::assertSame('value', $values[5]);
        self::assertTrue($values[6]);
        self::assertSame(1.5, $values[7]);
        self::assertSame('123456789012345678901234567890', $values[8]);
        self::assertSame('hello', $values[9]);
    }

    #[Test]
    public function decodesLargeArrayAcrossSmallChunks(): void
    {
        $count = 5000;
        $payload = '*' . $count . "\r\n";

        for ($index = 0; $index < $count; $index++) {
            $value = 'item-' . $index;
            $payload .= '$' . strlen($value) . "\r\n" . $value . "\r\n";
        }

        $decoder = new RespDecoder();
        $decoded = null;

        foreach (str_split($payload, 64) as $chunk) {
            $decoder->append($chunk);

            try {
                $decoded = $decoder->read();
            } catch (IncompleteFrameException) {
            }
        }

        self::assertIsArray($decoded);
        self::assertCount($count, $decoded);
        self::assertSame('item-0', $decoded[0]);
        self::assertSame('item-2499', $decoded[2499]);
        self::assertSame('item-4999', $decoded[4999]);
    }

    #[Test]
    public function parsesChunkedArraysWithoutQuadraticRescanning(): void
    {
        $count = 20000;
        $payload = '*' . $count . "\r\n" . str_repeat("+v\r\n", $count);
        $decoder = new RespDecoder();
        $startedAt = hrtime(true);
        $decoded = null;

        foreach (str_split($payload, 32) as $chunk) {
            $decoder->append($chunk);

            try {
                $decoded = $decoder->read();
            } catch (IncompleteFrameException) {
            }
        }

        $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;

        self::assertIsArray($decoded);
        self::assertCount($count, $decoded);
        self::assertSame('v', $decoded[$count - 1]);
        self::assertLessThan(2.0, $elapsedSeconds);
    }

    #[Test]
    public function enforcesMaximumResponseSize(): void
    {
        $bulk = new RespDecoder(64);
        $bulk->append('$1000' . "\r\n");

        try {
            $bulk->read();
            self::fail('Expected response size exception for bulk declaration');
        } catch (ResponseTooLargeException $error) {
            self::assertStringContainsString('64', $error->getMessage());
        }

        $array = new RespDecoder(16);
        $array->append("*2\r\n+abcdefgh\r\n+ijklmnop\r\n");

        try {
            $array->read();
            self::fail('Expected response size exception for array payload');
        } catch (ResponseTooLargeException $error) {
            self::assertStringContainsString('16', $error->getMessage());
        }

        $line = new RespDecoder(8);
        $line->append('+abcdefghij');

        $this->expectException(ResponseTooLargeException::class);
        $line->read();
    }

    #[Test]
    public function decodesWithOffsetAndReturnsEndPosition(): void
    {
        $data = "+OK\r\n:7\r\n";
        $end = null;
        $end2 = null;
        self::assertSame('OK', RespDecoder::decode($data, 0, $end));
        self::assertSame(5, $end);
        self::assertSame(7, RespDecoder::decode($data, $end, $end2));
        self::assertSame(9, $end2);
    }

    #[Test]
    public function decodesAttributesThenValue(): void
    {
        self::assertSame('value', RespDecoder::decode("|1\r\n+ttl\r\n:10\r\n+value\r\n"));
    }

    #[Test]
    public function throwsOnIncompleteFrames(): void
    {
        foreach (["", "$5\r\nhel", "*2\r\n+one\r\n", "+OK", "%1\r\n+a\r\n"] as $frame) {
            try {
                RespDecoder::decode($frame);
                self::fail('Expected incomplete frame exception for: ' . $frame);
            } catch (IncompleteFrameException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function throwsOnInvalidFrames(): void
    {
        foreach ([":abc\r\n", "#x\r\n", "!3\r\nERR\r\n", "?nope\r\n", "%1\r\n_\r\n+a\r\n"] as $frame) {
            try {
                RespDecoder::decode($frame);
                self::fail('Expected protocol exception for: ' . $frame);
            } catch (ProtocolException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function encodesCommandArguments(): void
    {
        self::assertSame(
            "*3\r\n$3\r\nSET\r\n$3\r\nkey\r\n$5\r\nvalue\r\n",
            RespEncoder::encodeCommand('SET', ['key', 'value']),
        );
        self::assertSame(
            "*4\r\n$5\r\nMIXED\r\n$3\r\n123\r\n$3\r\n1.5\r\n$1\r\n1\r\n",
            RespEncoder::encodeCommand('MIXED', [123, 1.5, true]),
        );
        self::assertSame(
            "*2\r\n$3\r\nBIN\r\n$4\r\n\x00\r\n\xff\r\n",
            RespEncoder::encodeCommand('BIN', ["\x00\r\n\xff"]),
        );
        self::assertSame(
            "*3\r\n$5\r\nFALSE\r\n$1\r\n0\r\n$1\r\n1\r\n",
            RespEncoder::encodeCommand('FALSE', [false, 1]),
        );
    }

    #[Test]
    public function rejectsUnsupportedArguments(): void
    {
        try {
            RespEncoder::encodeCommand('SET', ['key', null]);
            self::fail('Null argument must be rejected');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            RespEncoder::encodeCommand('SET', ['key', ['array']]);
            self::fail('Array argument must be rejected');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            RespEncoder::encodeCommand('SET', ['key', INF]);
            self::fail('Infinite float argument must be rejected');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            RespEncoder::encodeCommand('');
            self::fail('Empty command name must be rejected');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function encodesCommandListsWithoutSlicing(): void
    {
        self::assertSame(
            "*3\r\n$3\r\nSET\r\n$3\r\nkey\r\n$5\r\nvalue\r\n",
            RespEncoder::encodeCommandList(['SET', 'key', 'value']),
        );
        self::assertSame(
            "*1\r\n$4\r\nPING\r\n",
            RespEncoder::encodeCommandList(['PING']),
        );

        foreach ([[], [1 => 'SET'], ['', 'key'], ['SET', null], ['SET', ['bad']]] as $invalid) {
            try {
                RespEncoder::encodeCommandList($invalid);
                self::fail('Expected invalid command list rejection');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
