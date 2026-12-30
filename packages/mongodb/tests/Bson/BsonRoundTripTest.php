<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Tests\Bson;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\MongoDb\Bson\Binary;
use Renesans\MongoDb\Bson\Decoder;
use Renesans\MongoDb\Bson\Encoder;
use Renesans\MongoDb\Bson\Int64;
use Renesans\MongoDb\Bson\ObjectId;
use Renesans\MongoDb\Bson\Regex;
use Renesans\MongoDb\Bson\Timestamp;
use Renesans\MongoDb\Exception\MongoException;

final class BsonRoundTripTest extends TestCase
{
    #[Test]
    public function encodesEmptyDocument(): void
    {
        $this->assertSame("\x05\x00\x00\x00\x00", Encoder::encodeDocument([]));
        $this->assertSame([], Decoder::decodeDocument("\x05\x00\x00\x00\x00"));
    }

    #[Test]
    public function encodesStdClassAsEmptyEmbeddedDocument(): void
    {
        $bytes = Encoder::encodeDocument(['empty' => new \stdClass()]);

        $this->assertSame(0x03, \ord($bytes[4]));
        $this->assertSame(['empty' => []], Decoder::decodeDocument($bytes));
    }

    #[Test]
    public function encodesTypeBytesForScalarsAndContainers(): void
    {
        $cases = [
            0x01 => ['v' => 1.5],
            0x02 => ['v' => 'text'],
            0x03 => ['v' => ['a' => 1]],
            0x04 => ['v' => [1, 2]],
            0x05 => ['v' => new Binary('raw')],
            0x07 => ['v' => ObjectId::fromHex('507f1f77bcf86cd799439011')],
            0x08 => ['v' => true],
            0x09 => ['v' => new DateTimeImmutable('2024-01-02 03:04:05.678', new DateTimeZone('UTC'))],
            0x0A => ['v' => null],
            0x0B => ['v' => new Regex('^a', 'i')],
            0x10 => ['v' => 42],
            0x11 => ['v' => new Timestamp(1700000000, 3)],
            0x12 => ['v' => 2147483648],
        ];

        foreach ($cases as $type => $document) {
            $bytes = Encoder::encodeDocument($document);
            $this->assertSame($type, \ord($bytes[4]), \sprintf('Type 0x%02X', $type));
        }

        $this->assertSame(0x12, \ord(Encoder::encodeDocument(['v' => new Int64(1)])[4]));
        $this->assertSame(0x10, \ord(Encoder::encodeDocument(['v' => -2147483648])[4]));
        $this->assertSame(0x12, \ord(Encoder::encodeDocument(['v' => -2147483649])[4]));
    }

    #[Test]
    public function roundTripsAllSupportedTypes(): void
    {
        $objectId = ObjectId::fromHex('507f1f77bcf86cd799439011');
        $date = new DateTimeImmutable('2024-05-06 12:34:56.789', new DateTimeZone('UTC'));

        $document = [
            'double' => 3.141592653589793,
            'zeroDouble' => 0.0,
            'string' => 'привет, мир',
            'emptyString' => '',
            'doc' => ['nested' => ['value' => 1, 'flag' => false]],
            'list' => [1, 'two', true, null, 2.5],
            'binary' => new Binary("\x00\x01\xFFbinary"),
            'objectId' => $objectId,
            'true' => true,
            'false' => false,
            'date' => $date,
            'epoch' => new DateTimeImmutable('@0'),
            'preEpoch' => new DateTimeImmutable('1969-12-31 23:59:59.500', new DateTimeZone('UTC')),
            'null' => null,
            'regex' => new Regex('^foo', 'im'),
            'int32Min' => -2147483648,
            'int32Max' => 2147483647,
            'int32Zero' => 0,
            'int64Min' => PHP_INT_MIN,
            'int64Max' => PHP_INT_MAX,
            'int64Positive' => 2147483648,
            'int64Negative' => -2147483649,
            'int64Wrapper' => new Int64(7),
            'timestamp' => new Timestamp(1700000000, 42),
            'emptyDoc' => new \stdClass(),
        ];

        $bytes = Encoder::encodeDocument($document);
        $decoded = Decoder::decodeDocument($bytes);

        $this->assertSame($document['double'], $decoded['double']);
        $this->assertSame(0.0, $decoded['zeroDouble']);
        $this->assertSame('привет, мир', $decoded['string']);
        $this->assertSame('', $decoded['emptyString']);
        $this->assertSame(['nested' => ['value' => 1, 'flag' => false]], $decoded['doc']);
        $this->assertSame([1, 'two', true, null, 2.5], $decoded['list']);
        $this->assertInstanceOf(Binary::class, $decoded['binary']);
        $this->assertSame("\x00\x01\xFFbinary", $decoded['binary']->data);
        $this->assertSame(0, $decoded['binary']->subtype);
        $this->assertInstanceOf(ObjectId::class, $decoded['objectId']);
        $this->assertTrue($objectId->equals($decoded['objectId']));
        $this->assertTrue($decoded['true']);
        $this->assertFalse($decoded['false']);
        $this->assertInstanceOf(DateTimeImmutable::class, $decoded['date']);
        $this->assertSame('2024-05-06 12:34:56.789', $decoded['date']->format('Y-m-d H:i:s.v'));
        $this->assertSame('UTC', $decoded['date']->getTimezone()->getName());
        $this->assertSame('1970-01-01 00:00:00.000', $decoded['epoch']->format('Y-m-d H:i:s.v'));
        $this->assertSame('1969-12-31 23:59:59.500', $decoded['preEpoch']->format('Y-m-d H:i:s.v'));
        $this->assertNull($decoded['null']);
        $this->assertInstanceOf(Regex::class, $decoded['regex']);
        $this->assertSame('^foo', $decoded['regex']->pattern);
        $this->assertSame('im', $decoded['regex']->options);
        $this->assertSame(-2147483648, $decoded['int32Min']);
        $this->assertSame(2147483647, $decoded['int32Max']);
        $this->assertSame(0, $decoded['int32Zero']);
        $this->assertSame(PHP_INT_MIN, $decoded['int64Min']);
        $this->assertSame(PHP_INT_MAX, $decoded['int64Max']);
        $this->assertSame(2147483648, $decoded['int64Positive']);
        $this->assertSame(-2147483649, $decoded['int64Negative']);
        $this->assertSame(7, $decoded['int64Wrapper']);
        $this->assertInstanceOf(Timestamp::class, $decoded['timestamp']);
        $this->assertSame(1700000000, $decoded['timestamp']->timestamp);
        $this->assertSame(42, $decoded['timestamp']->increment);
        $this->assertSame([], $decoded['emptyDoc']);
    }

