<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Tests;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\Test;
use Renesans\MongoDb\Bson\Binary;
use Renesans\MongoDb\Bson\ObjectId;
use Renesans\MongoDb\DeleteResult;
use Renesans\MongoDb\Exception\CommandException;
use Renesans\MongoDb\Exception\ConnectionException;
use Renesans\MongoDb\MongoClient;
use Renesans\MongoDb\UpdateResult;

use function Renesans\Coroutine\async;

require_once __DIR__ . '/MongoTestCase.php';

final class MongoIntegrationTest extends MongoTestCase
{
    #[Test]
    public function connectsWithScramAndPings(): void
    {
        $client = $this->createClient();

        $this->assertFalse($client->isConnected());

        $result = $this->runCoroutine(static fn (): array => $client->command('admin', ['ping' => 1]));

        $this->assertEquals(1, $result['ok'] ?? null);
        $this->assertTrue($client->isConnected());
        $this->assertSame($this->database, $client->selectDatabase($this->database)->name());
        $this->assertSame($this->database, $client->database($this->database)->name());
    }

    #[Test]
    public function insertsAndFindsDocumentsWithSortLimitProjection(): void
    {
        $client = $this->createClient();
        $collection = $client->selectCollection($this->database, 'items');

        $ids = $this->runCoroutine(static fn (): array => $collection->insertMany([
            ['name' => 'alpha', 'score' => 3, 'active' => true],
            ['name' => 'beta', 'score' => 1, 'active' => false],
            ['name' => 'gamma', 'score' => 2, 'active' => true],
        ]));

        $this->assertCount(3, $ids);

        foreach ($ids as $id) {
            $this->assertInstanceOf(ObjectId::class, $id);
        }

        $all = $this->runCoroutine(static fn (): array => $collection->find()->toArray());
        $this->assertCount(3, $all);

        $sorted = $this->runCoroutine(static fn (): array => $collection->find([], ['sort' => ['score' => 1]])->toArray());
        $this->assertSame(['beta', 'gamma', 'alpha'], \array_column($sorted, 'name'));

        $limited = $this->runCoroutine(static fn (): array => $collection->find(
            ['active' => true],
            ['sort' => ['score' => -1], 'limit' => 1],
        )->toArray());
        $this->assertCount(1, $limited);
        $this->assertSame('alpha', $limited[0]['name']);

        $projected = $this->runCoroutine(static fn (): array => $collection->find(
            ['name' => 'gamma'],
            ['projection' => ['_id' => 0, 'name' => 1]],
        )->toArray());
        $this->assertSame([['name' => 'gamma']], $projected);

        $one = $this->runCoroutine(static fn (): ?array => $collection->findOne(['name' => 'beta']));
        $this->assertIsArray($one);
        $this->assertSame('beta', $one['name']);
        $this->assertSame(1, $one['score']);

        $missing = $this->runCoroutine(static fn (): ?array => $collection->findOne(['name' => 'missing']));
        $this->assertNull($missing);

        $skipped = $this->runCoroutine(static fn (): array => $collection->find(
            [],
            ['sort' => ['score' => 1], 'skip' => 1, 'limit' => 1],
        )->toArray());
        $this->assertSame('gamma', $skipped[0]['name']);
    }

    #[Test]
    public function insertOneReturnsProvidedOrGeneratedId(): void
    {
        $client = $this->createClient();
        $collection = $client->selectCollection($this->database, 'single_inserts');

        $generated = $this->runCoroutine(static fn (): ObjectId|string => $collection->insertOne(['name' => 'auto']));
        $this->assertInstanceOf(ObjectId::class, $generated);

        $customId = $this->runCoroutine(static fn (): ObjectId|string => $collection->insertOne([
            '_id' => 'custom-id',
            'name' => 'manual',
        ]));
        $this->assertSame('custom-id', $customId);
        $this->assertSame(2, $this->runCoroutine(static fn (): int => $collection->countDocuments()));
    }

