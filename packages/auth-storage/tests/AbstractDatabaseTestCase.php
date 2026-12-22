<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

use Renesans\AuthStorage\AuthSchema;
use Renesans\AuthStorage\Dialect;
use Renesans\AuthStorage\TableNames;
use Renesans\Database\ConnectionInterface;

abstract class AbstractDatabaseTestCase extends AuthStorageTestCase
{
    protected const string DRIVER = '';

    protected ConnectionInterface $connection;

    protected string $tablePrefix;

    protected AuthSchema $schema;

    /**
     * @var list<AuthSchema>
     */
    private array $extraSchemas = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->connectDriver(static::DRIVER);
        $this->tablePrefix = 'ast_' . bin2hex(random_bytes(4)) . '_';
        $this->schema = new AuthSchema($this->tablePrefix);
        $this->extraSchemas = [];
        $this->runCoroutine(function (): void {
            $this->schema->create($this->connection);
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && !$this->connection->isClosed()) {
            try {
                if (isset($this->schema)) {
                    $this->runCoroutine(function (): void {
                        $this->schema->drop($this->connection);
                    });
                }

                foreach ($this->extraSchemas as $schema) {
                    $this->runCoroutine(function () use ($schema): void {
                        $schema->drop($this->connection);
                    });
                }
            } catch (\Throwable) {
            }
        }

        $this->extraSchemas = [];
        parent::tearDown();
    }

    protected function createExtraSchema(): AuthSchema
    {
        $prefix = 'ext_' . bin2hex(random_bytes(4)) . '_';
        $schema = new AuthSchema($prefix);
        $this->runCoroutine(function () use ($schema): void {
            $schema->create($this->connection);
        });
        $this->extraSchemas[] = $schema;

        return $schema;
    }

    protected function table(string $base): string
    {
        return TableNames::table($base, $this->tablePrefix);
    }

    protected function quotedTable(string $base): string
    {
        return Dialect::quoteIdentifier(
            $this->table($base),
            Dialect::normalizeDriver($this->connection->getDriverName()),
        );
    }
}
