<?php

declare(strict_types=1);

namespace Renesans\Features\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Features\FeatureContext;
use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureManager;
use Renesans\Features\InMemoryFeatureStore;

final class FeatureManagerTest extends TestCase
{
    private function bucket(string $value): int
    {
        return (int) (hexdec(hash('crc32b', $value)) % 100);
    }

    #[Test]
    public function itReturnsDefaultForUnknownFlags(): void
    {
        $manager = new FeatureManager(new InMemoryFeatureStore());

        self::assertFalse($manager->isEnabled('unknown'));
        self::assertSame('default', $manager->variant('unknown', [], 'default'));

        $defaultOn = new FeatureManager(new InMemoryFeatureStore(), true);
        self::assertTrue($defaultOn->isEnabled('unknown'));
        self::assertSame('x', $defaultOn->variant('unknown', [], 'x'));
    }

    #[Test]
    public function itHandlesEnabledAndDisabledFlags(): void
    {
        $manager = FeatureManager::inMemory([
            'on' => new FeatureFlag('on'),
            'off' => new FeatureFlag('off', false),
        ]);

        self::assertTrue($manager->isEnabled('on', ['id' => 'user-1']));
        self::assertFalse($manager->isEnabled('off', ['id' => 'user-1']));
    }

    #[Test]
    public function itRollsOutDeterministicallyAndStickily(): void
    {
        $manager = FeatureManager::inMemory([
            'zero' => new FeatureFlag('zero', true, null, 0),
            'full' => new FeatureFlag('full', true, null, 100),
            'partial' => new FeatureFlag('partial', true, null, 35),
        ]);

        self::assertFalse($manager->isEnabled('zero', ['id' => 'u1']));
        self::assertTrue($manager->isEnabled('full'));
        self::assertFalse($manager->isEnabled('partial'));

        $first = $manager->isEnabled('partial', ['id' => 'user-42']);
        self::assertSame($first, $manager->isEnabled('partial', ['id' => 'user-42']));
        self::assertSame($this->bucket('partial:user-42') < 35, $first);

        $enabled = 0;
        $total = 4000;
        for ($i = 0; $i < $total; $i++) {
            if ($manager->isEnabled('partial', ['id' => 'user-' . $i])) {
                $enabled++;
            }
        }
        $ratio = $enabled / $total;
        self::assertGreaterThan(0.30, $ratio);
        self::assertLessThan(0.40, $ratio);
    }

    #[Test]
    public function itHonorsAllowAndDenyLists(): void
    {
        $manager = FeatureManager::inMemory([
            'locked' => new FeatureFlag('locked', true, null, 0, [], [], ['alice@example.com', 'tenant-1']),
            'open' => new FeatureFlag('open', true, null, 0, [], ['alice@example.com'], ['bob@example.com']),
            'both' => new FeatureFlag('both', true, null, 100, [], ['alice', 'bob'], ['alice']),
        ]);

        self::assertTrue($manager->isEnabled('open', ['email' => 'alice@example.com']));
        self::assertFalse($manager->isEnabled('open', ['email' => 'bob@example.com']));
        self::assertFalse($manager->isEnabled('open', ['email' => 'carol@example.com']));
        self::assertTrue($manager->isEnabled('open', ['user' => ['email' => 'alice@example.com']]));
        self::assertFalse($manager->isEnabled('locked', ['tenant' => 'tenant-1']));
        self::assertFalse($manager->isEnabled('locked', ['email' => 'alice@example.com']));
        self::assertFalse($manager->isEnabled('both', ['id' => 'alice']));
        self::assertTrue($manager->isEnabled('both', ['id' => 'bob']));
    }

    #[Test]
    public function itExtractsBucketKeysFromSupportedContextFields(): void
    {
        $base = $this->bucket('rollout:shared-key');
        $below = FeatureManager::inMemory(['rollout' => new FeatureFlag('rollout', true, null, $base)]);
        $above = FeatureManager::inMemory(['rollout' => new FeatureFlag('rollout', true, null, $base + 1)]);

        self::assertFalse($below->isEnabled('rollout', ['id' => 'shared-key']));
        self::assertTrue($above->isEnabled('rollout', ['id' => 'shared-key']));

        foreach (['id', 'user_id', 'userId', 'email', 'bucketKey'] as $field) {
            self::assertFalse($below->isEnabled('rollout', [$field => 'shared-key']));
            self::assertTrue($above->isEnabled('rollout', [$field => 'shared-key']));
        }

        self::assertTrue($above->isEnabled('rollout', ['user' => ['id' => 'shared-key']]));
        self::assertFalse($below->isEnabled('rollout', ['user' => ['email' => 'shared-key']]));

        $ignoredBucket = $this->bucket('rollout:ignored');
        self::assertSame(
            $ignoredBucket < $base + 1,
            $above->isEnabled('rollout', ['bucketKey' => 'ignored', 'id' => 'shared-key']),
        );
        self::assertSame(
            $ignoredBucket < $base,
            $below->isEnabled('rollout', ['bucketKey' => 'ignored', 'id' => 'shared-key']),
        );
    }

