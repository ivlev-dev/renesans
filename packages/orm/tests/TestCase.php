<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Orm\EntityManager;
use Renesans\Orm\EventManager;
use Renesans\Orm\SchemaTool;

require_once __DIR__ . '/Fixtures/Entities.php';
require_once __DIR__ . '/Fixtures/FakeConnection.php';
require_once __DIR__ . '/Fixtures/CountingConnection.php';

abstract class TestCase extends BaseTestCase
{
    protected EventLoop $loop;

    /** @var list<ConnectionInterface> */
    protected array $connections = [];

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
        $this->connections = [];
        $this->tempFiles = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            try {
                if (!$connection->isClosed()) {
                    CoroutineRunner::run(function () use ($connection): void {
                        if (!$connection->isClosed()) {
                            $connection->close();
                        }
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
        Loop::reset();
        parent::tearDown();
    }

    protected function runCoroutine(callable $callback): mixed
    {
        return CoroutineRunner::run($callback, $this->loop);
    }

    protected function tempDatabasePath(): string
    {
        $path = sys_get_temp_dir() . '/renesans-orm-' . bin2hex(random_bytes(8)) . '.sqlite';
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * @return list<string>
     */
    protected function defaultClasses(): array
    {
        return [
            Fixtures\User::class,
            Fixtures\Post::class,
            Fixtures\Comment::class,
            Fixtures\Profile::class,
            Fixtures\Tag::class,
            Fixtures\CompositeKey::class,
            Fixtures\FinalEntity::class,
            Fixtures\EagerPost::class,
            Fixtures\EagerComment::class,
            Fixtures\ChildEntity::class,
        ];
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

    /**
     * @param list<string> $classes
     */
    protected function createManager(array $classes, ?ConnectionInterface $connection = null, ?EventManager $events = null): EntityManager
    {
        $connection ??= $this->sqliteConnection();
        $manager = new EntityManager($connection, null, $events);
        (new SchemaTool($manager, $classes))->createSchema();

        return $manager;
    }
}
