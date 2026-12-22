<?php

declare(strict_types=1);

namespace Renesans\Features\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Features\FeatureContext;
use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureManager;
use Renesans\Features\InMemoryFeatureStore;
use Renesans\Features\JsonFileFeatureStore;

final class CacheAndContextTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/renesans-features-opt-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($this->dir);
        }
    }

    #[Test]
    public function itInvalidatesManagerCachesWhenFlagIsReplaced(): void
    {
        $manager = new FeatureManager(new InMemoryFeatureStore());
        $manager->define(new FeatureFlag('checkout', true, null, 100, ['a' => 100], ['alice']));

        self::assertTrue($manager->isEnabled('checkout', ['id' => 'alice']));
        self::assertSame('a', $manager->variant('checkout', ['id' => 'alice']));

        $manager->set(new FeatureFlag('checkout', true, null, 100, ['b' => 100], [], ['alice']));

        self::assertFalse($manager->isEnabled('checkout', ['id' => 'alice']));
        self::assertTrue($manager->isEnabled('checkout', ['id' => 'bob']));
        self::assertSame('b', $manager->variant('checkout', ['id' => 'bob']));
    }

    #[Test]
    public function itDeduplicatesNumericIdentityStrings(): void
    {
        $context = new FeatureContext([
            'id' => '123',
            'email' => '0123',
            'user' => ['id' => '123', 'tenant' => '123'],
        ]);

        self::assertSame(['123', '0123'], $context->identities());
    }

    #[Test]
    public function itReloadsJsonStoreWhenExternalFileChangesAndUpdatesOwnCache(): void
    {
        $path = $this->dir . '/flags.json';
        $store = new JsonFileFeatureStore($path);

        $store->set(new FeatureFlag('alpha', true, 'Alpha'));
        $flag = $store->get('alpha');
        self::assertNotNull($flag);
        self::assertTrue($flag->enabled);
        self::assertSame('Alpha', $flag->description);

        $store->set(new FeatureFlag('alpha', false, 'Beta'));
        $flag = $store->get('alpha');
        self::assertNotNull($flag);
        self::assertFalse($flag->enabled);
        self::assertSame('Beta', $flag->description);

        $writer = new JsonFileFeatureStore($path);
        $writer->set(new FeatureFlag('alpha', true, 'Changed externally with longer description'));

        $reloaded = $store->get('alpha');
        self::assertNotNull($reloaded);
        self::assertTrue($reloaded->enabled);
        self::assertSame('Changed externally with longer description', $reloaded->description);

        $store->delete('alpha');
        self::assertNull($store->get('alpha'));
        self::assertSame([], $store->all());
    }
}
