<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Cache\CacheItem;
use Renesans\Cache\CacheItemPool;
use Renesans\Cache\Store\MemoryStore;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

final class SingleFlightTest extends TestCase
{
    #[Test]
    public function itComputesSameKeyOnceForConcurrentCoroutines(): void
    {
        $pool = new CacheItemPool(new MemoryStore());
        $calls = 0;

        $results = $this->runCoroutine(function () use ($pool, &$calls): array {
            $factory = static function () use (&$calls): string {
                $calls++;
                delay(0.02);

                return 'computed';
            };

            $first = async(static fn (): mixed => $pool->getOrSet('key', $factory, 60));
            $second = async(static fn (): mixed => $pool->getOrSet('key', $factory, 60));
            $third = async(static fn (): mixed => $pool->getOrSet('key', $factory, 60));

            return [await($first), await($second), await($third)];
        });

        self::assertSame(['computed', 'computed', 'computed'], $results);
        self::assertSame(1, $calls);

        $item = $pool->getItem('key');
        self::assertInstanceOf(CacheItem::class, $item);
        self::assertTrue($item->isHit());
        self::assertSame('computed', $item->get());
        self::assertNotNull($item->getExpiresAt());

        self::assertSame('computed', $pool->getOrSet('key', static function () use (&$calls): string {
            $calls++;

            return 'recomputed';
        }));
        self::assertSame(1, $calls);
    }

    #[Test]
    public function itPropagatesFailureAndAllowsRetry(): void
    {
        $pool = new CacheItemPool(new MemoryStore());

        try {
            $pool->getOrSet('key', static function (bool $fail = true): string {
                if ($fail) {
                    throw new \RuntimeException('boom');
                }

                return 'ok';
            });
            self::fail('Expected factory failure');
        } catch (\RuntimeException $error) {
            self::assertSame('boom', $error->getMessage());
        }

        $calls = 0;
        self::assertSame('recovered', $pool->getOrSet('key', static function () use (&$calls): string {
            $calls++;

            return 'recovered';
        }));
        self::assertSame(1, $calls);
        self::assertSame('recovered', $pool->getItem('key')->get());
    }

    #[Test]
    public function itRejectsRecursiveResolutionOfTheSameKey(): void
    {
        $pool = new CacheItemPool(new MemoryStore());

        try {
            $pool->getOrSet('key', static function () use ($pool): mixed {
                return $pool->getOrSet('key', static fn (): string => 'nested');
            });
            self::fail('Expected LogicException for recursive single-flight call');
        } catch (\LogicException $error) {
            self::assertStringContainsString('Recursive single-flight', $error->getMessage());
        }
    }
}
