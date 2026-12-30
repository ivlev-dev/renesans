<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Message\Response;
use Renesans\Webhooks\Exception\WebhookStoreException;
use Renesans\Webhooks\InMemoryWebhookStore;
use Renesans\Webhooks\JsonFileWebhookDeliveryStore;
use Renesans\Webhooks\JsonFileWebhookReplayStore;
use Renesans\Webhooks\JsonFileWebhookStore;
use Renesans\Webhooks\SafeWebhookHttpClientInterface;
use Renesans\Webhooks\SafeWebhookUrlPolicy;
use Renesans\Webhooks\WebhookDeliveryJob;
use Renesans\Webhooks\WebhookDeliveryPolicy;
use Renesans\Webhooks\WebhookDeliveryRecord;
use Renesans\Webhooks\WebhookDispatcher;
use Renesans\Webhooks\WebhookEndpoint;
use Renesans\Webhooks\WebhookSecret;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class JournalStoreTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            $this->remove($path);
        }

        $this->paths = [];
        Loop::reset();
    }

    private function tempDir(): string
    {
        $path = sys_get_temp_dir() . '/renesans-webhooks-journal-' . bin2hex(random_bytes(8));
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

    private function record(string $id, int $updatedAt = 100, bool $terminal = false, int $nextAttemptAt = 100): WebhookDeliveryRecord
    {
        return new WebhookDeliveryRecord(
            deliveryId: $id,
            webhookId: 'wh-1',
            endpointId: 'ep-1',
            event: 'user.created',
            payload: '{"id":"wh-1","n":"' . $id . '"}',
            attempts: 1,
            maxAttempts: 3,
            nextAttemptAt: $nextAttemptAt,
            lastStatusCode: 500,
            lastError: 'HTTP 500',
            terminal: $terminal,
            createdAt: 90,
            updatedAt: $updatedAt,
            lastResponseSnippet: 'oops',
        );
    }

    private function endpoint(string $id, int $updatedAt = 100): WebhookEndpoint
    {
        return new WebhookEndpoint(
            id: $id,
            url: 'https://example.com/' . $id,
            secret: new WebhookSecret(str_repeat('s', 32)),
            events: ['user.*'],
            enabled: true,
            headers: ['X-Hook' => $id],
            description: 'Endpoint ' . $id,
            createdAt: 90,
            updatedAt: $updatedAt,
        );
    }

    private function lineCount(string $path): int
    {
        $raw = file_get_contents($path);
        self::assertIsString($raw);

        return $raw === '' ? 0 : substr_count($raw, "\n");
    }

    #[Test]
    public function migratesLegacyJsonDeliveryFileAndAppendsWithoutFullRewrite(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/deliveries.json';
        $legacy = $this->record('legacy-a', 100, false, 110);
        file_put_contents(
            $path,
            json_encode(['version' => 1, 'deliveries' => [$legacy->toArray()]], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n",
        );

        $store = new JsonFileWebhookDeliveryStore($path);
        $migrated = $store->find('legacy-a');
        self::assertNotNull($migrated);
        self::assertSame($legacy->toArray(), $migrated->toArray());
        $rawAfterMigration = file_get_contents($path);
        self::assertIsString($rawAfterMigration);
        self::assertStringContainsString('"op":"meta"', $rawAfterMigration);
        self::assertStringContainsString('"op":"put"', $rawAfterMigration);
        self::assertStringNotContainsString('"version":1', $rawAfterMigration);

        clearstatcache(true, $path);
        $inodeBefore = fileinode($path);
        $sizeBefore = filesize($path);
        $prefix = $rawAfterMigration;

        $updated = $this->record('legacy-a', 130, false, 160);
        $store->save($updated);

        clearstatcache(true, $path);
        self::assertSame($inodeBefore, fileinode($path));
        $rawAfterSave = file_get_contents($path);
        self::assertIsString($rawAfterSave);
        self::assertStringStartsWith($prefix, $rawAfterSave);
        $delta = filesize($path) - (int) $sizeBefore;
        self::assertGreaterThan(0, $delta);
        self::assertLessThan(2048, $delta);
        self::assertSame($updated->toArray(), (new JsonFileWebhookDeliveryStore($path))->find('legacy-a')?->toArray());
    }

    #[Test]
    public function migratesLegacyEndpointFileAndPreservesSecret(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/endpoints.json';
        $endpoint = $this->endpoint('ep-legacy');
        file_put_contents(
            $path,
            json_encode(['version' => 1, 'endpoints' => [$endpoint->toArray(true)]], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
        );

        $store = new JsonFileWebhookStore($path);
        $found = $store->find('ep-legacy');
        self::assertNotNull($found);
        self::assertSame($endpoint->secret->reveal(), $found->secret->reveal());
        $raw = file_get_contents($path);
        self::assertIsString($raw);
        self::assertStringContainsString('"op":"meta"', $raw);
        self::assertStringContainsString($endpoint->secret->reveal(), $raw);

        clearstatcache(true, $path);
        $inode = fileinode($path);
        $prefix = $raw;
        $store->save($endpoint->withEnabled(false, 200));
        clearstatcache(true, $path);
        self::assertSame($inode, fileinode($path));
        self::assertStringStartsWith($prefix, (string) file_get_contents($path));
        self::assertFalse((new JsonFileWebhookStore($path))->find('ep-legacy')?->enabled);
    }

    #[Test]
    public function jsonEntryStoreAndDeliveryStoreAppendPerChangeNotPerRecord(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/deliveries.json';
        $store = new JsonFileWebhookDeliveryStore($path, terminalRetentionSeconds: null, compactAfterOps: 10000);

        for ($i = 0; $i < 150; $i++) {
            $store->save($this->record('d-' . $i, 100, false, 100));
        }

        self::assertSame(151, $this->lineCount($path));
        clearstatcache(true, $path);
        $inode = fileinode($path);
        $prefix = (string) file_get_contents($path);
        if ($prefix === '') {
            self::fail('Expected non-empty journal prefix');
        }
        $sizeBefore = (int) filesize($path);

        $store->save($this->record('d-75', 200, false, 250));

        clearstatcache(true, $path);
        self::assertSame($inode, fileinode($path));
        self::assertSame(152, $this->lineCount($path));
        $raw = (string) file_get_contents($path);
        self::assertStringStartsWith($prefix, $raw);
        self::assertLessThan(2048, (int) filesize($path) - $sizeBefore);
        self::assertSame(150, (new JsonFileWebhookDeliveryStore($path))->count());
        self::assertSame(200, $store->find('d-75')?->updatedAt);
    }

    #[Test]
    public function compactionBoundsJournalAndRemovesTombstones(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/deliveries.json';
        $store = new JsonFileWebhookDeliveryStore($path, terminalRetentionSeconds: null, compactAfterOps: 5);

        $store->save($this->record('d-1', 100, false, 100));
        $store->save($this->record('d-2', 100, false, 100));

        for ($i = 1; $i <= 12; $i++) {
            $store->save($this->record('d-1', 100 + $i, false, 100 + $i));
        }

        self::assertLessThanOrEqual(6, $this->lineCount($path));
        self::assertSame(2, (new JsonFileWebhookDeliveryStore($path))->count());
        self::assertSame(112, (new JsonFileWebhookDeliveryStore($path))->find('d-1')?->updatedAt);

        $store->deleteFailed('d-2');
        self::assertLessThanOrEqual(5, $this->lineCount($path));

        $store->compact();
        $raw = (string) file_get_contents($path);
        self::assertSame(2, $this->lineCount($path));
        self::assertStringContainsString('"id":"d-1"', $raw);
        self::assertStringNotContainsString('"id":"d-2"', $raw);
        self::assertSame([], glob($dir . '/*.tmp.*') ?: []);
    }

    #[Test]
    public function corruptJournalThrowsAndPartialTailIsRepaired(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/deliveries.json';
        $store = new JsonFileWebhookDeliveryStore($path);
        $store->save($this->record('ok-1', 100, false, 100));

        $raw = (string) file_get_contents($path);
        file_put_contents($path, $raw . "not-json\n");
        $corrupt = new JsonFileWebhookDeliveryStore($path);

        try {
            $corrupt->listFailed();
            self::fail('Expected corrupt journal exception');
        } catch (WebhookStoreException $error) {
            self::assertStringContainsString('Corrupt webhook deliveries journal', $error->getMessage());
        }

        file_put_contents($path, $raw . '{"op":"put","id":"partial"');
        $recovered = new JsonFileWebhookDeliveryStore($path);
        self::assertNotNull($recovered->find('ok-1'));
        self::assertNull($recovered->find('partial'));
        $recovered->save($this->record('ok-2', 110, false, 110));
        $repaired = (new JsonFileWebhookDeliveryStore($path))->listFailed();
        self::assertCount(2, $repaired);
        self::assertNotNull($recovered->find('ok-2'));
        self::assertStringContainsString('ok-2', (string) file_get_contents($path));
    }

    #[Test]
    public function defaultRetentionAndMaxRecordsBoundDlqWithExplicitOptOut(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/deliveries.json';
        $store = new JsonFileWebhookDeliveryStore($path);
        $store->save($this->record('old-terminal', 100, true, 0));
        $store->save($this->record('old-active', 100, false, 100));
        $store->save($this->record(
            'fresh',
            100 + JsonFileWebhookDeliveryStore::DEFAULT_TERMINAL_RETENTION_SECONDS + 1,
            false,
            100,
        ));

        self::assertNull($store->find('old-terminal'));
        self::assertNotNull($store->find('old-active'));
        self::assertNotNull($store->find('fresh'));

        $limitedPath = $dir . '/limited.json';
        $limited = new JsonFileWebhookDeliveryStore($limitedPath, maxRecords: 2, terminalRetentionSeconds: null);
        $limited->save($this->record('a-terminal', 100, true, 0));
        $limited->save($this->record('b-active', 110, false, 110));
        $limited->save($this->record('c-active', 120, false, 120));
        self::assertSame(2, $limited->count());
        self::assertNull($limited->find('a-terminal'));
        $limited->save($this->record('d-active', 130, false, 130));
        self::assertSame(2, $limited->count());
        self::assertNull($limited->find('b-active'));

        $unboundedPath = $dir . '/unbounded.json';
        $unbounded = new JsonFileWebhookDeliveryStore($unboundedPath, maxRecords: null, terminalRetentionSeconds: null);
        $unbounded->save($this->record('t-old', 100, true, 0));
        $unbounded->save($this->record('t-new', 100 + JsonFileWebhookDeliveryStore::DEFAULT_TERMINAL_RETENTION_SECONDS + 1, true, 0));
        self::assertSame(2, $unbounded->count());
    }

    #[Test]
    public function jsonReplayStoreMigratesPersistsExpiresBoundsAndCompacts(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/replay.json';
        file_put_contents(
            $path,
            json_encode(['version' => 1, 'seen' => ['legacy-evt' => 1000]], JSON_THROW_ON_ERROR),
        );

        $store = new JsonFileWebhookReplayStore($path, maxEntries: 2, compactAfterOps: 5);
        self::assertFalse($store->remember('legacy-evt', 900, 100));
        self::assertTrue($store->remember('legacy-evt', 1001, 100));
        self::assertFalse($store->remember('legacy-evt', 1002, 100));
        self::assertTrue($store->remember('evt-2', 1002, 100));
        self::assertTrue($store->remember('evt-3', 1003, 100));
        self::assertFalse($store->remember('evt-2', 1004, 100));
        self::assertFalse((new JsonFileWebhookReplayStore($path, maxEntries: 2))->remember('evt-3', 1005, 100));

        $raw = (string) file_get_contents($path);
        self::assertStringContainsString('"op":"meta"', $raw);
        self::assertLessThanOrEqual(5, $this->lineCount($path));

        $store->compact();
        self::assertLessThanOrEqual(3, $this->lineCount($path));
        self::assertSame([], glob($dir . '/*.tmp.*') ?: []);

        file_put_contents($path, "{\"op\":\"meta\",\"format\":1,\"type\":\"replay\"}\n{\"op\":\"put\",\"id\":\"x\",\"value\":\"bad\"}\n");
        $this->expectException(WebhookStoreException::class);
        (new JsonFileWebhookReplayStore($path))->remember('x', 1, 1);
    }

    #[Test]
    public function jsonEndpointStoreCompactsAndEnforcesMaxEndpoints(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/endpoints.json';
        $store = new JsonFileWebhookStore($path, maxEndpoints: 2, compactAfterOps: 4);
        $store->save($this->endpoint('ep-a', 100));
        $store->save($this->endpoint('ep-b', 100));

        for ($i = 1; $i <= 8; $i++) {
            $store->save($this->endpoint('ep-a', 100 + $i));
        }

        self::assertLessThanOrEqual(4, $this->lineCount($path));
        self::assertSame(2, count($store->list()));

        $store->save($this->endpoint('ep-c', 100));
        self::assertSame(2, count($store->list()));
        self::assertNull($store->find('ep-b'));
        self::assertNotNull($store->find('ep-a'));
        self::assertSame(108, $store->find('ep-a')->updatedAt);
        self::assertNotNull($store->find('ep-c'));
    }

    #[Test]
    public function concurrentProcessesAppendWithoutLostUpdates(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/deliveries.json';
        $worker = $dir . '/worker.php';
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $script = '<?php' . "\n"
            . 'declare(strict_types=1);' . "\n"
            . 'require ' . var_export($autoload, true) . ';' . "\n"
            . '$path = $argv[1];' . "\n"
            . '$prefix = $argv[2];' . "\n"
            . '$store = new \\Renesans\\Webhooks\\JsonFileWebhookDeliveryStore($path, null, null, 100000);' . "\n"
            . 'for ($i = 0; $i < 20; $i++) {' . "\n"
            . '    $store->save(new \\Renesans\\Webhooks\\WebhookDeliveryRecord(' . "\n"
            . '        deliveryId: $prefix . "-" . $i,' . "\n"
            . '        webhookId: "wh-" . $prefix,' . "\n"
            . '        endpointId: "ep-1",' . "\n"
            . '        event: "user.created",' . "\n"
            . '        payload: "{\"id\":\"payload\"}",' . "\n"
            . '        attempts: 1,' . "\n"
            . '        maxAttempts: 3,' . "\n"
            . '        nextAttemptAt: 100,' . "\n"
            . '        lastStatusCode: 500,' . "\n"
            . '        lastError: "HTTP 500",' . "\n"
            . '        terminal: false,' . "\n"
            . '        createdAt: 90,' . "\n"
            . '        updatedAt: 100,' . "\n"
            . '    ));' . "\n"
            . '}' . "\n"
            . 'exit(0);' . "\n";
        file_put_contents($worker, $script);
        $processes = [];

        foreach (['a', 'b'] as $prefix) {
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $pipes = [];
            $process = proc_open([PHP_BINARY, $worker, $path, $prefix], $descriptors, $pipes);
            self::assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = ['process' => $process, 'pipes' => $pipes];
        }

        foreach ($processes as $entry) {
            $stdout = stream_get_contents($entry['pipes'][1]);
            $stderr = stream_get_contents($entry['pipes'][2]);
            fclose($entry['pipes'][1]);
            fclose($entry['pipes'][2]);
            $status = proc_close($entry['process']);
            self::assertSame(0, $status, (string) $stdout . (string) $stderr);
        }

        $store = new JsonFileWebhookDeliveryStore($path);
        self::assertSame(40, $store->count());
        self::assertNotNull($store->find('a-0'));
        self::assertNotNull($store->find('a-19'));
        self::assertNotNull($store->find('b-0'));
        self::assertNotNull($store->find('b-19'));
        self::assertSame(41, $this->lineCount($path));
    }

    #[Test]
    public function jsonDeliveryStoreSupportsConcurrentDeliverJobAndRetry(): void
    {
        $loop = new EventLoop();
        Loop::set($loop);
        $dir = $this->tempDir();
        $path = $dir . '/deliveries.json';
        $endpoint = $this->endpoint('ep-1');
        $endpointStore = new InMemoryWebhookStore();
        $endpointStore->save($endpoint);
        $http = new class () implements SafeWebhookHttpClientInterface {
            public int $calls = 0;

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->calls++;
                delay(0.05);

                return new Response(200, [], 'ok');
            }
        };
        $dispatcherA = new WebhookDispatcher(
            $endpointStore,
            new JsonFileWebhookDeliveryStore($path),
            $http,
            policy: new WebhookDeliveryPolicy(maxAttempts: 3),
            urlPolicy: new SafeWebhookUrlPolicy(allowPrivate: true, resolveDns: false),
            clock: static fn (): int => 1700000000,
        );
        $dispatcherB = new WebhookDispatcher(
            $endpointStore,
            new JsonFileWebhookDeliveryStore($path),
            $http,
            policy: new WebhookDeliveryPolicy(maxAttempts: 3),
            urlPolicy: new SafeWebhookUrlPolicy(allowPrivate: true, resolveDns: false),
            clock: static fn (): int => 1700000000,
        );
        $job = new WebhookDeliveryJob(
            deliveryId: 'json-race',
            webhookId: 'wh-race',
            endpointId: 'ep-1',
            event: 'user.created',
            payload: '{"id":"wh-race"}',
            maxAttempts: 3,
            createdAt: 1700000000,
        );
        $results = [];
        async(static function () use ($dispatcherA, $job, &$results): void {
            $results[] = $dispatcherA->deliverJob($job);
        });
        async(static function () use ($dispatcherB, $job, &$results): void {
            $results[] = $dispatcherB->deliverJob($job);
        });

        $deadline = hrtime(true) + 2_000_000_000;
        while (!$loop->isIdle()) {
            if (hrtime(true) >= $deadline) {
                self::fail('Event loop did not become idle');
            }
            $loop->runOnce(Duration::fromNanoseconds(20_000_000));
        }

        self::assertSame(1, $http->calls);
        self::assertCount(2, $results);
        self::assertSame(1, count(array_filter($results, static fn ($result): bool => $result->success)));
        $store = new JsonFileWebhookDeliveryStore($path);
        self::assertSame(0, $store->count());

        $retryPath = $dir . '/retry.json';
        $retryStore = new JsonFileWebhookDeliveryStore($retryPath);
        $retryStore->save($this->record('retry-race', 100, false, 100));
        $http->calls = 0;
        $retryA = new WebhookDispatcher(
            $endpointStore,
            new JsonFileWebhookDeliveryStore($retryPath),
            $http,
            policy: new WebhookDeliveryPolicy(maxAttempts: 3),
            urlPolicy: new SafeWebhookUrlPolicy(allowPrivate: true, resolveDns: false),
            clock: static fn (): int => 100,
        );
        $retryB = new WebhookDispatcher(
            $endpointStore,
            new JsonFileWebhookDeliveryStore($retryPath),
            $http,
            policy: new WebhookDeliveryPolicy(maxAttempts: 3),
            urlPolicy: new SafeWebhookUrlPolicy(allowPrivate: true, resolveDns: false),
            clock: static fn (): int => 100,
        );
        $retryResults = [];
        async(static function () use ($retryA, &$retryResults): void {
            $retryResults = array_merge($retryResults, $retryA->retryFailed(100));
        });
        async(static function () use ($retryB, &$retryResults): void {
            $retryResults = array_merge($retryResults, $retryB->retryFailed(100));
        });

        $deadline = hrtime(true) + 2_000_000_000;
        $isIdle = new \ReflectionMethod($loop, 'isIdle');
        while ($isIdle->invoke($loop) !== true) {
            if (hrtime(true) >= $deadline) {
                self::fail('Event loop did not become idle');
            }
            $loop->runOnce(Duration::fromNanoseconds(20_000_000));
        }

        self::assertSame(1, $http->calls);
        self::assertCount(1, $retryResults);
        self::assertSame(0, (new JsonFileWebhookDeliveryStore($retryPath))->count());
    }
}