    #[Test]
    public function updatesUpsertsAndDeletesDocuments(): void
    {
        $client = $this->createClient();
        $collection = $client->selectCollection($this->database, 'updates');

        $this->runCoroutine(static fn (): array => $collection->insertMany([
            ['name' => 'one', 'count' => 1],
            ['name' => 'two', 'count' => 2],
            ['name' => 'two', 'count' => 2],
        ]));

        $updateOne = $this->runCoroutine(static fn (): UpdateResult => $collection->updateOne(
            ['name' => 'two'],
            ['$set' => ['tagged' => true], '$inc' => ['count' => 1]],
        ));

        $this->assertInstanceOf(UpdateResult::class, $updateOne);
        $this->assertSame(1, $updateOne->matchedCount);
        $this->assertSame(1, $updateOne->modifiedCount);
        $this->assertNull($updateOne->upsertedId);
        $this->assertFalse($updateOne->wasUpserted());

        $updateMany = $this->runCoroutine(static fn (): UpdateResult => $collection->updateMany(
            ['name' => 'two'],
            ['$inc' => ['count' => 5]],
        ));

        $this->assertSame(2, $updateMany->matchedCount);
        $this->assertSame(2, $updateMany->modifiedCount);

        $counts = $this->runCoroutine(static fn (): array => $collection->find(
            ['name' => 'two'],
            ['sort' => ['count' => 1], 'projection' => ['_id' => 0, 'count' => 1, 'tagged' => 1]],
        )->toArray());

        $this->assertSame([
            ['count' => 7],
            ['count' => 8, 'tagged' => true],
        ], $counts);

        $upsert = $this->runCoroutine(static fn (): UpdateResult => $collection->updateOne(
            ['name' => 'three'],
            ['$set' => ['count' => 10]],
            ['upsert' => true],
        ));

        $this->assertTrue($upsert->wasUpserted());
        $this->assertNotNull($upsert->upsertedId);
        $this->assertSame(0, $upsert->matchedCount);
        $this->assertSame(0, $upsert->modifiedCount);
        $this->assertSame(4, $this->runCoroutine(static fn (): int => $collection->countDocuments()));

        $deletedOne = $this->runCoroutine(static fn (): DeleteResult => $collection->deleteOne(['name' => 'two']));
        $this->assertSame(1, $deletedOne->deletedCount);
        $this->assertSame(3, $this->runCoroutine(static fn (): int => $collection->countDocuments()));

        $deletedMany = $this->runCoroutine(static fn (): DeleteResult => $collection->deleteMany(['name' => 'two']));
        $this->assertSame(1, $deletedMany->deletedCount);
        $this->assertSame(2, $this->runCoroutine(static fn (): int => $collection->countDocuments()));

        $filteredCount = $this->runCoroutine(static fn (): int => $collection->countDocuments(['name' => 'three']));
        $this->assertSame(1, $filteredCount);
    }

    #[Test]
    public function aggregatesWithMatchGroupAndSort(): void
    {
        $client = $this->createClient();
        $collection = $client->selectCollection($this->database, 'aggregation');

        $this->runCoroutine(static fn (): array => $collection->insertMany([
            ['category' => 'a', 'amount' => 10],
            ['category' => 'a', 'amount' => 5],
            ['category' => 'b', 'amount' => 7],
            ['category' => 'c', 'amount' => 1],
        ]));

        $rows = $this->runCoroutine(static fn (): array => $collection->aggregate([
            ['$match' => ['amount' => ['$gte' => 5]]],
            ['$group' => ['_id' => '$category', 'total' => ['$sum' => '$amount'], 'count' => ['$sum' => 1]]],
            ['$sort' => ['_id' => 1]],
        ])->toArray());

        $this->assertSame([
            ['_id' => 'a', 'total' => 15, 'count' => 2],
            ['_id' => 'b', 'total' => 7, 'count' => 1],
        ], $rows);
    }

