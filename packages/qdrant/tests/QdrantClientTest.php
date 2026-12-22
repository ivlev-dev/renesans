<?php

declare(strict_types=1);

namespace Renesans\Qdrant\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Qdrant\Exception\ConnectionException;
use Renesans\Qdrant\Exception\QdrantException;
use Renesans\Qdrant\QdrantClient;
use Renesans\Testing\ServiceAvailability;

final class QdrantClientTest extends TestCase
{
    /** @var list<string> */
    private array $collections = [];

    private ?QdrantClient $client = null;

    protected function tearDown(): void
    {
        if ($this->client !== null) {
            foreach ($this->collections as $collection) {
                try {
                    $this->client->deleteCollection($collection);
                } catch (\Throwable) {
                }
            }

            $this->client->close();
            $this->client = null;
        }

        $this->collections = [];
    }

    /**
     * @param array<string, mixed> $points
     * @return array<array-key, mixed>
     */
    private function onlyPoint(array $points): array
    {
        self::assertCount(1, $points);

        foreach ($points as $point) {
            self::assertIsArray($point);

            return $point;
        }

        self::fail('Expected one point');
    }

    private function createClient(): QdrantClient
    {
        $url = getenv('QDRANT_URL');
        $baseUrl = is_string($url) && $url !== '' ? $url : 'http://qdrant:6333';

        $this->client = new QdrantClient(
            $baseUrl,
            null,
            null,
            new HttpClientOptions(
                connectTimeout: 3.0,
                requestTimeout: 3.0,
                idleTimeout: 3.0,
            ),
            true,
        );

        return $this->client;
    }

    private function uniqueCollection(string $prefix = 'renesans_test_'): string
    {
        $name = $prefix . bin2hex(random_bytes(8));
        $this->collections[] = $name;

        return $name;
    }

    #[Test]
    public function listsAndChecksCollections(): void
    {
        ServiceAvailability::requireQdrant($this);
        $client = $this->createClient();
        $name = $this->uniqueCollection();

        $this->assertTrue($client->createCollection($name, 4));

        $list = $client->listCollections();
        $names = array_map(static fn (array $item): string => (string) ($item['name'] ?? ''), $list);
        $this->assertContains($name, $names);

        $this->assertTrue($client->collectionExists($name));
        $this->assertFalse($client->collectionExists($name . '_missing'));

        $info = $client->getCollection($name);
        $this->assertSame('green', $info['status'] ?? null);
        $vectors = $info['config']['params']['vectors'] ?? null;
        $this->assertIsArray($vectors);
        $this->assertSame(4, $vectors['size'] ?? null);
        $this->assertSame('Cosine', $vectors['distance'] ?? null);
    }

    #[Test]
    public function createsWithCustomOptionsAndDeletesCollection(): void
    {
        ServiceAvailability::requireQdrant($this);
        $client = $this->createClient();
        $name = $this->uniqueCollection('renesans_opts_');

        $created = $client->createCollection($name, 4, 'Dot', [
            'on_disk' => false,
            'shard_number' => 1,
        ]);
        $this->assertTrue($created);

        $info = $client->getCollection($name);
        $this->assertSame(4, $info['config']['params']['vectors']['size'] ?? null);
        $this->assertSame('Dot', $info['config']['params']['vectors']['distance'] ?? null);

        $this->assertTrue($client->deleteCollection($name));
        $this->assertFalse($client->collectionExists($name));
        $this->collections = array_values(array_filter(
            $this->collections,
            static fn (string $item): bool => $item !== $name,
        ));
    }

