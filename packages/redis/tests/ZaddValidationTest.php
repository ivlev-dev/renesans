<?php

declare(strict_types=1);

namespace Renesans\Redis\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;

final class ZaddValidationTest extends TestCase
{
    #[Test]
    public function validatesZaddPairsAndScoresBeforeSendingCommand(): void
    {
        $client = new RedisClient(new RedisOptions(host: '127.0.0.1', port: 1, tls: false));

        foreach ([
            static fn () => self::zaddPairs($client, [['not-a-pair']]),
            static fn () => self::zaddPairs($client, [['score', 'member']]),
            static fn () => $client->zaddPairs('key', [[INF, 'member']]),
            static fn () => $client->zaddMembers('key', ['member' => NAN]),
        ] as $case) {
            try {
                $case();
                self::fail('Invalid ZADD arguments must fail');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $client->close();
    }

    private static function zaddPairs(RedisClient $client, mixed $pairs): void
    {
        (new \ReflectionMethod($client, 'zaddPairs'))->invoke($client, 'key', $pairs);
    }
}
