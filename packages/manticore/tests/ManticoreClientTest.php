<?php

declare(strict_types=1);

namespace Renesans\Manticore\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Manticore\Exception\ConnectionException;
use Renesans\Manticore\Exception\ManticoreException;
use Renesans\Manticore\ManticoreClient;
use Renesans\Testing\ServiceAvailability;

require_once __DIR__ . '/ManticoreTestCase.php';

/**
 * Integration tests against a live Manticore Search HTTP endpoint.
 *
 * Documented API semantics:
 * - insert()/replace() take a document array; an optional "id" key is used as the document id.
 * - update() updates attribute fields of a single document by id: update($table, $id, $document).
 * - delete() removes a single id or a list of ids: delete($table, $idOrIds).
 * - search() passes the Manticore JSON search payload and additionally accepts top-level
 *   "match" and "filter" shortcuts, converting them into query.bool/query.match.
 * - insertMany()/replaceMany()/bulk delete return the decoded /bulk response for insertMany/replaceMany.
 */
final class ManticoreClientTest extends ManticoreTestCase
{
    #[Test]
    public function executesSqlAndManagesTables(): void
    {
        ServiceAvailability::requireManticore($this);
        $table = $this->uniqueTable();
        $this->createManagedTable($table, [
            'title' => 'text',
            'price' => 'float',
            'created_at' => 'timestamp',
        ], ['morphology' => 'stem_en']);

        try {
            $this->assertTrue($this->client()->tableExists($table));
            $this->assertFalse($this->client()->tableExists($this->uniqueTable('missing')));

            $show = $this->client()->sql('SHOW TABLES');
            $this->assertNotEmpty($show);
            $names = array_column($show[0]['data'] ?? [], 'Table');
            $this->assertContains($table, $names);

            $describe = $this->client()->sql('DESCRIBE ' . $table);
            $fields = array_column($describe[0]['data'] ?? [], 'Field');
            $this->assertSame(['id', 'title', 'price', 'created_at'], $fields);

            $this->client()->insert($table, [
                'id' => 10,
                'title' => 'sql select test',
                'price' => 12.5,
                'created_at' => 100,
            ]);

            $select = $this->client()->query(
                "SELECT id, title, price FROM {$table} WHERE id=10",
            );
            $this->assertSame(1, $select[0]['total']);
            $this->assertSame(10, (int) $select[0]['data'][0]['id']);
            $this->assertSame('sql select test', $select[0]['data'][0]['title']);
            $this->assertEqualsWithDelta(12.5, (float) $select[0]['data'][0]['price'], 0.001);

            $showAgain = $this->client()->sql('SHOW TABLES');
            $this->assertNotEmpty($showAgain);
            $this->assertNotEmpty($showAgain[0]['data'] ?? []);
        } finally {
            $this->dropManagedTable($table);
        }
    }

    #[Test]
    public function insertsReplacesUpdatesAndDeletesDocuments(): void
    {
        ServiceAvailability::requireManticore($this);
        $this->withTable(
            ['title' => 'text', 'price' => 'float', 'category' => 'string'],
            function (string $table): void {
                $id = $this->client()->insert($table, [
                    'title' => 'first document',
                    'price' => 10.5,
                    'category' => 'a',
                ]);
                $this->assertIsInt($id);
                $this->assertGreaterThan(0, $id);

                $explicit = $this->client()->insert($table, [
                    'id' => 42,
                    'title' => 'explicit document',
                    'price' => 1.0,
                    'category' => 'b',
                ]);
                $this->assertSame(42, $explicit);
                $this->assertSame(2, $this->searchTotal($table));

                $replaced = $this->client()->replace($table, [
                    'id' => 42,
                    'title' => 'replaced title',
                    'price' => 20.5,
                    'category' => 'c',
                ]);
                $this->assertSame(42, $replaced);
                $document = $this->findById($table, 42);
                $this->assertNotNull($document);
                $this->assertSame('replaced title', $document['title']);
                $this->assertEqualsWithDelta(20.5, $document['price'], 0.001);
                $this->assertSame('c', $document['category']);

                $this->client()->update($table, 42, ['price' => 33.5, 'category' => 'd']);
                $document = $this->findById($table, 42);
                $this->assertNotNull($document);
                $this->assertEqualsWithDelta(33.5, $document['price'], 0.001);
                $this->assertSame('replaced title', $document['title']);
                $this->assertSame('d', $document['category']);

                try {
                    $this->client()->update($table, 42, ['title' => 'cannot update full-text field']);
                    $this->fail('Expected ManticoreException when updating a full-text field');
                } catch (ManticoreException $exception) {
                    $this->assertSame(409, $exception->getStatus());
                    $this->assertStringContainsString('title', $exception->getMessage());
                    $this->assertNotNull($exception->getServerError());
                }

                $this->client()->update($table, 999999, ['price' => 1.0]);

                $this->client()->delete($table, 42);
                $this->assertNull($this->findById($table, 42));
                $this->assertSame(1, $this->searchTotal($table));

                $this->client()->delete($table, [$id, 999999]);
                $this->assertSame(0, $this->searchTotal($table));
            },
        );
    }