    #[Test]
    public function roundTripsDeeplyNestedStructures(): void
    {
        $document = [
            'a' => [
                'b' => [
                    'c' => [
                        ['id' => 1, 'tags' => ['x', 'y']],
                        ['id' => 2, 'tags' => []],
                    ],
                ],
            ],
        ];

        $this->assertSame($document, Decoder::decodeDocument(Encoder::encodeDocument($document)));
    }

    #[Test]
    public function encoderRejectsNullByteInKey(): void
    {
        $this->expectException(MongoException::class);

        Encoder::encodeDocument(["bad\0key" => 1]);
    }

    #[Test]
    public function encoderRejectsUnsupportedObject(): void
    {
        $this->expectException(MongoException::class);

        Encoder::encodeDocument(['bad' => new \ArrayObject()]);
    }

    #[Test]
    public function decoderRejectsTruncatedAndMalformedData(): void
    {
        $invalidPayloads = [
            '',
            "\x04\x00\x00\x00",
            "\x05\x00\x00\x00\x01",
            "\x06\x00\x00\x00\x00",
            "\x05\x00\x00\x00\x00\x00",
            \pack('V', 11) . \chr(0x99) . "a\0" . "\0" . "\0",
            \pack('V', 12) . \chr(0x02) . "a\0" . \pack('V', 10) . "\0",
            \pack('V', 11) . \chr(0x08) . "a\0" . "\x02" . "\0",
            \pack('V', 10) . \chr(0x10) . "a\0" . "\x01\x02" . "\0",
            \pack('V', 11) . \chr(0x07) . "a\0" . 'short' . "\0",
            \pack('V', 12) . \chr(0x03) . "a\0" . \pack('V', 100) . "\0",
            \pack('V', 8) . \chr(0x02) . "a\0" . "\0",
        ];

        foreach ($invalidPayloads as $index => $payload) {
            try {
                Decoder::decodeDocument($payload);
                $this->fail('Expected MongoException for payload #' . $index);
            } catch (MongoException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function decoderConvertsBsonArrayToPhpList(): void
    {
        $bytes = Encoder::encodeDocument(['items' => ['a', 'b', 'c']]);
        $decoded = Decoder::decodeDocument($bytes);

        $this->assertSame(['items' => ['a', 'b', 'c']], $decoded);
    }

    #[Test]
    public function decodesDocumentSliceAtOffset(): void
    {
        $document = ['name' => 'slice', 'count' => 7];
        $bytes = Encoder::encodeDocument($document);
        $buffer = "prefix" . $bytes . "suffix";

        $this->assertSame($document, Decoder::decodeDocumentAt($buffer, 6, \strlen($bytes)));
    }

    #[Test]
    public function decoderRejectsInvalidSliceBounds(): void
    {
        $bytes = Encoder::encodeDocument(['a' => 1]);

        foreach ([[-1, \strlen($bytes)], [0, 5], [0, \strlen($bytes) + 1]] as [$offset, $length]) {
            try {
                Decoder::decodeDocumentAt($bytes, $offset, $length);
                $this->fail('Expected MongoException');
            } catch (MongoException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function roundTripsEmptyListsDistinctFromDocuments(): void
    {
        $bytes = Encoder::encodeDocument(['list' => [], 'doc' => new \stdClass()]);

        $this->assertSame(0x04, \ord($bytes[4]));
        $this->assertSame(['list' => [], 'doc' => []], Decoder::decodeDocument($bytes));
    }

    #[Test]
    public function encodesNonListNumericKeysAsDocument(): void
    {
        $encoded = Encoder::encodeDocument(['v' => ['1' => 'only']]);

        $this->assertSame(0x03, \ord($encoded[4]));
        $this->assertSame(['v' => ['1' => 'only']], Decoder::decodeDocument($encoded));
    }
}
