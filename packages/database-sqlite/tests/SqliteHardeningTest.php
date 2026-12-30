<?php

declare(strict_types=1);

namespace Renesans\Database\Sqlite\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Exception\QueryException;
use Renesans\Database\Sqlite\SqliteDriver;

use function Renesans\Coroutine\all;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/SqliteTestCase.php';

final class SqliteHardeningTest extends SqliteTestCase
{
    #[Test]
    public function isolatesDirectTransactionFromAnotherCoroutine(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $db->execute('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');

            $first = async(static function () use ($db): void {
                $db->beginTransaction();
                $db->execute("INSERT INTO items (name) VALUES ('rolled-back')");
                delay(0.05);
                $db->rollBack();
            });
            $second = async(static function () use ($db): void {
                delay(0.01);

                self::assertSame(0, (int) $db->query('SELECT COUNT(*) FROM items')->scalar());
                $db->transaction(static function () use ($db): void {
                    $db->execute("INSERT INTO items (name) VALUES ('committed')");
                });
            });

            await(all([$first, $second]));
            self::assertSame([['name' => 'committed']], $db->query('SELECT name FROM items')->rows());
        });
    }

    #[Test]
    public function createsDatabaseFileWithRestrictedPermissions(): void
    {
        $path = $this->createTempDatabasePath();
        $this->runCoroutine(function () use ($path): void {
            $db = $this->connect($path);
            $db->query('SELECT 1');
            self::assertSame(0600, fileperms($path) & 0777);
        });
    }

    #[Test]
    public function rejectsSymlinkAndNullBytePaths(): void
    {
        $target = $this->createTempDatabasePath();
        file_put_contents($target, '');
        $link = sys_get_temp_dir() . '/renesans-sqlite-link-' . bin2hex(random_bytes(8));
        symlink($target, $link);

        try {
            foreach ([$link, $target . "\0x"] as $badPath) {
                try {
                    (new SqliteDriver())->connect(
                        new ConnectionOptions('sqlite', database: $badPath),
                        $this->loop,
                    );
                    self::fail('Expected path rejection');
                } catch (\InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        } finally {
            @unlink($link);
            @unlink($target);
        }
    }

    #[Test]
    public function validatesOptionValuesInDriver(): void
    {
        foreach ([
            ['journal_mode' => 'INVALID'],
            ['synchronous' => 'SOMETIMES'],
            ['foreign_keys' => 'maybe'],
        ] as $options) {
            try {
                (new SqliteDriver())->connect(
                    new ConnectionOptions('sqlite', options: $options),
                    $this->loop,
                );
                self::fail('Expected InvalidArgumentException for ' . \json_encode($options));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->runCoroutine(function (): void {
            $db = $this->connect(':memory:', ['foreign_keys' => 'false']);
            self::assertSame(0, (int) $db->query('PRAGMA foreign_keys')->scalar());
        });
    }

    #[Test]
    public function executesMultipleNonRowStatementsAndRejectsMultiSelect(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $db->execute('CREATE TABLE multi (id INTEGER PRIMARY KEY); INSERT INTO multi (id) VALUES (1); INSERT INTO multi (id) VALUES (2);');
            self::assertSame(2, (int) $db->query('SELECT COUNT(*) FROM multi')->scalar());

            try {
                $db->query('SELECT 1; SELECT 2');
                self::fail('Expected rejection of multiple row-returning statements');
            } catch (QueryException $error) {
                self::assertStringContainsString('multiple sql statements', strtolower($error->getMessage()));
            }
        });
    }

    #[Test]
    public function preservesDuplicateColumnNames(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $row = $db->query('SELECT 1 AS value, 2 AS value')->first();
            self::assertSame(['value' => 1, 'value__2' => 2], $row);
        });
    }

    #[Test]
    public function handlesQuotedStringsBackslashPercentAndParametersInLikeAndJson(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $row = $db->query(
                <<<'SQL'
SELECT 'foo\' || :value AS prefix,
       'it''s ?' AS quoted,
       '100%' AS pct,
       json_extract('{"key":"%value%"}', '$.key') AS json_value,
       :value AS duplicated,
       'line\n?end' AS newline
SQL,
                ['value' => 'bar'],
            )->first();
            self::assertSame([
                'prefix' => 'foo\\bar',
                'quoted' => "it's ?",
                'pct' => '100%',
                'json_value' => '%value%',
                'duplicated' => 'bar',
                'newline' => 'line\\n?end',
            ], $row);

            $matched = $db->query(
                "SELECT 'abc' LIKE :pattern AS matched, :value || '\\n' || '%' AS mixed",
                ['pattern' => '%bc', 'value' => "it's"],
            )->first();
            self::assertIsArray($matched);
            self::assertSame(1, $matched['matched']);
            self::assertSame('it\'s\\n%', $matched['mixed']);
        });
    }

}
