<?php

declare(strict_types=1);

namespace Renesans\RateLimit\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\RateLimit\RateLimitAlgorithm;
use Renesans\RateLimit\RateLimitHeaders;
use Renesans\RateLimit\RateLimitResult;
use Renesans\RateLimit\RateLimitStoreException;
use Renesans\RateLimit\RateLimitException;

final class RateLimitResultTest extends TestCase
{
    #[Test]
    public function allowedResultBuildsStandardHeadersWithoutRetryAfter(): void
    {
        $result = new RateLimitResult(
            true,
            10,
            7,
            1700000060,
            0,
            3,
            RateLimitAlgorithm::SlidingWindow,
            'api:user',
        );

        self::assertTrue($result->isAllowed());
        self::assertFalse($result->isLimited());
        self::assertSame([
            'RateLimit-Limit' => '10',
            'RateLimit-Remaining' => '7',
            'RateLimit-Reset' => '1700000060',
        ], $result->headers());

        self::assertSame([
            'RateLimit-Limit' => '10',
            'RateLimit-Remaining' => '7',
            'RateLimit-Reset' => '1700000060',
            'X-RateLimit-Limit' => '10',
            'X-RateLimit-Remaining' => '7',
            'X-RateLimit-Reset' => '1700000060',
        ], RateLimitHeaders::build($result, true));
    }

    #[Test]
    public function limitedResultIncludesRetryAfterAndLegacyHeaders(): void
    {
        $result = new RateLimitResult(
            false,
            5,
            0,
            1700000060,
            15,
            5,
            RateLimitAlgorithm::TokenBucket,
            'login:ip',
        );

        self::assertTrue($result->isLimited());
        self::assertFalse($result->isAllowed());
        self::assertSame([
            'RateLimit-Limit' => '5',
            'RateLimit-Remaining' => '0',
            'RateLimit-Reset' => '1700000060',
            'Retry-After' => '15',
            'X-RateLimit-Limit' => '5',
            'X-RateLimit-Remaining' => '0',
            'X-RateLimit-Reset' => '1700000060',
        ], $result->headers(true));
    }

    #[Test]
    public function whitespaceOnlyKeysAreRejectedButPaddedKeysAreAllowed(): void
    {
        $this->expectException(\Renesans\RateLimit\InvalidRateLimitException::class);
        new RateLimitResult(true, 1, 0, 60, 0, 1, RateLimitAlgorithm::FixedWindow, " \t\n ");
    }

    #[Test]
    public function paddedResultKeyIsAccepted(): void
    {
        $result = new RateLimitResult(true, 1, 0, 60, 0, 1, RateLimitAlgorithm::FixedWindow, ' key ');

        self::assertSame(' key ', $result->key);
    }

    #[Test]
    public function storeExceptionIsRuntimeException(): void
    {
        $exception = new RateLimitStoreException('failed');

        self::assertInstanceOf(RateLimitException::class, $exception);
        self::assertInstanceOf(\RuntimeException::class, $exception);
    }
}
