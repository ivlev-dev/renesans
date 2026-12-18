<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Future;
use Renesans\Redis\RedisClient;
use Renesans\TwoFactor\RedisRecoveryCodeStore;
use Renesans\TwoFactor\RecoveryCodeManager;
use Renesans\TwoFactor\RecoveryCodeOptions;
use Renesans\TwoFactor\RecoveryCodeException;
use Renesans\TwoFactor\Tests\Support\RedisTwoFactorTestCase;
use Renesans\TwoFactor\Tests\Support\TwoFactorTestSupport;

use function Renesans\Coroutine\async;

final class RedisRecoveryCodeStoreTest extends RedisTwoFactorTestCase
{
    use TwoFactorTestSupport;

    private function store(RedisClient $client, string $namespace = 'recovery:'): RedisRecoveryCodeStore
    {
        $manager = new RecoveryCodeManager($this->fastHasher(), new RecoveryCodeOptions(count: 4, length: 8, segments: 2));

        return new RedisRecoveryCodeStore($client, $manager, $this->keyPrefix . $namespace);
    }

    #[Test]
    public function storesReadsConsumesRegeneratesAndClearsHashedCodes(): void
    {
        $this->runInCoroutine(function (): void {
            $client = $this->createClient();
            $store = $this->store($client);
            $other = $this->store($client, 'other:');
            $manager = new RecoveryCodeManager($this->fastHasher(), new RecoveryCodeOptions(count: 4, length: 8, segments: 2));

            self::assertSame([], $store->get('user-1'));
            self::assertSame(0, $store->count('user-1'));
            self::assertFalse($store->has('user-1'));
            self::assertFalse($store->consume('user-1', 'AAAAAAAA'));

            $result = $store->regenerate('user-1');
            self::assertCount(4, $result->plainCodes);
            self::assertSame(4, $store->count('user-1'));
            self::assertTrue($store->has('user-1'));
            self::assertSame($result->hashedCodes, $store->get('user-1'));
            self::assertSame([], $other->get('user-1'));

            $raw = $client->get($this->keyPrefix . 'recovery:user-1');
            self::assertNotNull($raw);
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($result->hashedCodes, $decoded);
            foreach ($result->plainCodes as $plainCode) {
                $normalized = $manager->normalize($plainCode);
                self::assertStringNotContainsString($normalized, $raw);
            }

            self::assertFalse($store->consume('user-1', 'WRONG-CODE'));
            self::assertSame(4, $store->count('user-1'));
            self::assertTrue($store->consume('user-1', strtolower($result->plainCodes[0])));
            self::assertSame(3, $store->count('user-1'));
            self::assertFalse($store->consume('user-1', $result->plainCodes[0]));
            self::assertSame(3, $store->count('user-1'));

            $manual = $manager->generate(2);
            $store->store('user-2', $manual->hashedCodes);
            self::assertSame($manual->hashedCodes, $store->get('user-2'));
            $store->store('user-2', []);
            self::assertSame([], $store->get('user-2'));
            self::assertFalse($store->has('user-2'));

            $single = $manager->generate(1);
            $store->store('user-3', $single->hashedCodes);
            self::assertTrue($store->consume('user-3', $single->plainCodes[0]));
            self::assertSame(0, $store->count('user-3'));
            self::assertNull($client->get($this->keyPrefix . 'recovery:user-3'));

            $store->store('user-4', $manual->hashedCodes);
            $store->clear('user-4');
            self::assertSame([], $store->get('user-4'));
            self::assertFalse($store->has('user-4'));
        });
    }

