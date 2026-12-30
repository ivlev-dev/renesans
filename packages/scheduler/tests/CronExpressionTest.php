<?php

declare(strict_types=1);

namespace Renesans\Scheduler\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Scheduler\CronExpression;
use Renesans\Scheduler\Exception\InvalidCronExpressionException;

final class CronExpressionTest extends TestCase
{
    #[Test]
    public function parsesValidExpressionsAndExposesMetadata(): void
    {
        $expression = CronExpression::parse('  */5 0,12 1-15 JAN-MAR MON-FRI  ');

        self::assertSame('*/5 0,12 1-15 JAN-MAR MON-FRI', $expression->expression());
        self::assertSame('UTC', $expression->timezone());
        self::assertSame($expression->expression(), (string) $expression);

        $moscow = new CronExpression('0 9 * * *', 'Europe/Moscow');
        self::assertSame('Europe/Moscow', $moscow->timezone());
        self::assertSame('0 9 * * *', (string) $moscow);

        $question = CronExpression::parse('0 0 ? * ?');
        self::assertTrue($question->matches(new \DateTimeImmutable('2025-05-01 00:00:00', new \DateTimeZone('UTC'))));
    }

    #[Test]
    public function acceptsRangesStepsListsNamesAndSundayAliases(): void
    {
        $list = CronExpression::parse('0,15,30,45 * * * *');
        self::assertTrue($list->matches($this->utc('2025-01-01 10:15:00')));
        self::assertFalse($list->matches($this->utc('2025-01-01 10:16:00')));

        $rangeStep = CronExpression::parse('5-20/5 */6 * * *');
        self::assertTrue($rangeStep->matches($this->utc('2025-01-01 00:20:00')));
        self::assertFalse($rangeStep->matches($this->utc('2025-01-01 00:25:00')));
        self::assertTrue($rangeStep->matches($this->utc('2025-01-01 06:05:00')));
        self::assertFalse($rangeStep->matches($this->utc('2025-01-01 07:05:00')));

        $startStep = CronExpression::parse('5/15 * * * *');
        self::assertSame([5, 20, 35, 50], $this->collectMatches($startStep, '2025-01-01 00:00:00', 60));

        $names = CronExpression::parse('0 12 1 jan-mar MON-FRI');
        self::assertTrue($names->matches($this->utc('2025-01-01 12:00:00')));
        self::assertFalse($names->matches($this->utc('2025-01-04 12:00:00')));

        $sundayZero = CronExpression::parse('0 0 * * 0');
        $sundaySeven = CronExpression::parse('0 0 * * 7');
        $sundayName = CronExpression::parse('0 0 * * SUN');
        foreach ([$sundayZero, $sundaySeven, $sundayName] as $sunday) {
            self::assertTrue($sunday->matches($this->utc('2025-01-05 00:00:00')));
            self::assertFalse($sunday->matches($this->utc('2025-01-06 00:00:00')));
        }

        $rangeDays = CronExpression::parse('0 0 * * 0-7');
        self::assertTrue($rangeDays->matches($this->utc('2025-01-05 00:00:42')));
        self::assertTrue($rangeDays->matches($this->utc('2025-01-06 00:00:42')));

        $wildcardStep = CronExpression::parse('*/10 * * * *');
        self::assertSame(
            [0, 10, 20, 30, 40, 50],
            $this->collectMatches($wildcardStep, '2025-01-01 00:00:00', 60),
        );
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidExpressions(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => ['   '];
        yield 'four fields' => ['* * * *'];
        yield 'six fields' => ['* * * * * *'];
        yield 'minute too high' => ['60 * * * *'];
        yield 'hour too high' => ['* 24 * * *'];
        yield 'day zero' => ['0 0 0 * *'];
        yield 'day too high' => ['0 0 32 * *'];
        yield 'month zero' => ['0 0 * 0 *'];
        yield 'month too high' => ['0 0 * 13 *'];
        yield 'bad month name' => ['0 0 * FOO *'];
        yield 'bad dow name' => ['0 0 * * FUNDAY'];
        yield 'dow too high' => ['0 0 * * 8'];
        yield 'reversed range' => ['10-5 * * * *'];
        yield 'reversed named range' => ['* * * DEC-JAN *'];
        yield 'zero step' => ['*/0 * * * *'];
        yield 'negative step' => ['*/-1 * * * *'];
        yield 'non numeric step' => ['*/abc * * * *'];
        yield 'missing step' => ['*/ * * * *'];
        yield 'empty list item' => ['1,,2 * * * *'];
        yield 'trailing comma' => ['1,2, * * * *'];
        yield 'question in minute' => ['? * * * *'];
        yield 'question in hour' => ['* ? * * *'];
        yield 'question with step' => ['0 0 ?/2 * *'];
        yield 'negative value' => ['-1 * * * *'];
        yield 'letters in minute' => ['abc * * * *'];
        yield 'double slash' => ['*/5/2 * * * *'];
        yield 'range with empty side' => ['1- * * * *'];
        yield 'empty range' => ['-5 * * * *'];
    }

    #[Test]
    #[DataProvider('invalidExpressions')]
    public function rejectsInvalidExpressions(string $expression): void
    {
        try {
            CronExpression::parse($expression);
            self::fail("Expected invalid cron expression for '{$expression}'");
        } catch (InvalidCronExpressionException $error) {
            self::assertNotSame('', $error->getMessage());
        }
    }

    #[Test]
    public function rejectsInvalidTimezone(): void
    {
        $this->expectException(InvalidCronExpressionException::class);
        CronExpression::parse('* * * * *', 'Not/A_Zone');
    }

    #[Test]
    public function matchesIgnoresSecondsAndChecksAllFields(): void
    {
        $expression = CronExpression::parse('30 14 15 6 *');

        self::assertTrue($expression->matches($this->utc('2025-06-15 14:30:00')));
        self::assertTrue($expression->matches($this->utc('2025-06-15 14:30:59')));
        self::assertFalse($expression->matches($this->utc('2025-06-15 14:31:00')));
        self::assertFalse($expression->matches($this->utc('2025-06-15 13:30:00')));
        self::assertFalse($expression->matches($this->utc('2025-06-16 14:30:00')));
        self::assertFalse($expression->matches($this->utc('2025-07-15 14:30:00')));
    }

    #[Test]
    public function dayOfMonthAndDayOfWeekUseOrSemanticsWhenBothRestricted(): void
    {
        $expression = CronExpression::parse('0 0 13 * 5');

        self::assertTrue($expression->matches($this->utc('2025-06-13 00:00:00')), 'Friday the 13th');
        self::assertTrue($expression->matches($this->utc('2025-01-13 00:00:00')), '13th non-Friday');
        self::assertTrue($expression->matches($this->utc('2025-01-03 00:00:00')), 'Friday non-13th');
        self::assertFalse($expression->matches($this->utc('2025-01-02 00:00:00')));

        $domOnly = CronExpression::parse('0 0 15 * *');
        self::assertTrue($domOnly->matches($this->utc('2025-01-15 00:00:00')));
        self::assertFalse($domOnly->matches($this->utc('2025-01-16 00:00:00')));

        $dowOnly = CronExpression::parse('0 0 * * 1');
        self::assertTrue($dowOnly->matches($this->utc('2025-01-06 00:00:00')));
        self::assertFalse($dowOnly->matches($this->utc('2025-01-07 00:00:00')));

        $questionDom = CronExpression::parse('0 0 ? * 1');
        self::assertTrue($questionDom->matches($this->utc('2025-01-06 00:00:00')));
        self::assertFalse($questionDom->matches($this->utc('2025-01-07 00:00:00')));

        $questionDow = CronExpression::parse('0 0 15 * ?');
        self::assertTrue($questionDow->matches($this->utc('2025-01-15 00:00:00')));
        self::assertFalse($questionDow->matches($this->utc('2025-01-16 00:00:00')));
    }

    #[Test]
    public function matchesRespectsTimezoneForTimestampsAndDateTimeObjects(): void
    {
        $expression = CronExpression::parse('0 9 * * *', 'Europe/Moscow');

        self::assertTrue($expression->matches($this->utc('2025-01-01 06:00:00')));
        self::assertTrue($expression->matches($this->utc('2025-01-01 06:00:00')->getTimestamp()));
        self::assertFalse($expression->matches($this->utc('2025-01-01 09:00:00')));
        self::assertFalse($expression->matches($this->utc('2025-01-01 09:00:00')->getTimestamp()));

        $moscowNine = new \DateTimeImmutable('2025-01-01 09:00:00', new \DateTimeZone('Europe/Moscow'));
        self::assertTrue($expression->matches($moscowNine));
        self::assertFalse($expression->matches($moscowNine, 'UTC'));

        $utcNine = $this->utc('2025-01-01 09:00:00');
        self::assertTrue($expression->matches($utcNine, 'UTC'));
        self::assertFalse($expression->matches($utcNine));

        $newYork = new \DateTimeImmutable('2025-01-01 09:00:00', new \DateTimeZone('America/New_York'));
        $utcDefault = CronExpression::parse('0 9 * * *');
        self::assertTrue($utcDefault->matches($newYork, 'America/New_York'));
        self::assertFalse($utcDefault->matches($newYork));

        $this->expectException(InvalidCronExpressionException::class);
        $expression->matches($this->utc('2025-01-01 00:00:00'), 'Bad/Zone');
    }

    #[Test]
    public function nextRunAfterFindsNextMatchingMinuteStrictlyAfterInput(): void
    {
        $expression = CronExpression::parse('*/5 * * * *');

        $next = $expression->nextRunAfter($this->utc('2025-01-01 10:02:30'));
        self::assertSame('2025-01-01 10:05:00', $next->format('Y-m-d H:i:s'));
        self::assertSame('UTC', $next->getTimezone()->getName());

        $nextFromExact = $expression->nextRunAfter($this->utc('2025-01-01 10:05:00'));
        self::assertSame('2025-01-01 10:10:00', $nextFromExact->format('Y-m-d H:i:s'));

        $timestamp = $expression->nextRunTimestampAfter($this->utc('2025-01-01 10:05:00')->getTimestamp());
        self::assertSame($nextFromExact->getTimestamp(), $timestamp);

        $daily = CronExpression::parse('15 8 * * *');
        $nextDay = $daily->nextRunAfter($this->utc('2025-01-01 08:15:00'));
        self::assertSame('2025-01-02 08:15:00', $nextDay->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function nextRunAfterCrossesYearAndLeapYearBoundaries(): void
    {
        $yearly = CronExpression::parse('0 0 1 1 *');
        $nextYear = $yearly->nextRunAfter($this->utc('2025-06-15 12:00:00'));
        self::assertSame('2026-01-01 00:00:00', $nextYear->format('Y-m-d H:i:s'));

        $leap = CronExpression::parse('0 0 29 2 *');
        $nextLeap = $leap->nextRunAfter($this->utc('2025-01-01 00:00:00'));
        self::assertSame('2028-02-29 00:00:00', $nextLeap->format('Y-m-d H:i:s'));

        $centurySkip = $leap->nextRunAfter($this->utc('2096-03-01 00:00:00'));
        self::assertSame('2104-02-29 00:00:00', $centurySkip->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function nextRunAfterThrowsWhenExpressionNeverMatches(): void
    {
        $never = CronExpression::parse('0 0 31 2 *');

        $this->expectException(InvalidCronExpressionException::class);
        $never->nextRunAfter($this->utc('2025-01-01 00:00:00'));
    }

    #[Test]
    public function nextRunAfterHandlesSpringForwardDstGap(): void
    {
        $zone = new \DateTimeZone('America/New_York');
        $expression = CronExpression::parse('30 2 * * *', 'America/New_York');
        $start = new \DateTimeImmutable('2025-03-08 12:00:00', $zone);

        $next = $expression->nextRunAfter($start);

        self::assertSame('2025-03-10 02:30:00', $next->format('Y-m-d H:i:s'));
        self::assertSame('-04:00', $next->format('P'));

        $previousGapDay = new \DateTimeImmutable('2025-03-09 00:00:00', $zone);
        $afterGap = $expression->nextRunAfter($previousGapDay);
        self::assertSame('2025-03-10 02:30:00', $afterGap->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function nextRunAfterHandlesFallBackDst(): void
    {
        $zone = new \DateTimeZone('America/New_York');
        $expression = CronExpression::parse('30 1 * * *', 'America/New_York');
        $start = new \DateTimeImmutable('2025-11-01 12:00:00', $zone);

        $next = $expression->nextRunAfter($start);

        self::assertSame('2025-11-02 01:30:00', $next->format('Y-m-d H:i:s'));
        self::assertGreaterThan($start->getTimestamp(), $next->getTimestamp());
    }

    #[Test]
    public function nextRunAfterUsesExpressionTimezoneAndOverride(): void
    {
        $expression = CronExpression::parse('0 9 * * *', 'Europe/Moscow');
        $start = $this->utc('2025-01-01 05:00:00');

        $next = $expression->nextRunAfter($start);
        self::assertSame('2025-01-01 09:00:00', $next->format('Y-m-d H:i:s'));
        self::assertSame('+03:00', $next->format('P'));

        $override = $expression->nextRunAfter($start, 'UTC');
        self::assertSame('2025-01-01 09:00:00', $override->format('Y-m-d H:i:s'));
        self::assertSame('UTC', $override->getTimezone()->getName());

        $local = new \DateTimeImmutable('2025-01-01 05:00:00', new \DateTimeZone('Europe/Moscow'));
        $fromObject = $expression->nextRunAfter($local);
        self::assertSame('2025-01-01 09:00:00', $fromObject->format('Y-m-d H:i:s'));
        self::assertSame('Europe/Moscow', $fromObject->getTimezone()->getName());
    }

    #[Test]
    public function nextRunAfterSupportsNamesAndDayOrSemantics(): void
    {
        $expression = CronExpression::parse('0 9 * JAN MON');
        $start = $this->utc('2025-01-01 10:00:00');

        $next = $expression->nextRunAfter($start);

        self::assertSame('2025-01-06 09:00:00', $next->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function bitmaskFieldsHandleMixedListsRangesStepsAndNames(): void
    {
        $expression = CronExpression::parse('1,3,5-15/4,58 0,12 1-10/3 JAN,DEC MON-FRI');

        self::assertTrue($expression->matches($this->utc('2025-01-01 00:01:00')));
        self::assertTrue($expression->matches($this->utc('2025-01-01 00:05:00')));
        self::assertTrue($expression->matches($this->utc('2025-01-01 00:09:00')));
        self::assertTrue($expression->matches($this->utc('2025-01-01 00:13:00')));
        self::assertTrue($expression->matches($this->utc('2025-01-01 00:58:00')));
        self::assertFalse($expression->matches($this->utc('2025-01-01 00:11:00')));
        self::assertFalse($expression->matches($this->utc('2025-01-01 00:15:00')));
        self::assertTrue($expression->matches($this->utc('2025-12-04 12:01:00')));
        self::assertFalse($expression->matches($this->utc('2025-12-04 13:01:00')));
        self::assertTrue($expression->matches($this->utc('2025-12-04 00:01:00')));
        self::assertTrue($expression->matches($this->utc('2025-12-02 00:01:00')));
        self::assertTrue($expression->matches($this->utc('2025-12-11 00:01:00')));
        self::assertFalse($expression->matches($this->utc('2025-12-06 00:01:00')));
        self::assertFalse($expression->matches($this->utc('2025-11-03 00:01:00')));
    }

    #[Test]
    public function parseCacheReusesInstancesAndCanBeFlushed(): void
    {
        CronExpression::flushCaches();
        $first = CronExpression::parse('*/7 * * * *', 'Europe/Moscow');
        $second = CronExpression::parse('  */7 * * * *  ', 'Europe/Moscow');

        self::assertSame($first, $second);
        self::assertSame('*/7 * * * *', $second->expression());

        $differentZone = CronExpression::parse('*/7 * * * *', 'UTC');
        self::assertNotSame($first, $differentZone);
        self::assertNotSame($first, CronExpression::parse('*/8 * * * *', 'Europe/Moscow'));

        CronExpression::flushCaches();
        $afterFlush = CronExpression::parse('*/7 * * * *', 'Europe/Moscow');

        self::assertNotSame($first, $afterFlush);
        self::assertSame($first->expression(), $afterFlush->expression());
    }

    #[Test]
    public function nextRunAfterHandlesDstFallBackAndWeeklyTimezoneBoundary(): void
    {
        $zone = new \DateTimeZone('America/New_York');
        $fallBack = CronExpression::parse('30 1 * * *', 'America/New_York');

        self::assertTrue($fallBack->matches($this->utc('2025-11-02 05:30:00')));
        self::assertTrue($fallBack->matches($this->utc('2025-11-02 06:30:00')));
        self::assertFalse($fallBack->matches($this->utc('2025-11-02 05:29:00')));

        $beforeFirst = new \DateTimeImmutable('2025-11-02 00:30:00', $zone);
        $next = $fallBack->nextRunAfter($beforeFirst);
        self::assertSame('2025-11-02 01:30:00', $next->format('Y-m-d H:i:s'));
        self::assertGreaterThan($beforeFirst->getTimestamp(), $next->getTimestamp());

        $firstOccurrence = $this->utc('2025-11-02 05:30:00');
        $secondOccurrence = $fallBack->nextRunAfter($firstOccurrence);
        self::assertSame($this->utc('2025-11-02 06:30:00')->getTimestamp(), $secondOccurrence->getTimestamp());
        self::assertSame('2025-11-02 01:30:00', $secondOccurrence->format('Y-m-d H:i:s'));
        $thirdOccurrence = $fallBack->nextRunAfter($secondOccurrence);
        self::assertSame('2025-11-03 01:30:00', $thirdOccurrence->format('Y-m-d H:i:s'));

        $weekly = CronExpression::parse('0 9 * * MON', 'Europe/Moscow');
        self::assertTrue($weekly->matches($this->utc('2025-01-06 06:00:00')));
        self::assertFalse($weekly->matches($this->utc('2025-01-05 06:00:00')));
        self::assertTrue($weekly->matches($this->utc('2025-01-06 09:00:00'), 'UTC'));
        self::assertFalse($weekly->matches($this->utc('2025-01-05 21:00:00'), 'UTC'));
        self::assertSame(
            '2025-01-06 09:00:00',
            $weekly->nextRunAfter($this->utc('2025-01-05 10:00:00'))->format('Y-m-d H:i:s'),
        );
    }

    private function utc(string $dateTime): \DateTimeImmutable
    {
        return new \DateTimeImmutable($dateTime, new \DateTimeZone('UTC'));
    }

    /**
     * @return list<int>
     */
    private function collectMatches(CronExpression $expression, string $start, int $count): array
    {
        $matches = [];

        for ($offset = 0; $offset < $count; $offset++) {
            $time = $this->utc($start)->modify("+{$offset} minutes");

            if ($expression->matches($time)) {
                $matches[] = $offset;
            }
        }

        return $matches;
    }
}
