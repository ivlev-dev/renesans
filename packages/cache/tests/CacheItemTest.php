<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests;

require_once __DIR__ . '/TestCase.php';

use DateInterval;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Cache\CacheItem;
use Renesans\Cache\Exception\InvalidArgumentException;

final class CacheItemTest extends TestCase
{
    #[Test]
    public function itCreatesMissItemWithDefaultValue(): void
    {
        $item = new CacheItem('key', 'default');

        self::assertSame('key', $item->getKey());
        self::assertSame('default', $item->get());
        self::assertSame('default', $item->getRawValue());
        self::assertFalse($item->isHit());
        self::assertNull($item->getExpiresAt());
        self::assertFalse($item->isExpired());

        self::assertSame($item, $item->set('value'));
        self::assertSame('value', $item->get());
        self::assertSame('value', $item->getRawValue());
        self::assertFalse($item->isHit());
    }

    #[Test]
    public function itCreatesHitItemWithValueAndExpiration(): void
    {
        $expiresAt = microtime(true) + 60;
        $item = CacheItem::hit('key', ['value'], $expiresAt);

        self::assertSame('key', $item->getKey());
        self::assertSame(['value'], $item->get());
        self::assertSame(['value'], $item->getRawValue());
        self::assertTrue($item->isHit());
        self::assertSame($expiresAt, $item->getExpiresAt());
        self::assertFalse($item->isExpired());

        $nullItem = CacheItem::hit('null', null);
        self::assertTrue($nullItem->isHit());
        self::assertNull($nullItem->get());
    }

    #[Test]
    public function itExpiresAtDateTimeOrNull(): void
    {
        $item = new CacheItem('key');
        $date = new DateTimeImmutable('2020-01-01 00:00:00.123456+00:00');
        $item->expiresAt($date);

        self::assertSame((float) $date->format('U.u'), $item->getExpiresAt());
        self::assertTrue($item->isExpired());

        $future = new DateTimeImmutable('+1 hour');
        $item->expiresAt($future);
        self::assertSame((float) $future->format('U.u'), $item->getExpiresAt());
        self::assertFalse($item->isExpired());

        self::assertSame($item, $item->expiresAt(null));
        self::assertNull($item->getExpiresAt());
        self::assertFalse($item->isExpired());
    }

    #[Test]
    public function itExpiresAfterIntegerIntervalOrNull(): void
    {
        $item = new CacheItem('key');
        $before = microtime(true);
        $item->expiresAfter(10);
        $expiresAt = $item->getExpiresAt();

        self::assertNotNull($expiresAt);
        self::assertGreaterThanOrEqual($before + 10, $expiresAt);
        self::assertLessThanOrEqual(microtime(true) + 10, $expiresAt);
        self::assertFalse($item->isExpired());

        $item->expiresAfter(0);
        self::assertTrue($item->isExpired());

        $item->expiresAfter(-5);
        self::assertTrue($item->isExpired());

        $item->expiresAfter(new DateInterval('PT10S'));
        self::assertNotNull($item->getExpiresAt());
        self::assertFalse($item->isExpired());
        self::assertGreaterThan(microtime(true) + 9, $item->getExpiresAt());

        $negative = new DateInterval('PT10S');
        $negative->invert = 1;
        $item->expiresAfter($negative);
        self::assertTrue($item->isExpired());

        self::assertSame($item, $item->expiresAfter(null));
        self::assertNull($item->getExpiresAt());
        self::assertFalse($item->isExpired());
    }

    #[Test]
    public function itRejectsInvalidExpirationValues(): void
    {
        $item = new CacheItem('key');

        foreach ([new \stdClass(), 'tomorrow', 123, []] as $invalid) {
            try {
                $item->expiresAt($invalid);
                self::fail('Expected InvalidArgumentException for invalid expiresAt value');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        foreach ([1.5, '10', [], new \stdClass()] as $invalid) {
            try {
                $item->expiresAfter($invalid);
                self::fail('Expected InvalidArgumentException for invalid expiresAfter value');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