    #[Test]
    public function createsIndexesListsCollectionsAndDrops(): void
    {
        $client = $this->createClient();
        $database = $client->selectDatabase($this->database);
        $collection = $database->collection('indexed');

        $this->runCoroutine(static fn (): ObjectId|string => $collection->insertOne(['email' => 'a@example.com']));

        $defaultName = $this->runCoroutine(static fn (): string => $collection->createIndex(['email' => 1]));
        $this->assertSame('email_1', $defaultName);

        $named = $this->runCoroutine(static fn (): string => $collection->createIndex(
            ['email' => 1, 'createdAt' => -1],
            ['name' => 'by_email_date', 'unique' => true],
        ));
        $this->assertSame('by_email_date', $named);

        $collections = $this->runCoroutine(static fn (): array => $database->listCollections());
        $this->assertContains('indexed', $collections);

        $this->runCoroutine(static function () use ($collection): void {
            $collection->drop();
        });
        $collections = $this->runCoroutine(static fn (): array => $database->listCollections());
        $this->assertNotContains('indexed', $collections);

        $this->runCoroutine(static function () use ($collection): void {
            $collection->drop();
        });
    }

    #[Test]
    public function fetchesMultipleBatchesWithGetMore(): void
    {
        $client = $this->createClient();
        $collection = $client->selectCollection($this->database, 'batched');

        $documents = [];

        for ($i = 0; $i < 5; $i++) {
            $documents[] = ['index' => $i];
        }

        $this->runCoroutine(static fn (): array => $collection->insertMany($documents));

        $single = $this->runCoroutine(static fn (): array => $collection->find(
            [],
            ['sort' => ['index' => 1], 'batchSize' => 1],
        )->toArray());
        $this->assertCount(5, $single);

        $iterator = $this->runCoroutine(static function () use ($collection): array {
            $seen = [];

            foreach ($collection->find([], ['sort' => ['index' => 1], 'batchSize' => 1]) as $doc) {
                self::assertIsArray($doc);
                $seen[] = $doc['index'] ?? null;
            }

            return $seen;
        });
        $this->assertSame([0, 1, 2, 3, 4], $iterator);

        $pairs = $this->runCoroutine(static fn (): array => $collection->find(
            [],
            ['sort' => ['index' => 1], 'batchSize' => 2],
        )->toArray());
        $this->assertCount(5, $pairs);

        $limited = $this->runCoroutine(static fn (): array => $collection->find(
            [],
            ['sort' => ['index' => 1], 'batchSize' => 1, 'limit' => 3],
        )->toArray());
        $this->assertSame([0, 1, 2], \array_column($limited, 'index'));
    }

    #[Test]
    public function roundTripsComplexTypes(): void
    {
        $client = $this->createClient();
        $collection = $client->selectCollection($this->database, 'typed');

        $objectId = ObjectId::generate();
        $date = new DateTimeImmutable('2024-07-08 09:10:11.250', new DateTimeZone('UTC'));
        $binary = "\x00\x01\x02\xFF\xFE";

        $id = $this->runCoroutine(static fn (): ObjectId|string => $collection->insertOne([
            '_id' => $objectId,
            'date' => $date,
            'nested' => ['a' => ['b' => ['c' => 'deep', 'n' => 5]]],
            'list' => [1, 2, 3],
            'binary' => new Binary($binary),
            'int32' => 2147483647,
            'int64' => 2147483648,
            'negativeInt64' => -2147483649,
            'float' => 2.5,
            'bool' => true,
            'nothing' => null,
        ]));

        $this->assertTrue($objectId->equals($id));

        $found = $this->runCoroutine(static fn (): ?array => $collection->findOne(['_id' => $objectId]));

        $this->assertIsArray($found);
        $this->assertInstanceOf(ObjectId::class, $found['_id']);
        $this->assertTrue($objectId->equals($found['_id']));
        $this->assertInstanceOf(DateTimeImmutable::class, $found['date']);
        $this->assertSame('2024-07-08 09:10:11.250', $found['date']->format('Y-m-d H:i:s.v'));
        $this->assertSame(['a' => ['b' => ['c' => 'deep', 'n' => 5]]], $found['nested']);
        $this->assertSame([1, 2, 3], $found['list']);
        $this->assertInstanceOf(Binary::class, $found['binary']);
        $this->assertSame($binary, $found['binary']->data);
        $this->assertSame(0, $found['binary']->subtype);
        $this->assertSame(2147483647, $found['int32']);
        $this->assertSame(2147483648, $found['int64']);
        $this->assertSame(-2147483649, $found['negativeInt64']);
        $this->assertSame(2.5, $found['float']);
        $this->assertTrue($found['bool']);
        $this->assertNull($found['nothing']);
    }

