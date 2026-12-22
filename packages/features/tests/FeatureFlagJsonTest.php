<?php

declare(strict_types=1);

namespace Renesans\Features\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureStoreException;
use Renesans\Features\Internal\FeatureFlagJson;
use Renesans\Features\Tests\Support\RuntimeTestCase;

final class FeatureFlagJsonTest extends RuntimeTestCase
{
    #[Test]
    public function itEncodesAndDecodesFullFlags(): void
    {
        $flag = new FeatureFlag(
            'checkout-v2',
            true,
            'Новый / checkout "v2"',
            25,
            ['control' => 40, 'new' => 60],
            ['alice@example.com'],
            ['bob@example.com'],
        );

        $json = FeatureFlagJson::encode($flag);
        $decoded = FeatureFlagJson::decode($json);

        self::assertEquals($flag, $decoded);
        self::assertStringContainsString('Новый / checkout', $json);
        self::assertStringNotContainsString('\/', $json);
    }

    #[Test]
    public function itEncodesAndDecodesDatabaseConfigWithoutIdentityColumns(): void
    {
        $flag = new FeatureFlag('alpha', false, 'Alpha', 10, ['a' => 100], ['alice'], ['bob']);

        $config = FeatureFlagJson::encodeConfig($flag);
        $decoded = json_decode($config, true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);
        self::assertArrayNotHasKey('name', $decoded);
        self::assertArrayNotHasKey('enabled', $decoded);
        self::assertSame('Alpha', $decoded['description']);
        self::assertSame(10, $decoded['rolloutPercentage']);
        self::assertEquals($flag, FeatureFlagJson::decodeConfig('alpha', false, $config));
    }

    #[Test]
    public function itRejectsCorruptOrUnexpectedJson(): void
    {
        $cases = [
            'broken' => '{bad',
            'scalar' => '123',
            'array' => '[]',
            'invalid-flag' => '{"name": 123}',
            'missing-name' => '{"enabled": true}',
        ];

        foreach ($cases as $name => $json) {
            try {
                FeatureFlagJson::decode($json);
                self::fail('Expected invalid JSON payload to fail: ' . $name);
            } catch (FeatureStoreException) {
                self::addToAssertionCount(1);
            }
        }

        try {
            FeatureFlagJson::decode('{"name":"alpha","enabled":true}', 'beta');
            self::fail('Expected name mismatch to fail');
        } catch (FeatureStoreException $error) {
            self::assertStringContainsString('mismatch', $error->getMessage());
        }

        try {
            FeatureFlagJson::decodeConfig('alpha', true, '{"description":123}');
            self::fail('Expected invalid config to fail');
        } catch (FeatureStoreException) {
            self::addToAssertionCount(1);
        }

        try {
            FeatureFlagJson::decodeConfig('alpha', true, '["x"]');
            self::fail('Expected list config to fail');
        } catch (FeatureStoreException) {
            self::addToAssertionCount(1);
        }
    }
}