    #[Test]
    public function upsertsRetrievesSearchesScrollsAndManagesPayloads(): void
    {
        ServiceAvailability::requireQdrant($this);
        $client = $this->createClient();
        $name = $this->uniqueCollection();

        $this->assertTrue($client->createCollection($name, 4));

        $upsert = $client->upsert($name, [
            ['id' => 1, 'vector' => [1.0, 0.0, 0.0, 0.0], 'payload' => ['category' => 'a', 'label' => 'first']],
            ['id' => 2, 'vector' => [0.8, 0.6, 0.0, 0.0], 'payload' => ['category' => 'b', 'label' => 'second']],
            ['id' => 3, 'vector' => [0.0, 1.0, 0.0, 0.0], 'payload' => ['category' => 'a', 'label' => 'third']],
        ]);
        $this->assertArrayHasKey('operation_id', $upsert);
        $this->assertSame('completed', $upsert['status'] ?? null);

        $points = $client->retrieve($name, [1, 2]);
        $this->assertCount(2, $points);
        $byId = [];

        foreach ($points as $point) {
            $byId[$point['id']] = $point;
        }

        $this->assertSame(['category' => 'a', 'label' => 'first'], $byId[1]['payload']);
        $this->assertEqualsWithDelta(1.0, $byId[1]['vector'][0], 0.0001);
        $this->assertSame('b', $byId[2]['payload']['category']);

        $withoutVector = $client->retrieve($name, [1], ['with_payload' => true, 'with_vector' => false]);
        $withoutVectorPoint = $this->onlyPoint($withoutVector);
        $this->assertArrayNotHasKey('vector', $withoutVectorPoint);

        $results = $client->search($name, [1.0, 0.0, 0.0, 0.0], 3);
        $this->assertCount(3, $results);
        $this->assertSame([1, 2, 3], array_map(static fn (array $item): int => $item['id'], $results));
        $this->assertEqualsWithDelta(1.0, $results[0]['score'], 0.0001);
        $this->assertEqualsWithDelta(0.8, $results[1]['score'], 0.0001);
        $this->assertSame('first', $results[0]['payload']['label']);
        $this->assertArrayNotHasKey('vector', $results[0]);

        $filtered = $client->search(
            $name,
            [1.0, 0.0, 0.0, 0.0],
            10,
            ['must' => [['key' => 'category', 'match' => ['value' => 'a']]]],
        );
        $this->assertSame([1, 3], array_map(static fn (array $item): int => $item['id'], $filtered));

        $limited = $client->search($name, [1.0, 0.0, 0.0, 0.0], 1);
        $this->assertCount(1, $limited);
        $this->assertSame(1, $limited[0]['id']);

        $scroll = $client->scroll($name, [
            'limit' => 2,
            'with_payload' => true,
            'with_vector' => false,
        ]);
        $this->assertCount(2, $scroll['points']);
        $this->assertNotNull($scroll['next_page_offset']);

        $next = $client->scroll($name, [
            'limit' => 2,
            'offset' => $scroll['next_page_offset'],
            'with_payload' => true,
            'with_vector' => false,
        ]);
        $this->assertCount(1, $next['points']);
        $this->assertSame(3, $next['points'][0]['id']);

        $setResult = $client->setPayload($name, ['tag' => 'updated'], [1]);
        $this->assertSame('completed', $setResult['status'] ?? null);

        $afterSet = $client->retrieve($name, [1]);
        $afterSetPoint = $this->onlyPoint($afterSet);
        $this->assertSame('updated', $afterSetPoint['payload']['tag'] ?? null);
        $this->assertSame('first', $afterSetPoint['payload']['label'] ?? null);

        $deletePayload = $client->deletePayload($name, ['tag'], [1]);
        $this->assertSame('completed', $deletePayload['status'] ?? null);

        $afterDelete = $client->retrieve($name, [1]);
        $afterDeletePoint = $this->onlyPoint($afterDelete);
        $this->assertArrayNotHasKey('tag', $afterDeletePoint['payload']);
        $this->assertSame('first', $afterDeletePoint['payload']['label'] ?? null);

        $deletePoints = $client->deletePoints($name, [2]);
        $this->assertSame('completed', $deletePoints['status'] ?? null);

        $remaining = $client->retrieve($name, [1, 2, 3]);
        $ids = array_map(static fn (array $item): int => $item['id'], $remaining);
        sort($ids);
        $this->assertSame([1, 3], $ids);
    }

    #[Test]
    public function acceptsPreparedPointsArray(): void
    {
        ServiceAvailability::requireQdrant($this);
        $client = $this->createClient();
        $name = $this->uniqueCollection();

        $this->assertTrue($client->createCollection($name, 4));

        $client->upsert($name, [
            'points' => [
                ['id' => 10, 'vector' => [0.0, 0.0, 1.0, 0.0], 'payload' => ['kind' => 'prepared']],
            ],
        ]);

        $points = $client->retrieve($name, [10]);
        $point = $this->onlyPoint($points);
        $this->assertSame('prepared', $point['payload']['kind']);
    }

    #[Test]
    public function getMissingCollectionThrowsQdrantException(): void
    {
        ServiceAvailability::requireQdrant($this);
        $client = $this->createClient();
        $name = $this->uniqueCollection('renesans_missing_');

        try {
            $client->getCollection($name);
            $this->fail('Expected QdrantException');
        } catch (QdrantException $error) {
            $this->assertSame(404, $error->getStatusCode());
            $this->assertNotSame('', (string) $error->getResponseBody());
            $this->assertStringContainsString('404', $error->getMessage());
        }
    }

    #[Test]
    public function unreachableServerThrowsConnectionException(): void
    {
        $client = new QdrantClient(
            'http://127.0.0.1:1',
            null,
            null,
            new HttpClientOptions(
                connectTimeout: 1.0,
                requestTimeout: 2.0,
                idleTimeout: 1.0,
            ),
            true,
        );

        try {
            $client->listCollections();
            $this->fail('Expected ConnectionException');
        } catch (ConnectionException $error) {
            $this->assertInstanceOf(QdrantException::class, $error);
            $this->assertNotNull($error->getPrevious());
        } finally {
            $client->close();
        }
    }

    #[Test]
    public function invalidRequestBodyThrowsQdrantException(): void
    {
        $client = new QdrantClient();

        try {
            $client->upsert('any', [
                ['id' => 1, 'vector' => [NAN]],
            ]);
            $this->fail('Expected QdrantException');
        } catch (QdrantException $error) {
            $this->assertNull($error->getStatusCode());
            $this->assertInstanceOf(\JsonException::class, $error->getPrevious());
        } finally {
            $client->close();
        }
    }

    #[Test]
    public function rejectsInvalidArgumentsLocally(): void
    {
        $client = new QdrantClient();

        try {
            try {
                $client->createCollection('any', 0);
                $this->fail('Expected QdrantException');
            } catch (QdrantException $error) {
                $this->assertStringContainsString('Vector size', $error->getMessage());
            }

            try {
                $client->search('any', [1.0], 0);
                $this->fail('Expected QdrantException');
            } catch (QdrantException $error) {
                $this->assertStringContainsString('limit', $error->getMessage());
            }
        } finally {
            $client->close();
        }
    }
}
