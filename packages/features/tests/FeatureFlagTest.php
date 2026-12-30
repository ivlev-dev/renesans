<?php

declare(strict_types=1);

namespace Renesans\Features\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Features\FeatureFlag;
use Renesans\Features\InvalidFeatureFlagException;

final class FeatureFlagTest extends TestCase
{
    #[Test]
    public function itUsesDefaultsAndSerializes(): void
    {
        $flag = new FeatureFlag('new-ui');
        $array = $flag->toArray();

        self::assertSame('new-ui', $flag->name);
        self::assertTrue($flag->enabled);
        self::assertNull($flag->description);
        self::assertSame(100, $flag->rolloutPercentage);
        self::assertSame([], $flag->variants);
        self::assertSame([], $flag->allowList);
        self::assertSame([], $flag->denyList);
        self::assertSame([
            'name' => 'new-ui',
            'enabled' => true,
            'description' => null,
            'rolloutPercentage' => 100,
            'variants' => [],
            'allowList' => [],
            'denyList' => [],
        ], $array);

        self::assertEquals($flag, FeatureFlag::fromArray($array));
    }

    #[Test]
    public function itRoundTripsFullConfiguration(): void
    {
        $flag = new FeatureFlag(
            'checkout',
            true,
            'Checkout redesign',
            25,
            ['a' => 30, 'b' => 70],
            ['alice'],
            ['bob'],
        );

        self::assertEquals($flag, FeatureFlag::fromArray($flag->toArray()));
        self::assertEquals($flag, FeatureFlag::fromArray($flag->toArray() + ['unknown' => 'ignored']));
    }

    #[Test]
    public function itRejectsInvalidConstructionValues(): void
    {
        $cases = [
            static fn () => self::createFlag(['']),
            static fn () => self::createFlag(['   ']),
            static fn () => self::createFlag(['x', true, null, -1]),
            static fn () => self::createFlag(['x', true, null, 101]),
            static fn () => self::createFlag(['x', true, null, 100, ['a' => 50]]),
            static fn () => self::createFlag(['x', true, null, 100, ['a' => -10, 'b' => 110]]),
            static fn () => self::createFlag(['x', true, null, 100, ['' => 100]]),
            static fn () => self::createFlag(['x', true, null, 100, [], ['']]),
            static fn () => self::createFlag(['x', true, null, 100, [], [], ['']]),
            static fn () => self::createFlag(['x', true, null, 100, ['a' => '100']]),
            static fn () => self::createFlag(['x', true, null, 100, ['a' => 50.0, 'b' => 50.0]]),
            static fn () => self::createFlag(['x', true, null, 100, [], [123]]),
            static fn () => self::createFlag(['x', true, null, 100, [], [], [null]]),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Invalid flag must fail');
            } catch (InvalidFeatureFlagException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * @param list<mixed> $arguments
     */
    private static function createFlag(array $arguments): FeatureFlag
    {
        $flag = (new \ReflectionClass(FeatureFlag::class))->newInstanceArgs($arguments);

        return $flag;
    }

    #[Test]
    public function itRejectsInvalidArrayData(): void
    {
        $valid = [
            'name' => 'x',
            'enabled' => true,
            'description' => null,
            'rolloutPercentage' => 100,
            'variants' => [],
            'allowList' => [],
            'denyList' => [],
        ];
        $cases = [
            [],
            ['name' => 123] + $valid,
            ['enabled' => 'yes'] + $valid,
            ['description' => 123] + $valid,
            ['rolloutPercentage' => '50'] + $valid,
            ['variants' => 'bad'] + $valid,
            ['variants' => ['a' => '50']] + $valid,
            ['variants' => [1 => 100]] + $valid,
            ['allowList' => 'alice'] + $valid,
            ['denyList' => [123]] + $valid,
        ];

        foreach ($cases as $data) {
            try {
                FeatureFlag::fromArray($data);
                self::fail('Invalid array must fail');
            } catch (InvalidFeatureFlagException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