    #[Test]
    public function duplicateKeyThrowsCommandException(): void
    {
        $client = $this->createClient();
        $collection = $client->selectCollection($this->database, 'unique_keys');

        $this->runCoroutine(static fn (): string => $collection->createIndex(['email' => 1], ['unique' => true]));
        $this->runCoroutine(static fn (): ObjectId|string => $collection->insertOne(['email' => 'dup@example.com']));

        try {
            $this->runCoroutine(static fn (): ObjectId|string => $collection->insertOne(['email' => 'dup@example.com']));
            $this->fail('Expected CommandException for duplicate key');
        } catch (CommandException $error) {
            $this->assertSame(11000, $error->getCode());
            $this->assertStringContainsString('dup@example.com', $error->getMessage());
            $this->assertContains($error->getCodeName(), [null, 'DuplicateKey']);
        }
    }

    #[Test]
    public function closesConnection(): void
    {
        $client = $this->createClient();

        $this->runCoroutine(static fn (): array => $client->command('admin', ['ping' => 1]));
        $this->assertTrue($client->isConnected());

        $client->close();
        $this->assertFalse($client->isConnected());

        $this->expectException(ConnectionException::class);

        $this->runCoroutine(static fn (): array => $client->command('admin', ['ping' => 1]));
    }

    #[Test]
    public function handlesConcurrentQueriesFromTwoCoroutines(): void
    {
        $client = $this->createClient();
        $collection = $client->selectCollection($this->database, 'concurrent');

        $this->runCoroutine(static fn (): array => $collection->insertMany([
            ['owner' => 'a', 'value' => 1],
            ['owner' => 'b', 'value' => 2],
        ]));

        $first = async(static function () use ($client, $collection): array {
            $ping = $client->command('admin', ['ping' => 1]);
            $inserted = $collection->insertOne(['owner' => 'a', 'value' => 3]);
            $docs = $collection->find(['owner' => 'a'], ['sort' => ['value' => 1]])->toArray();

            return ['ok' => $ping['ok'] ?? 0, 'id' => $inserted, 'values' => \array_column($docs, 'value')];
        });

        $second = async(static function () use ($client, $collection): array {
            $ping = $client->command('admin', ['ping' => 1]);
            $inserted = $collection->insertOne(['owner' => 'b', 'value' => 4]);
            $docs = $collection->find(['owner' => 'b'], ['sort' => ['value' => 1]])->toArray();

            return ['ok' => $ping['ok'] ?? 0, 'id' => $inserted, 'values' => \array_column($docs, 'value')];
        });

        [$firstResult, $secondResult] = $this->awaitFutures([$first, $second], 5.0);

        $this->assertEquals(1, $firstResult['ok']);
        $this->assertEquals(1, $secondResult['ok']);
        $this->assertInstanceOf(ObjectId::class, $firstResult['id']);
        $this->assertInstanceOf(ObjectId::class, $secondResult['id']);
        $this->assertSame([1, 3], $firstResult['values']);
        $this->assertSame([2, 4], $secondResult['values']);
        $this->assertSame(4, $this->runCoroutine(static fn (): int => $collection->countDocuments()));
    }
}
