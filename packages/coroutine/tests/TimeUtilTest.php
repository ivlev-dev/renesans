<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Internal\TimeUtil;
use Time\Duration;

final class TimeUtilTest extends TestCase
{
    #[Test]
    public function validateAcceptsNonNegativeDurationsAndNumbers(): void
    {
        TimeUtil::validate(Duration::fromNanoseconds(0));
        TimeUtil::validate(Duration::fromNanoseconds(1));
        TimeUtil::validate(0);
        TimeUtil::validate(42);
        TimeUtil::validate(0.0);
        TimeUtil::validate(-0.0);
        TimeUtil::validate(0.5);

        $this->addToAssertionCount(7);
    }

    #[Test]
    public function validateRejectsNegativeAndNonFiniteValues(): void
    {
        $cases = [
            [Duration::fromNanoseconds(1)->negate(), 'Duration must not be negative'],
            [-1, 'Duration must not be negative'],
            [-0.1, 'Duration must be finite and not negative'],
            [INF, 'Duration must be finite and not negative'],
            [-INF, 'Duration must be finite and not negative'],
            [NAN, 'Duration must be finite and not negative'],
        ];

        foreach ($cases as [$value, $message]) {
            try {
                TimeUtil::validate($value);
                self::fail('Expected invalid duration to be rejected');
            } catch (InvalidArgumentException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }
    }

    #[Test]
    public function isZeroMatchesStrictIntegerAndFloatZero(): void
    {
        self::assertTrue(TimeUtil::isZero(Duration::fromNanoseconds(0)));
        self::assertFalse(TimeUtil::isZero(Duration::fromNanoseconds(1)));
        self::assertTrue(TimeUtil::isZero(0));
        self::assertFalse(TimeUtil::isZero(1));
        self::assertFalse(TimeUtil::isZero(-1));
        self::assertTrue(TimeUtil::isZero(0.0));
        self::assertTrue(TimeUtil::isZero(-0.0));
        self::assertFalse(TimeUtil::isZero(0.0001));
        self::assertFalse(TimeUtil::isZero(-0.0001));
        self::assertFalse(TimeUtil::isZero(INF));
        self::assertFalse(TimeUtil::isZero(NAN));
    }
}
