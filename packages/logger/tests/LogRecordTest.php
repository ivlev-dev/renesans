<?php

declare(strict_types=1);

namespace Renesans\Logger\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Logger\LogRecord;

final class LogRecordTest extends TestCase
{
    #[Test]
    public function itCreatesRecordWithDefaultTimestampAndLowercaseLevel(): void
    {
        $before = new DateTimeImmutable();
        $record = new LogRecord('app', 'ERROR', 'boom', ['key' => 'value']);
        $after = new DateTimeImmutable();

        self::assertSame('app', $record->channel);
        self::assertSame('error', $record->level);
        self::assertSame('boom', $record->message);
        self::assertSame(['key' => 'value'], $record->context);
        self::assertGreaterThanOrEqual($before->getTimestamp(), $record->timestamp->getTimestamp());
        self::assertLessThanOrEqual($after->getTimestamp(), $record->timestamp->getTimestamp());
    }

    #[Test]
    public function itKeepsCustomTimestampAndDefaultsContext(): void
    {
        $timestamp = new DateTimeImmutable('2026-01-02 03:04:05');
        $record = new LogRecord('main', 'Info', 'hello');

        self::assertSame('info', $record->level);
        self::assertSame([], $record->context);

        $custom = new LogRecord('main', 'WARNING', 'hello', [], $timestamp);

        self::assertSame($timestamp, $custom->timestamp);
    }
}