    #[Test]
    public function insertsReplacesAndDeletesManyDocuments(): void
    {
        ServiceAvailability::requireManticore($this);
        $this->withTable(
            ['title' => 'text', 'price' => 'float', 'category' => 'string'],
            function (string $table): void {
                $bulk = $this->client()->insertMany($table, [
                    ['id' => 1, 'title' => 'alpha one', 'price' => 1.0, 'category' => 'a'],
                    ['id' => 2, 'title' => 'beta two', 'price' => 2.0, 'category' => 'b'],
                    ['id' => 3, 'title' => 'gamma three', 'price' => 3.0, 'category' => 'a'],
                ]);
                $this->assertFalse($bulk['errors']);
                $this->assertSame(3, $bulk['items'][0]['bulk']['created']);
                $this->assertSame(3, $this->searchTotal($table));

                $replaced = $this->client()->replaceMany($table, [
                    ['id' => 1, 'title' => 'alpha replaced', 'price' => 11.0, 'category' => 'c'],
                    ['id' => 2, 'title' => 'beta replaced', 'price' => 22.0, 'category' => 'c'],
                ]);
                $this->assertFalse($replaced['errors']);
                $this->assertSame('alpha replaced', $this->findById($table, 1)['title'] ?? null);
                $this->assertSame('beta replaced', $this->findById($table, 2)['title'] ?? null);
                $this->assertSame('gamma three', $this->findById($table, 3)['title'] ?? null);

                $this->assertSame([], $this->client()->insertMany($table, []));
                $this->assertSame([], $this->client()->replaceMany($table, []));

                $this->client()->delete($table, [1, 2]);
                $remaining = $this->client()->search($table, [
                    'query' => ['match_all' => []],
                    'limit' => 10,
                ]);
                $this->assertSame(1, $remaining['hits']['total']);
                $this->assertSame(3, $remaining['hits']['hits'][0]['_id']);
            },
        );
    }

    #[Test]
    public function searchesWithMatchFilterSortPaginationAndAggregations(): void
    {
        ServiceAvailability::requireManticore($this);
        $this->withTable(
            ['title' => 'text', 'price' => 'float', 'category' => 'string'],
            function (string $table): void {
                $this->client()->insertMany($table, [
                    ['id' => 1, 'title' => 'PHP manticore client', 'price' => 10.0, 'category' => 'a'],
                    ['id' => 2, 'title' => 'Manticore search engine', 'price' => 20.0, 'category' => 'b'],
                    ['id' => 3, 'title' => 'Other text', 'price' => 30.0, 'category' => 'a'],
                ]);

                $match = $this->client()->search($table, [
                    'query' => ['match' => ['title' => 'manticore']],
                    'limit' => 10,
                ]);
                $this->assertSame(2, $match['hits']['total']);
                $ids = array_map(
                    static fn (array $hit): int => (int) $hit['_id'],
                    $match['hits']['hits'],
                );
                sort($ids);
                $this->assertSame([1, 2], $ids);

                $shortcutMatch = $this->client()->search($table, [
                    'match' => ['title' => 'manticore'],
                    'limit' => 10,
                ]);
                $this->assertSame(2, $shortcutMatch['hits']['total']);

                $filtered = $this->client()->search($table, [
                    'query' => ['match_all' => []],
                    'filter' => ['range' => ['price' => ['gte' => 20]]],
                    'sort' => [['price' => 'desc']],
                    'limit' => 1,
                    'offset' => 1,
                ]);
                $this->assertSame(2, $filtered['hits']['total']);
                $this->assertCount(1, $filtered['hits']['hits']);
                $this->assertSame(2, $filtered['hits']['hits'][0]['_id']);
                $this->assertEqualsWithDelta(20.0, $filtered['hits']['hits'][0]['_source']['price'], 0.001);

                $equals = $this->client()->search($table, [
                    'query' => ['match_all' => []],
                    'filter' => ['equals' => ['category' => 'a']],
                    'limit' => 10,
                ]);
                $this->assertSame(2, $equals['hits']['total']);
                $equalsIds = array_map(
                    static fn (array $hit): int => (int) $hit['_id'],
                    $equals['hits']['hits'],
                );
                sort($equalsIds);
                $this->assertSame([1, 3], $equalsIds);

                $aggregated = $this->client()->search($table, [
                    'query' => ['match_all' => []],
                    'aggs' => ['avg_price' => ['avg' => ['field' => 'price']]],
                ]);
                $this->assertEqualsWithDelta(
                    20.0,
                    (float) $aggregated['aggregations']['avg_price']['value'],
                    0.001,
                );

                $raw = $this->client()->rawSearch([
                    'index' => $table,
                    'query' => ['match_all' => []],
                    'limit' => 2,
                ]);
                $this->assertSame(2, $raw['hits']['total']);
                $this->assertCount(2, $raw['hits']['hits']);
            },
            ['morphology' => 'stem_en'],
        );
    }

