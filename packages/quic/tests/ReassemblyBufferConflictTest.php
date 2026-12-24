<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Internal\ReassemblyBuffer;
use Renesans\Quic\QuicException;

final class ReassemblyBufferConflictTest extends TestCase
{
    #[Test]
    public function rejectsConflictingOverlapWithBufferedData(): void
    {
        $buffer = 'abc';
        $pending = [];

        $this->expectException(QuicException::class);
        $this->expectExceptionMessage(ReassemblyBuffer::CONFLICT_MESSAGE);
        ReassemblyBuffer::append($buffer, $pending, 1, 'bx');
    }

    #[Test]
    public function rejectsConflictingOverlapWithPendingData(): void
    {
        $buffer = '';
        $pending = [];

        self::assertSame('', ReassemblyBuffer::append($buffer, $pending, 5, 'abc'));

        $this->expectException(QuicException::class);
        $this->expectExceptionMessage(ReassemblyBuffer::CONFLICT_MESSAGE);
        ReassemblyBuffer::append($buffer, $pending, 4, 'zabX');
    }

    #[Test]
    public function acceptsIdenticalOverlapAndMergesPendingSegments(): void
    {
        $buffer = '';
        $pending = [];

        self::assertSame('', ReassemblyBuffer::append($buffer, $pending, 5, 'abc'));
        self::assertSame('', ReassemblyBuffer::append($buffer, $pending, 4, 'zabc'));
        self::assertSame('0123zabc', ReassemblyBuffer::append($buffer, $pending, 0, '0123z'));
        self::assertSame([], $pending);
        self::assertSame('0123zabc', $buffer);
    }

    #[Test]
    public function checksOverlapWhenBufferedDataExtendsIntoPendingRange(): void
    {
        $buffer = 'ab';
        $pending = [];

        self::assertSame('', ReassemblyBuffer::append($buffer, $pending, 5, 'hello'));

        $appended = ReassemblyBuffer::append($buffer, $pending, 2, 'cdehe');

        self::assertSame('cdehello', $appended);
        self::assertSame('abcdehello', $buffer);
        self::assertSame([], $pending);
    }

    #[Test]
    public function rejectsConflictWhenBufferedDataExtendsIntoPendingRange(): void
    {
        $buffer = 'ab';
        $pending = [];
        self::assertSame('', ReassemblyBuffer::append($buffer, $pending, 5, 'hello'));

        $this->expectException(QuicException::class);
        $this->expectExceptionMessage(ReassemblyBuffer::CONFLICT_MESSAGE);
        ReassemblyBuffer::append($buffer, $pending, 2, 'cdXf');
    }
}
