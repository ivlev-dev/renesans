<?php

declare(strict_types=1);

namespace Renesans\Reflection\Tests;

require_once __DIR__ . '/Fixtures/autoload.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Reflection\ReflectionCache;
use Renesans\Reflection\Tests\Fixtures\ChildFixture;

final class StressTest extends TestCase
{
    #[Test]
    public function itHandlesTenThousandCachedLookupsWithoutMemoryGrowth(): void
    {
        $cache = new ReflectionCache();
        $class = $cache->class(ChildFixture::class);
        $method = $cache->method(ChildFixture::class, 'interfaceMethod');

        gc_collect_cycles();
        $memoryBefore = memory_get_usage();
        $start = hrtime(true);

        for ($i = 0; $i < 10_000; $i++) {
            $resolvedClass = $cache->class(ChildFixture::class);
            $resolvedMethod = $cache->method(ChildFixture::class, 'interfaceMethod');
            if ($resolvedClass !== $class || $resolvedMethod !== $method) {
                self::fail('Cache returned different metadata instance');
            }
        }

        $elapsed = hrtime(true) - $start;
        gc_collect_cycles();
        $memoryAfter = memory_get_usage();

        self::assertLessThan(2_000_000_000, $elapsed);
        self::assertLessThanOrEqual(1_048_576, max(0, $memoryAfter - $memoryBefore));
        self::assertSame(ChildFixture::class, $class->name);
        self::assertSame('interfaceMethod', $method->name);
    }
}
