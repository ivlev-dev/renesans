<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Webhooks\Exception\WebhookStoreException;
use Renesans\Webhooks\InMemoryWebhookDeliveryStore;
use Renesans\Webhooks\JsonFileWebhookDeliveryStore;
use Renesans\Webhooks\WebhookDeliveryRecord;
use Renesans\Webhooks\WebhookDeliveryStoreInterface;

final class WebhookDeliveryStoreTest extends TestCase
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
        $path = sys_get_temp_dir() . '/renesans-webhooks-dlq-' . bin2hex(random_bytes(8));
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

    private function record(string $id, int $nextAttemptAt, bool $terminal = false, int $attempts = 1, int $maxAttempts = 3): WebhookDeliveryRecord
    {
        return new WebhookDeliveryRecord(
            deliveryId: $id,
            webhookId: 'wh-1',
            endpointId: 'ep-1',
            event: 'user.created',
            payload: '{"id":"wh-1"}',
            attempts: $attempts,
            maxAttempts: $maxAttempts,
            nextAttemptAt: $nextAttemptAt,
            lastStatusCode: 500,
            lastError: 'HTTP 500',
            terminal: $terminal,
            createdAt: 100,
            updatedAt: 100,
            lastResponseSnippet: 'oops',
        );
    }

    #[Test]
    public function inMemoryDeliveryStoreIdempotentUpsertOrderingAndDueFiltering(): void
    {
        $this->exerciseDeliveryStore(new InMemoryWebhookDeliveryStore());
    }

    #[Test]
    public function jsonFileDeliveryStorePersistsWith0600(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/dlq/deliveries.json';
        $store = new JsonFileWebhookDeliveryStore($path);
        $this->exerciseDeliveryStore($store);

        self::assertFileExists($path);
        clearstatcache(true, $path);
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertSame([], glob($dir . '/dlq/*.tmp.*') ?: []);

        $reloaded = new JsonFileWebhookDeliveryStore($path);
        self::assertSame(2, $reloaded->count());
        self::assertNull($reloaded->find('delivery-a'));
        $record = $reloaded->find('delivery-b');
        self::assertNotNull($record);
        self::assertSame(1, $record->attempts);
        self::assertSame(500, $record->lastStatusCode);
        self::assertSame('HTTP 500', $record->lastError);
        self::assertSame('oops', $record->lastResponseSnippet);
        self::assertSame('{"id":"wh-1"}', $record->payload);
    }

    private function exerciseDeliveryStore(WebhookDeliveryStoreInterface $store): void
    {
        self::assertNull($store->find('missing'));
        self::assertSame(0, $store->count());
        self::assertSame([], $store->listFailed());
        self::assertFalse($store->deleteFailed('missing'));

        $a = $this->record('delivery-a', 130, false, 1);
        $b = $this->record('delivery-b', 110, false, 1);
        $c = $this->record('delivery-c', 100, true, 3);

        $store->save($a);
        $store->save($b);
        $store->save($c);

        self::assertSame(3, $store->count());
        self::assertSame(
            ['delivery-c', 'delivery-b', 'delivery-a'],
            array_map(static fn (WebhookDeliveryRecord $r): string => $r->deliveryId, $store->listFailed()),
        );
        self::assertSame(
            ['delivery-b', 'delivery-a'],
            array_map(static fn (WebhookDeliveryRecord $r): string => $r->deliveryId, $store->listDue(130)),
        );
        self::assertSame(
            ['delivery-b'],
            array_map(static fn (WebhookDeliveryRecord $r): string => $r->deliveryId, $store->listDue(130, 1)),
        );
        self::assertSame([], $store->listDue(130, 0));
        self::assertSame([], $store->listDue(99));

        // Upsert with the same deliveryId must not create a duplicate.
        $updated = $a->withAttempt(2, 160, 503, 'HTTP 503', false, 140, 'busy');
        $store->save($updated);
        self::assertSame(3, $store->count());
        $stored = $store->find('delivery-a');
        self::assertNotNull($stored);
        self::assertSame(2, $stored->attempts);
        self::assertSame(140, $stored->updatedAt);
        self::assertSame(503, $stored->lastStatusCode);

        self::assertTrue($store->deleteFailed('delivery-a'));
        self::assertFalse($store->deleteFailed('delivery-a'));
        self::assertSame(2, $store->count());
        self::assertSame(
            ['delivery-c', 'delivery-b'],
            array_map(static fn (WebhookDeliveryRecord $r): string => $r->deliveryId, $store->listFailed()),
        );
    }

    #[Test]
    public function rejectsNegativeLimit(): void
    {
        $store = new InMemoryWebhookDeliveryStore();

        $this->expectException(InvalidArgumentException::class);
        $store->listFailed(-1);
    }

    #[Test]
    public function recordRoundTripAndValidation(): void
    {
        $record = $this->record('delivery-a', 130);
        $restored = WebhookDeliveryRecord::fromArray($record->toArray());

        self::assertSame($record->toArray(), $restored->toArray());
        self::assertTrue($restored->isDue(130));
        self::assertFalse($restored->isDue(129));
        self::assertFalse($this->record('delivery-x', 100, true)->isDue(1000));

        $invalid = [
            ['attempts' => -1],
            ['attempts' => 4],
            ['max_attempts' => 0],
            ['last_status_code' => 999],
            ['last_error' => str_repeat('e', 2001)],
            ['payload' => ''],
            ['event' => ''],
            ['delivery_id' => ''],
            ['terminal' => 'yes'],
            ['last_error' => 12],
        ];

        foreach ($invalid as $override) {
            try {
                WebhookDeliveryRecord::fromArray(array_merge($record->toArray(), $override));
                self::fail('Expected invalid delivery record');
            } catch (InvalidArgumentException | \Renesans\Webhooks\Exception\WebhookException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function jsonFileDeliveryStoreRejectsCorruptFile(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/dlq.json';
        file_put_contents($path, 'not-json');
        $store = new JsonFileWebhookDeliveryStore($path);

        $this->expectException(WebhookStoreException::class);
        $store->listFailed();
    }
}