    #[Test]
    public function consumesCodeExactlyOnceUnderConcurrency(): void
    {
        $client = $this->createClient();
        $store = $this->store($client);
        $manager = new RecoveryCodeManager($this->fastHasher(), new RecoveryCodeOptions(count: 4, length: 8, segments: 2));
        $result = $manager->generate(1);
        $this->runInCoroutine(function () use ($store, $result): void {
            $store->store('user-1', $result->hashedCodes);
        });

        $futures = [];

        for ($i = 0; $i < 8; $i++) {
            $futures[] = async(static fn (): bool => $store->consume('user-1', $result->plainCodes[0]));
        }

        /** @var list<bool> $results */
        $results = $this->awaitFuture(Future::all($futures));
        self::assertSame(1, count(array_filter($results, static fn (bool $consumed): bool => $consumed)));
        self::assertSame(0, $this->runInCoroutine(static fn (): int => $store->count('user-1')));
    }

    #[Test]
    public function consumesDistinctCodesConcurrently(): void
    {
        $client = $this->createClient();
        $store = $this->store($client);
        $manager = new RecoveryCodeManager($this->fastHasher(), new RecoveryCodeOptions(count: 4, length: 8, segments: 2));
        $result = $manager->generate(3);
        $this->runInCoroutine(static function () use ($store, $result): void {
            $store->store('user-1', $result->hashedCodes);
        });

        $futures = [];

        foreach ($result->plainCodes as $plainCode) {
            $futures[] = async(static fn (): bool => $store->consume('user-1', $plainCode));
        }

        /** @var list<bool> $results */
        $results = $this->awaitFuture(Future::all($futures));
        self::assertSame([true, true, true], $results);
        self::assertSame(0, $this->runInCoroutine(static fn (): int => $store->count('user-1')));
    }

    #[Test]
    public function rejectsCorruptedListEntriesAcrossOperations(): void
    {
        $this->runInCoroutine(function (): void {
            $client = $this->createClient();
            $store = $this->store($client);

            foreach (['[""]', '[1]', '["ok",null]', '[["nested"]]', '[]'] as $index => $payload) {
                $userId = 'broken-' . $index;
                $client->set($this->keyPrefix . 'recovery:' . $userId, $payload);

                if ($payload === '[]') {
                    self::assertSame([], $store->get($userId));
                    self::assertSame(0, $store->count($userId));
                    self::assertFalse($store->consume($userId, 'ANY'));
                    continue;
                }

                foreach (
                    [
                        static fn () => $store->get($userId),
                        static fn () => $store->count($userId),
                        static fn () => $store->consume($userId, 'ANY'),
                    ] as $operation
                ) {
                    try {
                        $operation();
                        self::fail('Expected RecoveryCodeException');
                    } catch (RecoveryCodeException) {
                        $this->addToAssertionCount(1);
                    }
                }
            }
        });
    }

    #[Test]
    public function validatesInputsAndCorruptedPayload(): void
    {
        $this->runInCoroutine(function (): void {
            $client = $this->createClient();
            $store = $this->store($client);

            $client->set($this->keyPrefix . 'recovery:broken', '{invalid');

            try {
                $store->get('broken');
                self::fail('Expected RecoveryCodeException');
            } catch (RecoveryCodeException) {
                $this->addToAssertionCount(1);
            }

            $client->set($this->keyPrefix . 'recovery:broken-map', '{"a":"b"}');

            try {
                $store->count('broken-map');
                self::fail('Expected RecoveryCodeException');
            } catch (RecoveryCodeException) {
                $this->addToAssertionCount(1);
            }

            foreach (
                [
                    static fn () => $store->get(''),
                    static fn () => $store->get("bad\0"),
                    static fn () => $store->store('', ['h']),
                    static fn () => $store->consume('', 'code'),
                    static fn () => $store->count(''),
                    static fn () => $store->regenerate(''),
                    static fn () => $store->clear(''),
                    fn () => new RedisRecoveryCodeStore(
                        $client,
                        new RecoveryCodeManager($this->fastHasher()),
                        '',
                    ),
                ] as $operation
            ) {
                try {
                    $operation();
                    self::fail('Expected InvalidArgumentException');
                } catch (InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }

            try {
                /** @phpstan-ignore-next-line */
                $store->store('user', ['key' => 'h']);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            try {
                /** @phpstan-ignore-next-line */
                $store->store('user', ['']);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        });
    }
}
