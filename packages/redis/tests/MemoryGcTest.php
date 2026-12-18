<?php

declare(strict_types=1);

namespace Renesans\Redis\Tests;

require_once __DIR__ . '/RedisTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Redis\RedisPool;
use Renesans\Redis\RedisPoolOptions;

final class MemoryGcTest extends RedisTestCase
{
    #[Test]
    public function closingPoolReleasesIdleConnections(): void
    {
        $pool = $this->trackPool(new RedisPool($this->redisOptions(), new RedisPoolOptions(maxConnections: 2), $this->loop));
        $connection = $this->runInCoroutine(static function () use ($pool) {
            $acquired = $pool->acquire();
            $pool->release($acquired);

            return $acquired;
        });
        $weak = \WeakReference::create($connection);
        unset($connection);
        $this->assertNotNull($weak->get());
        $pool->close();
        $this->assertNull($weak->get());
    }

    #[Test]
    public function longAcquireReleaseChurnLeavesNoCollectableCycles(): void
    {
        \gc_collect_cycles();
        $pool = $this->trackPool(new RedisPool($this->redisOptions(), new RedisPoolOptions(maxConnections: 2, maxIdle: 2), $this->loop));
        $this->runInCoroutine(static function () use ($pool): void {
            $warm = $pool->acquire();
            $pool->release($warm);

            for ($i = 0; $i < 2_000; $i++) {
                $connection = $pool->acquire();
                $pool->release($connection);
            }
        });
        $this->assertSame(1, $pool->stats()['created']);
        $this->assertSame(1, $pool->stats()['idle']);
        $pool->close();
        $this->assertSame(0, \gc_collect_cycles());
    }
}
