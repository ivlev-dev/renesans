<?php

declare(strict_types=1);

namespace Renesans\Features\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Features\ArrayFeatureStore;
use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureStoreException;
use Renesans\Features\InMemoryFeatureStore;
use Renesans\Features\JsonFileFeatureStore;

final class StoresTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/renesans-features-' . bin2hex(random_bytes(6));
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
    public function itStoresFlagsInMemory(): void
    {
        $store = new InMemoryFeatureStore();
        $flag = new FeatureFlag('alpha');

        self::assertNull($store->get('alpha'));
        self::assertSame([], $store->all());

        $store->set($flag);
        self::assertEquals($flag, $store->get('alpha'));
        self::assertSame(['alpha' => $flag], $store->all());

        $store->set(new FeatureFlag('beta', false));
        self::assertCount(2, $store->all());

        $store->delete('alpha');
        self::assertNull($store->get('alpha'));
        self::assertSame(['beta'], array_keys($store->all()));

        $seeded = new InMemoryFeatureStore(['seeded' => new FeatureFlag('seeded')]);
        self::assertNotNull($seeded->get('seeded'));
    }

    #[Test]
    public function itHydratesArrayDefinitions(): void
    {
        $store = new ArrayFeatureStore([
            'bool_on' => true,
            'bool_off' => false,
            'rollout' => 25,
            'config' => [
                'description' => 'Configured',
                'rolloutPercentage' => 50,
                'variants' => ['a' => 100],
                'allowList' => ['alice'],
                'denyList' => ['bob'],
            ],
            'explicit' => ['name' => 'explicit', 'enabled' => false],
            'object' => new FeatureFlag('object', true),
        ]);

        self::assertTrue($store->get('bool_on')?->enabled);
        self::assertFalse($store->get('bool_off')?->enabled);
        self::assertSame(25, $store->get('rollout')?->rolloutPercentage);
        self::assertSame('config', $store->get('config')?->name);
        self::assertSame('Configured', $store->get('config')?->description);
        self::assertSame(50, $store->get('config')?->rolloutPercentage);
        self::assertSame(['a' => 100], $store->get('config')?->variants);
        self::assertSame(['alice'], $store->get('config')?->allowList);
        self::assertSame(['bob'], $store->get('config')?->denyList);
        self::assertFalse($store->get('explicit')?->enabled);
        self::assertTrue($store->get('object')?->enabled);

        $store->set(new FeatureFlag('added'));
        self::assertTrue($store->get('added')?->enabled);
        $store->delete('bool_on');
        self::assertNull($store->get('bool_on'));
        self::assertNull($store->get('missing'));
    }

    #[Test]
    public function itPersistsFlagsInJsonFile(): void
    {
        $path = $this->dir . '/flags.json';
        $store = new JsonFileFeatureStore($path);

        self::assertSame([], $store->all());
        self::assertNull($store->get('alpha'));

        $first = new FeatureFlag('alpha', true, 'First', 20, ['a' => 50, 'b' => 50], ['alice'], ['bob']);
        $second = new FeatureFlag('beta', false);
        $store->set($first);
        $store->set($second);

        $reloaded = new JsonFileFeatureStore($path);
        self::assertEquals($first, $reloaded->get('alpha'));
        self::assertEquals($second, $reloaded->get('beta'));
        self::assertCount(2, $reloaded->all());

        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('flags', $decoded);
        self::assertIsArray($decoded['flags']);
        self::assertArrayHasKey('alpha', $decoded['flags']);

        $reloaded->set(new FeatureFlag('alpha', false));
        self::assertFalse((new JsonFileFeatureStore($path))->get('alpha')?->enabled);

        $reloaded->delete('beta');
        self::assertNull((new JsonFileFeatureStore($path))->get('beta'));
        self::assertSame([], glob($this->dir . '/.features-*') ?: []);
    }

    #[Test]
    public function itRejectsCorruptStoreFiles(): void
    {
        $cases = [
            'broken' => '{bad',
            'no-flags' => '{"items": {}}',
            'flags-scalar' => '{"flags": "bad"}',
            'entry-scalar' => '{"flags": {"alpha": 123}}',
            'entry-invalid' => '{"flags": {"alpha": {"name": 123}}}',
            'name-mismatch' => '{"flags": {"alpha": {"name": "beta", "enabled": true}}}',
        ];

        foreach ($cases as $name => $contents) {
            $path = $this->dir . '/' . $name . '.json';
            file_put_contents($path, $contents);
            try {
                (new JsonFileFeatureStore($path))->all();
                self::fail('Corrupt store must fail: ' . $name);
            } catch (FeatureStoreException) {
                self::assertTrue(true);
            }
        }

        $empty = $this->dir . '/empty.json';
        file_put_contents($empty, "  \n");
        self::assertSame([], (new JsonFileFeatureStore($empty))->all());
    }

    #[Test]
    public function itFailsWhenDirectoryIsNotWritableOrMissing(): void
    {
        $store = new JsonFileFeatureStore($this->dir . '/missing/flags.json');

        $this->expectException(FeatureStoreException::class);
        $store->set(new FeatureFlag('alpha'));
    }
}
