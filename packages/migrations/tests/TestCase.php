<?php

declare(strict_types=1);

namespace Renesans\Migrations\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;

require_once __DIR__ . '/Fixtures/DiffEntities.php';
require_once __DIR__ . '/Fixtures/MigrationsFixture.php';
require_once __DIR__ . '/Fixtures/SeedersFixture.php';

abstract class TestCase extends BaseTestCase
{
    protected EventLoop $loop;

    /** @var list<ConnectionInterface> */
    protected array $connections = [];

    /** @var list<string> */
    private array $tempFiles = [];

    /** @var list<string> */
    private array $tempDirectories = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
        $this->connections = [];
        $this->tempFiles = [];
        $this->tempDirectories = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            try {
                if (!$connection->isClosed()) {
                    CoroutineRunner::run(function () use ($connection): void {
                        $connection->close();
                    }, $this->loop);
                }
            } catch (\Throwable) {
            }
        }

        $this->connections = [];

        foreach ($this->tempFiles as $file) {
            foreach ([$file, $file . '-wal', $file . '-shm', $file . '-journal'] as $candidate) {
                if (is_file($candidate)) {
                    @unlink($candidate);
                }
            }
        }

        $this->tempFiles = [];

        foreach ($this->tempDirectories as $directory) {
            self::removeDirectory($directory);
        }

        $this->tempDirectories = [];
        Loop::reset();
        parent::tearDown();
    }

    protected function runCoroutine(callable $callback): mixed
    {
        return CoroutineRunner::run($callback, $this->loop);
    }

    protected function tempDatabasePath(): string
    {
        $path = sys_get_temp_dir() . '/renesans-migrations-' . bin2hex(random_bytes(8)) . '.sqlite';
        $this->tempFiles[] = $path;

        return $path;
    }

    protected function tempDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/renesans-migrations-dir-' . bin2hex(random_bytes(8));

        if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
            self::fail('Unable to create temp directory');
        }

        $this->tempDirectories[] = $directory;

        return $directory;
    }

    protected function sqliteConnection(?string $path = null): ConnectionInterface
    {
        $path ??= $this->tempDatabasePath();
        $connection = (new SqliteDriver())->connect(
            new ConnectionOptions(driver: 'sqlite', database: $path),
            $this->loop,
        );
        $this->connections[] = $connection;

        return $connection;
    }

    protected function connectionForDriver(string $driver): ConnectionInterface
    {
        if ($driver === 'sqlite') {
            return $this->sqliteConnection();
        }

        $class = match ($driver) {
            'pgsql' => 'Renesans\\Database\\Postgres\\PostgresDriver',
            'mysql' => 'Renesans\\Database\\Mysql\\MysqlDriver',
            default => null,
        };

        if ($class === null || !class_exists($class)) {
            self::markTestSkipped("Driver class for {$driver} is not available");
        }

        $options = new ConnectionOptions(
            $driver,
            $this->env($driver === 'pgsql' ? 'POSTGRES_HOST' : 'MYSQL_HOST', $driver === 'pgsql' ? 'postgres' : 'mysql'),
            (int) $this->env($driver === 'pgsql' ? 'POSTGRES_PORT' : 'MYSQL_PORT', $driver === 'pgsql' ? '5432' : '3306'),
            $this->env($driver === 'pgsql' ? 'POSTGRES_DB' : 'MYSQL_DATABASE', 'renesans'),
            $this->env($driver === 'pgsql' ? 'POSTGRES_USER' : 'MYSQL_USER', 'renesans'),
            $this->env($driver === 'pgsql' ? 'POSTGRES_PASSWORD' : 'MYSQL_PASSWORD', 'renesans'),
            [
                'connect_timeout' => 2.0,
                'request_timeout' => 3.0,
                'allow_public_key_retrieval' => $driver === 'mysql',
            ],
        );

        try {
            $instance = new $class();
            $connection = $instance->connect($options, $this->loop);
        } catch (ConnectionException) {
            self::markTestSkipped("Database server for {$driver} is not available");
        }

        $this->connections[] = $connection;

        return $connection;
    }

    protected function env(string $name, string $default): string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? $default : $value;
    }

    /**
     * @param list<string> $upSql
     * @param list<string> $downSql
     */
    protected function writeMigration(
        string $directory,
        string $version,
        string $description,
        array $upSql = [],
        array $downSql = [],
    ): string {
        $path = rtrim($directory, '/\\') . '/' . $version . '.php';
        $upExport = var_export($upSql, true);
        $downExport = var_export($downSql, true);
        $descriptionExport = var_export($description, true);
        $content = "<?php\n\ndeclare(strict_types=1);\n\n"
            . "use Renesans\\Migrations\\AbstractMigration;\n\n"
            . "return new class extends AbstractMigration {\n"
            . "    public function getDescription(): string\n    {\n        return {$descriptionExport};\n    }\n\n"
            . "    public function upSql(): array\n    {\n        return {$upExport};\n    }\n\n"
            . "    public function downSql(): array\n    {\n        return {$downExport};\n    }\n"
            . "};\n";
        file_put_contents($path, $content);

        return $path;
    }

    private static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $items = scandir($directory);

        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory . \DIRECTORY_SEPARATOR . $item;

            if (is_dir($path)) {
                self::removeDirectory($path);
                continue;
            }

            @unlink($path);
        }

        @rmdir($directory);
    }
}
