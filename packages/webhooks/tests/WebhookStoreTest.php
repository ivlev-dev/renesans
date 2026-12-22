<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Webhooks\Exception\WebhookStoreException;
use Renesans\Webhooks\InMemoryWebhookStore;
use Renesans\Webhooks\JsonFileWebhookStore;
use Renesans\Webhooks\WebhookEndpoint;
use Renesans\Webhooks\WebhookSecret;
use Renesans\Webhooks\WebhookStoreInterface;

final class WebhookStoreTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            $this->remove($path);
        }

        $this->paths = [];
    }

    private function tempDir(): string
    {
        $path = sys_get_temp_dir() . '/renesans-webhooks-store-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    private function remove(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);

        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $this->remove($path . '/' . $entry);
            }
        }

        @rmdir($path);
    }

    /**
     * @param list<string> $events
     */
    private function endpoint(string $id, array $events = ['user.*'], bool $enabled = true): WebhookEndpoint
    {
        return new WebhookEndpoint(
            id: $id,
            url: 'https://example.com/' . $id,
            secret: WebhookSecret::generate(),
            events: $events,
            enabled: $enabled,
            headers: ['X-Hook' => $id],
            description: 'Endpoint ' . $id,
            createdAt: 100,
            updatedAt: 200,
        );
    }

    /**
     * @return iterable<string, array{0: callable(): WebhookStoreInterface}>
     */
    public static function storeFactories(): iterable
    {
        yield 'memory' => [static fn (): WebhookStoreInterface => new InMemoryWebhookStore()];
        yield 'in-memory' => [static fn (): WebhookStoreInterface => new InMemoryWebhookStore()];
    }

    #[Test]
    public function inMemoryStoreCrudAndEventFiltering(): void
    {
        $store = new InMemoryWebhookStore();
        $this->exerciseEndpointStore($store);
        $store->clear();
        self::assertCount(0, $store->list());
    }

    #[Test]
    public function jsonFileStoreCrudPermissionsAndPersistence(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/nested/endpoints.json';
        $store = new JsonFileWebhookStore($path);
        $this->exerciseEndpointStore($store);
        self::assertFileExists($path);
        clearstatcache(true, $path);
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertSame([], glob($dir . '/nested/*.tmp.*') ?: []);

        $reloaded = new JsonFileWebhookStore($path);
        $found = $reloaded->find('ep-b');
        self::assertNotNull($found);
        self::assertSame('https://example.com/ep-b', $found->url);
        self::assertSame(['X-Hook' => 'ep-b'], $found->headers);
        self::assertSame('Endpoint ep-b', $found->description);
        self::assertSame(['order.*', 'user.created'], $found->events);
        self::assertFalse($found->enabled);

        $raw = file_get_contents($path);
        self::assertIsString($raw);
        self::assertStringContainsString($found->secret->reveal(), $raw);

        $public = $found->toArray();
        self::assertStringNotContainsString($found->secret->reveal(), json_encode($public) ?: '');
    }

    private function exerciseEndpointStore(WebhookStoreInterface $store): void
    {
        $a = $this->endpoint('ep-a', ['user.*']);
        $b = $this->endpoint('ep-b', ['order.*', 'user.created'], false);
        $c = $this->endpoint('ep-c', ['*']);

        self::assertNull($store->find('missing'));
        self::assertSame([], $store->list());
        self::assertSame([], $store->listByEvent('user.created'));

        $store->save($c);
        $store->save($a);
        $store->save($b);

        self::assertSame(['ep-a', 'ep-b', 'ep-c'], array_map(static fn (WebhookEndpoint $e): string => $e->id, $store->list()));
        self::assertSame(['ep-a', 'ep-c'], array_map(static fn (WebhookEndpoint $e): string => $e->id, $store->listByEvent('user.created')));
        self::assertSame(['ep-c'], array_map(static fn (WebhookEndpoint $e): string => $e->id, $store->listByEvent('invoice.paid')));

        $disabled = $a->withEnabled(false, 300);
        $store->save($disabled);
        self::assertCount(3, $store->list());
        $disabledFound = $store->find('ep-a');
        self::assertNotNull($disabledFound);
        self::assertFalse($disabledFound->enabled);
        self::assertSame(300, $disabledFound->updatedAt);
        self::assertSame(['ep-c'], array_map(static fn (WebhookEndpoint $e): string => $e->id, $store->listByEvent('user.created')));

        self::assertTrue($store->delete('ep-a'));
        self::assertFalse($store->delete('ep-a'));
        self::assertNull($store->find('ep-a'));
        self::assertSame(['ep-b', 'ep-c'], array_map(static fn (WebhookEndpoint $e): string => $e->id, $store->list()));
    }

    #[Test]
    public function jsonFileStoreRejectsCorruptAndMalformedFiles(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/endpoints.json';
        file_put_contents($path, '{not json');
        $store = new JsonFileWebhookStore($path);

        try {
            $store->list();
            self::fail('Expected corrupt store exception');
        } catch (WebhookStoreException $error) {
            self::assertStringContainsString('Invalid JSON store', $error->getMessage());
        }

        file_put_contents($path, json_encode(['version' => 99, 'endpoints' => []]));
        try {
            $store->list();
            self::fail('Expected unsupported version exception');
        } catch (WebhookStoreException $error) {
            self::assertStringContainsString('version', $error->getMessage());
        }

        file_put_contents($path, json_encode(['version' => 1, 'endpoints' => [['id' => 'bad']]]));
        try {
            $store->list();
            self::fail('Expected invalid endpoint exception');
        } catch (WebhookStoreException $error) {
            self::assertStringContainsString('Invalid webhook endpoint', $error->getMessage());
        }

        $this->expectException(WebhookStoreException::class);
        new JsonFileWebhookStore('   ');
    }

    #[Test]
    public function rejectsInvalidEventNameWhenListing(): void
    {
        $store = new InMemoryWebhookStore();

        $this->expectException(\Renesans\Webhooks\Exception\InvalidWebhookEndpointException::class);
        $store->listByEvent('');
    }
}
