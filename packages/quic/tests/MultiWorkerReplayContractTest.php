<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Tls\InMemoryEarlyDataReplayCache;
use Renesans\Quic\Tls\Internal\RedisEarlyDataReplayCache;
use Renesans\Quic\Tls\ServerTicketStore;

final class MultiWorkerReplayContractTest extends TestCase
{
    #[Test]
    public function multiWorkerTicketStoreFailsClosedWithoutSharedReplayCache(): void
    {
        try {
            ServerTicketStore::forMultiWorker(new InMemoryEarlyDataReplayCache());
            self::fail('forMultiWorker() must reject the single-process in-memory replay cache');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('shared', \strtolower($exception->getMessage()));
        }

        try {
            new ServerTicketStore(requireSharedReplayCache: true);
            self::fail('requireSharedReplayCache must reject the default in-memory replay cache');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('single-process', \strtolower($exception->getMessage()));
        }

        $defaultStore = new ServerTicketStore();
        self::assertFalse($defaultStore->usesSharedReplayCache());
    }

    #[Test]
    public function multiWorkerTicketStoreAcceptsRedisReplayCacheSharedBetweenWorkers(): void
    {
        $now = 6_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $backend = [];
        $setNxPx = static function (string $key, string $value, int $ttlMs) use (&$backend, &$now): bool {
            if (isset($backend[$key]) && $backend[$key]['expiresAt'] > $now) {
                return false;
            }

            $backend[$key] = ['value' => $value, 'expiresAt' => $now + $ttlMs];

            return true;
        };
        $cache = new RedisEarlyDataReplayCache($setNxPx, 'quic:test:', $clock);
        $workerA = ServerTicketStore::forMultiWorker($cache, $clock);
        $workerB = ServerTicketStore::forMultiWorker($cache, $clock);
        self::assertTrue($workerA->usesSharedReplayCache());
        self::assertTrue($workerB->usesSharedReplayCache());

        $ticket = 'multi-worker-ticket';
        $psk = \str_repeat("\x33", 32);
        $workerA->store($ticket, $psk, 120, 4096);
        $workerB->store($ticket, $psk, 120, 4096);

        self::assertTrue($workerA->consumeEarlyData($ticket));
        self::assertFalse($workerB->consumeEarlyData($ticket));
        self::assertCount(1, $backend);
    }
}
