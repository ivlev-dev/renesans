<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Http3\Http3ErrorCode;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\Http3\QPack;
use Renesans\Quic\Http3\QPackDecoder;
use Renesans\Quic\Http3\QPackDynamicTable;
use Renesans\Quic\Http3\QPackEncoder;
use Renesans\Quic\Http3\QPackHuffman;

final class QPackOptimizationTest extends TestCase
{
    #[Test]
    public function dynamicTableIndexesNewestExactAndNameMatchesAcrossEviction(): void
    {
        $table = new QPackDynamicTable(110);
        self::assertSame(0, $table->insert('a', '1'));
        self::assertSame(1, $table->insert('b', '2'));
        self::assertSame(2, $table->insert('a', '3'));
        self::assertSame(2, $table->findExact('a', '3'));
        self::assertSame(0, $table->findExact('a', '1'));
        self::assertSame(2, $table->findName('a'));
        self::assertNull($table->findExact('a', '4'));
        self::assertNull($table->findName('missing'));

        self::assertSame(3, $table->insert('c', '4'));
        self::assertFalse($table->has(0));
        self::assertNull($table->findExact('a', '1'));
        self::assertSame(2, $table->findExact('a', '3'));
        self::assertSame(2, $table->findName('a'));
        self::assertSame([['b', '2'], ['a', '3'], ['c', '4']], $table->entries());

        $table->setCapacity(34);
        self::assertSame(1, $table->count());
        self::assertSame([['c', '4']], $table->entries());
        self::assertNull($table->findExact('a', '3'));
        self::assertNull($table->findName('a'));
        self::assertSame(3, $table->findExact('c', '4'));
        self::assertSame(3, $table->findName('c'));

        $table->clear();
        self::assertSame(0, $table->count());
        self::assertSame(4, $table->droppedCount());
        self::assertSame(0, $table->size());
        self::assertNull($table->findExact('c', '4'));
        self::assertNull($table->findName('c'));

        $table->setCapacity(200);
        self::assertSame(4, $table->insert('c', '4'));
        self::assertSame(4, $table->findExact('c', '4'));
        self::assertSame(4, $table->findName('c'));
    }

    #[Test]
    public function dynamicTableRejectsInvalidOperationsAndReportsCandidates(): void
    {
        $table = new QPackDynamicTable(100);
        self::assertTrue($table->canInsert('a', '1'));
        self::assertFalse($table->canInsert('a', \str_repeat('x', 100)));
        $table->insert('a', '1');
        $table->insert('b', '2');
        self::assertSame([0], $table->evictionCandidates(34));
        self::assertSame([0, 1], $table->evictionCandidates(68));
        self::assertSame([], $table->evictionCandidates(1));

        try {
            $table->insert('too-big', \str_repeat('x', 100));
            self::fail('Entry exceeding capacity must fail');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        try {
            $table->get(99);
            self::fail('Unknown entry must fail');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        $zero = new QPackDynamicTable(0);
        self::assertFalse($zero->canInsert('a', '1'));
        try {
            new QPackDynamicTable(-1);
            self::fail('Negative capacity must fail');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function encoderOutstandingReferencesUseSharedCountsAcrossStreams(): void
    {
        $encoder = new QPackEncoder(64, false, 2);
        $decoder = new QPackDecoder(64, 2);

        $stream4 = $encoder->encode([['a0', 'v0']], 4);
        $stream8 = $encoder->encode([['a0', 'v0']], 8);
        self::assertSame(0, $encoder->table()->findExact('a0', 'v0'));
        self::assertSame(1, $encoder->table()->count());

        $encoder->feedDecoderStream(QPack::encodeInt(4, 7, 0x80));
        $encoder->encode([['b0', 'v1']], 12);
        self::assertSame(1, $encoder->table()->count());
        self::assertSame(0, $encoder->table()->findExact('a0', 'v0'));
        self::assertNull($encoder->table()->findExact('b0', 'v1'));

        $encoder->feedDecoderStream(QPack::encodeInt(8, 7, 0x80));
        $encoder->encode([['b0', 'v1']], 16);
        self::assertSame(1, $encoder->table()->count());
        self::assertNull($encoder->table()->findExact('a0', 'v0'));
        self::assertSame(1, $encoder->table()->findExact('b0', 'v1'));

        $decoder->feedEncoderStream($encoder->takeEncoderInstructions());
        self::assertSame(['b0', 'v1'], $decoder->table()->get(1));
        self::assertSame(1, $decoder->table()->count());
        self::assertNotSame('', $stream4 . $stream8);
    }

    #[Test]
    public function encoderCancelAndDuplicateStreamReferencesReleaseProtection(): void
    {
        $encoder = new QPackEncoder(64, false, 2);
        $encoder->encode([['a0', 'v0']], 4);
        $encoder->encode([['a0', 'v0']], 4);
        self::assertSame(0, $encoder->table()->findExact('a0', 'v0'));

        $encoder->feedDecoderStream(QPack::encodeInt(4, 6, 0x40));
        self::assertFalse($encoder->isStreamBlocked(4));
        self::assertSame(0, $encoder->table()->findExact('a0', 'v0'));

        $encoder->feedDecoderStream(QPack::encodeInt(4, 6, 0x40));
        $encoder->encode([['b0', 'v1']], 8);
        self::assertSame(1, $encoder->table()->count());
        self::assertSame(1, $encoder->table()->findExact('b0', 'v1'));
        self::assertNull($encoder->table()->findExact('a0', 'v0'));
    }

    #[Test]
    public function qpackStatelessDecodeReusesDecoderAndPreservesErrors(): void
    {
        $headers = [['x-custom', 'www.example.com'], ['content-type', 'application/json']];
        for ($i = 0; $i < 3; $i++) {
            self::assertSame($headers, QPack::decode(QPack::encode($headers)));
        }

        try {
            QPack::decode("\x02\x00\x80");
            self::fail('Blocked dynamic section without stateful decoder must fail');
        } catch (Http3Exception $exception) {
            self::assertSame(Http3ErrorCode::QPACK_DECOMPRESSION_FAILED, $exception->errorCode());
        }

        try {
            QPack::decode("\x00");
            self::fail('Truncated QPACK prefix must fail');
        } catch (Http3Exception $exception) {
            self::assertSame(Http3ErrorCode::QPACK_DECOMPRESSION_FAILED, $exception->errorCode());
        }

        self::assertSame($headers, QPack::decode(QPack::encode($headers)));
    }

    #[Test]
    public function qpackHuffmanDecodeSliceMatchesDecode(): void
    {
        foreach ([0, 1, 5, 128, 8000] as $length) {
            $payload = \str_repeat('qpack-', \intdiv($length, 6)) . \substr('qpack-', 0, $length % 6);
            $encoded = QPackHuffman::encode($payload);
            $wrapped = 'HEAD' . $encoded . 'TAIL';
            self::assertSame($payload, QPackHuffman::decodeSlice($wrapped, 4, \strlen($encoded)));
            self::assertSame($payload, QPackHuffman::decode($encoded));
        }
    }
}
