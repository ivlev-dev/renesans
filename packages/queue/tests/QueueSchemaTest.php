<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Queue\QueueSchema;

final class QueueSchemaTest extends QueueTestCase
{
    #[Test]
    public function buildsDriverSpecificSchemaStatements(): void
    {
        $schema = new QueueSchema();

        self::assertSame('queue_jobs', $schema->jobsTable());
        self::assertSame('queue_failed_jobs', $schema->failedTable());
        self::assertSame(['jobs' => 'queue_jobs', 'failed' => 'queue_failed_jobs'], $schema->tables());

        $sqlite = $schema->toSql('sqlite');
        $pgsql = $schema->statements('pgsql');
        $mysql = $schema->toSql('mysql');

        self::assertSame($sqlite, $schema->toSql('sqlite3'));
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "queue_jobs"', $sqlite[0]);
        self::assertStringContainsString('"payload" TEXT NOT NULL', $sqlite[0]);
        self::assertStringContainsString('"available_at" INTEGER NOT NULL', $sqlite[0]);
        self::assertStringContainsString('"timeout" REAL', $sqlite[0]);
        self::assertStringContainsString('CREATE INDEX IF NOT EXISTS "queue_jobs_queue_idx"', implode("\n", $sqlite));
        self::assertStringContainsString('PRIMARY KEY ("id")', $sqlite[0]);
        self::assertStringContainsString('PRIMARY KEY ("id", "failed_at")', $sqlite[1]);

        self::assertStringContainsString('"available_at" BIGINT NOT NULL', $pgsql[0]);
        self::assertStringContainsString('"timeout" DOUBLE PRECISION', $pgsql[0]);
        self::assertStringContainsString('CREATE INDEX IF NOT EXISTS "queue_failed_jobs_queue_idx"', implode("\n", $pgsql));

        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS `queue_jobs`', $mysql[0]);
        self::assertStringContainsString('`available_at` BIGINT NOT NULL', $mysql[0]);
        self::assertStringContainsString('`timeout` DOUBLE', $mysql[0]);
        self::assertStringContainsString('KEY `queue_jobs_queue_idx` (`queue`)', $mysql[0]);
        self::assertStringNotContainsString('CREATE INDEX', implode("\n", $mysql));
    }

    #[Test]
    public function supportsCustomPrefixAndTableNames(): void
    {
        $schema = new QueueSchema('app_', 'jobs_custom', 'jobs_custom_failed');

        self::assertSame('app_jobs_custom', $schema->jobsTable());
        self::assertSame('app_jobs_custom_failed', $schema->failedTable());

        $sql = $schema->toSql('pgsql');

        self::assertStringContainsString('"app_jobs_custom"', $sql[0]);
        self::assertStringContainsString('"app_jobs_custom_failed"', $sql[1]);
        self::assertStringContainsString('"app_jobs_custom_queue_idx"', implode("\n", $sql));

        $drop = $schema->dropSql('mysql');
        self::assertSame([
            'DROP TABLE IF EXISTS `app_jobs_custom_failed`',
            'DROP TABLE IF EXISTS `app_jobs_custom`',
        ], $drop);
    }

    #[Test]
    public function validatesAndQuotesIdentifiers(): void
    {
        self::assertSame('"users"', QueueSchema::quoteIdentifier('users', 'pgsql'));
        self::assertSame('`users`', QueueSchema::quoteIdentifier('users', 'mysql'));
        self::assertSame('"users"', QueueSchema::quoteIdentifier('users', 'sqlite'));

        $cases = [
            static fn (): QueueSchema => new QueueSchema('bad-prefix'),
            static fn (): QueueSchema => new QueueSchema(str_repeat('a', 17)),
            static fn (): QueueSchema => new QueueSchema('', 'bad-name'),
            static fn (): QueueSchema => new QueueSchema('', 'same', 'same'),
            static fn (): string => QueueSchema::quoteIdentifier('bad name', 'pgsql'),
            static fn (): array => (new QueueSchema())->toSql('oracle'),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
