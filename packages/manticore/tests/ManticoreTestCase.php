<?php

declare(strict_types=1);

namespace Renesans\Manticore\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Manticore\ManticoreClient;

abstract class ManticoreTestCase extends TestCase
{
    /** @var list<ManticoreClient> */
    protected array $clients = [];

    /** @var list<string> */
    protected array $tables = [];

    protected ?ManticoreClient $client = null;

    protected function setUp(): void
    {
        $this->clients = [];
        $this->tables = [];
        $this->client = $this->createClient();
    }

    protected function tearDown(): void
    {
        foreach ($this->tables as $table) {
            if ($this->client === null) {
                continue;
            }

            try {
                if ($this->client->tableExists($table)) {
                    $this->client->dropTable($table);
                }
            } catch (\Throwable) {
            }
        }

        $this->tables = [];

        foreach ($this->clients as $client) {
            try {
                $client->close();
            } catch (\Throwable) {
            }
        }

        $this->clients = [];
        $this->client = null;
    }

    protected function baseUrl(): string
    {
        $url = getenv('MANTICORE_URL');

        return is_string($url) && $url !== '' ? rtrim($url, '/') : 'http://manticore:9308';
    }

    protected function createClient(?string $baseUrl = null, ?HttpClientOptions $options = null): ManticoreClient
    {
        $client = new ManticoreClient(
            $baseUrl ?? $this->baseUrl(),
            null,
            $options ?? new HttpClientOptions(connectTimeout: 2.0, requestTimeout: 3.0),
            true,
        );

        $this->clients[] = $client;

        return $client;
    }

    protected function client(): ManticoreClient
    {
        if ($this->client === null) {
            throw new \RuntimeException('Manticore client is not initialized');
        }

        return $this->client;
    }

    protected function uniqueTable(string $prefix = 'manticore'): string
    {
        return $prefix . '_' . bin2hex(random_bytes(8));
    }

    /**
     * @param array<int|string, string> $columns
     * @param array<int|string, string|int|float|bool> $options
     * @param callable(string): void $test
     */
    protected function withTable(
        array $columns,
        callable $test,
        array $options = [],
        string $prefix = 'manticore',
    ): void {
        $table = $this->uniqueTable($prefix);
        $this->createManagedTable($table, $columns, $options);

        try {
            $test($table);
        } finally {
            $this->dropManagedTable($table);
        }
    }

    /**
     * @param array<int|string, string> $columns
     * @param array<int|string, string|int|float|bool> $options
     */
    protected function createManagedTable(string $table, array $columns, array $options = []): void
    {
        $this->tables[] = $table;
        $this->client()->createTable($table, $columns, $options);
    }

    protected function dropManagedTable(string $table): void
    {
        $this->client()->dropTable($table);

        $this->tables = array_values(array_filter(
            $this->tables,
            static fn (string $name): bool => $name !== $table,
        ));
    }
}