    #[Test]
    public function reportsSqlAndHttpErrorsAsManticoreException(): void
    {
        ServiceAvailability::requireManticore($this);
        try {
            $this->client()->sql('SELEC * FROM missing_table');
            $this->fail('Expected ManticoreException for invalid SQL');
        } catch (ManticoreException $exception) {
            $this->assertSame(500, $exception->getStatus());
            $this->assertStringContainsString('syntax error', $exception->getMessage());
            $this->assertNotSame('', $exception->getBody());
            $this->assertNotNull($exception->getServerError());
            $this->assertNotSame('', $exception->getServerError());
        }

        try {
            $this->client()->sql('SELECT * FROM no_such_' . bin2hex(random_bytes(4)));
            $this->fail('Expected ManticoreException for missing table');
        } catch (ManticoreException $exception) {
            $this->assertSame(500, $exception->getStatus());
            $this->assertStringContainsString('unknown local table', $exception->getMessage());
        }

        $missing = 'missing_' . bin2hex(random_bytes(4));

        try {
            $this->client()->search($missing, ['query' => ['match_all' => []]]);
            $this->fail('Expected ManticoreException for search on missing table');
        } catch (ManticoreException $exception) {
            $this->assertSame(500, $exception->getStatus());
            $this->assertStringContainsString('unknown local table', $exception->getMessage());
        }

        try {
            $this->client()->insert($missing, ['title' => 'orphan']);
            $this->fail('Expected ManticoreException for insert into missing table');
        } catch (ManticoreException $exception) {
            $this->assertSame(409, $exception->getStatus());
            $this->assertStringContainsString($missing, $exception->getMessage());
            $this->assertNotNull($exception->getServerError());
        }

        $table = $this->uniqueTable();
        $this->createManagedTable($table, ['title' => 'text']);

        try {
            $this->client()->createTable($table, ['title' => 'text']);
            $this->fail('Expected ManticoreException for duplicate table');
        } catch (ManticoreException $exception) {
            $this->assertSame(500, $exception->getStatus());
            $this->assertStringContainsString('already exists', $exception->getMessage());
        } finally {
            $this->dropManagedTable($table);
        }
    }

    #[Test]
    public function throwsConnectionExceptionForUnreachableServer(): void
    {
        $client = new ManticoreClient(
            'http://127.0.0.1:1',
            null,
            new HttpClientOptions(connectTimeout: 1.0, requestTimeout: 1.0),
            true,
        );

        $started = hrtime(true);

        try {
            $client->sql('SHOW TABLES');
            $this->fail('Expected ConnectionException');
        } catch (ConnectionException $exception) {
            $this->assertInstanceOf(ManticoreException::class, $exception);
            $this->assertSame(0, $exception->getStatus());
            $this->assertStringContainsString('connection', strtolower($exception->getMessage()));
            $this->assertNotNull($exception->getPrevious());
        } finally {
            $client->close();
        }

        $elapsed = (hrtime(true) - $started) / 1_000_000_000;
        $this->assertLessThan(5.0, $elapsed);
    }

    #[Test]
    public function normalizesBaseUrlAndDoesNotCloseInjectedHttpClient(): void
    {
        ServiceAvailability::requireManticore($this);
        $options = new HttpClientOptions(connectTimeout: 2.0, requestTimeout: 3.0);
        $http = new HttpClient($options);
        $first = new ManticoreClient($this->baseUrl() . '///', $http, null, true);
        $second = new ManticoreClient('  ' . $this->baseUrl() . '/  ', $http, $options, true);

        try {
            $first->close();
            $result = $second->sql('SHOW TABLES');
            $this->assertNotEmpty($result);
        } finally {
            $second->close();
            $http->close();
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findById(string $table, int $id): ?array
    {
        $result = $this->client()->search($table, [
            'query' => ['match_all' => []],
            'filter' => ['equals' => ['id' => $id]],
            'limit' => 1,
        ]);

        $hits = $result['hits']['hits'] ?? [];

        if (!is_array($hits) || $hits === []) {
            return null;
        }

        $hit = $hits[0];
        $source = $hit['_source'] ?? [];

        if (!is_array($source)) {
            return null;
        }

        $source['_id'] = $hit['_id'] ?? null;

        return $source;
    }

    private function searchTotal(string $table): int
    {
        $result = $this->client()->search($table, [
            'query' => ['match_all' => []],
            'limit' => 100,
        ]);

        return (int) ($result['hits']['total'] ?? 0);
    }
}