    #[Test]
    public function itSelectsWeightedVariantsDeterministically(): void
    {
        $flag = new FeatureFlag('color', true, null, 100, ['red' => 20, 'green' => 30, 'blue' => 50]);
        $manager = FeatureManager::inMemory(['color' => $flag]);

        $first = $manager->variant('color', ['id' => 'user-7']);
        self::assertSame($first, $manager->variant('color', ['id' => 'user-7']));
        self::assertContains($first, ['red', 'green', 'blue']);

        $counts = ['red' => 0, 'green' => 0, 'blue' => 0];
        $total = 5000;
        for ($i = 0; $i < $total; $i++) {
            $variant = $manager->variant('color', ['id' => 'user-' . $i]);
            self::assertArrayHasKey($variant, $counts);
            $counts[$variant]++;
        }
        self::assertGreaterThan(0.15, $counts['red'] / $total);
        self::assertLessThan(0.25, $counts['red'] / $total);
        self::assertGreaterThan(0.25, $counts['green'] / $total);
        self::assertLessThan(0.35, $counts['green'] / $total);
        self::assertGreaterThan(0.45, $counts['blue'] / $total);
        self::assertLessThan(0.55, $counts['blue'] / $total);
    }

    #[Test]
    public function itReturnsDefaultVariantWhenUnavailable(): void
    {
        $manager = FeatureManager::inMemory([
            'off' => new FeatureFlag('off', false, null, 100, ['a' => 100]),
            'plain' => new FeatureFlag('plain'),
            'partial' => new FeatureFlag('partial', true, null, 50, ['a' => 100]),
            'single' => new FeatureFlag('single', true, null, 100, ['only' => 100]),
            'vip' => new FeatureFlag('vip', true, null, 0, ['a' => 50, 'b' => 50], ['tenant-1']),
        ]);

        self::assertSame('fallback', $manager->variant('off', ['id' => 'u1'], 'fallback'));
        self::assertSame('fallback', $manager->variant('plain', ['id' => 'u1'], 'fallback'));
        self::assertSame('fallback', $manager->variant('unknown', ['id' => 'u1'], 'fallback'));
        self::assertSame('default', $manager->variant('partial'));
        self::assertContains($manager->variant('partial', ['id' => 'u1'], 'fallback'), ['a', 'fallback']);
        self::assertSame('only', $manager->variant('single'));
        self::assertSame('fallback', $manager->variant('vip', ['tenant' => 'tenant-1'], 'fallback'));
    }

    #[Test]
    public function itManagesFlagsThroughManager(): void
    {
        $manager = new FeatureManager(new InMemoryFeatureStore());
        $flag = new FeatureFlag('alpha', true);
        $manager->define($flag);

        self::assertTrue($manager->has('alpha'));
        self::assertEquals($flag, $manager->get('alpha'));
        self::assertSame(['alpha' => $flag], $manager->all());
        self::assertSame(['alpha' => $flag], $manager->active());

        $manager->define(new FeatureFlag('beta', false));
        self::assertSame(['alpha'], array_keys($manager->active()));

        $updated = new FeatureFlag('alpha', false);
        $manager->set($updated);
        self::assertEquals($updated, $manager->get('alpha'));
        self::assertSame([], $manager->active());

        $manager->forget('beta');
        self::assertFalse($manager->has('beta'));
        self::assertNull($manager->get('beta'));
        self::assertInstanceOf(InMemoryFeatureStore::class, $manager->store());
    }

    #[Test]
    public function itProvidesFeatureContextHelpers(): void
    {
        $context = new FeatureContext([
            'id' => 'u1',
            'email' => 'u@example.com',
            'tenant' => 't1',
            'user' => ['id' => 'nested', 'email' => 'nested@example.com'],
            'flag' => null,
        ]);

        self::assertSame('u1', $context->bucketKey());
        self::assertSame(['u1', 'nested', 'u@example.com', 'nested@example.com', 't1'], $context->identities());
        self::assertTrue($context->has('flag'));
        self::assertNull($context->get('flag'));
        self::assertSame('fallback', $context->get('missing', 'fallback'));
        self::assertArrayHasKey('id', $context->all());

        self::assertSame('nested', (new FeatureContext(['user' => ['id' => 'nested']]))->bucketKey());
        self::assertNull((new FeatureContext(['id' => '  ']))->bucketKey());
        self::assertSame('other', (new FeatureContext(['id' => 'object']))->get('fallback', 'other'));
    }
}
