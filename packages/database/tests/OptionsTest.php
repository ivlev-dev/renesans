<?php

declare(strict_types=1);

namespace Renesans\Database\Tests;

require_once __DIR__ . '/DatabaseTestCase.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\PoolOptions;

final class OptionsTest extends DatabaseTestCase
{
    #[Test]
    public function itCreatesConnectionOptionsWithDefaults(): void
    {
        $options = new ConnectionOptions('pgsql');

        self::assertSame('pgsql', $options->driver);
        self::assertSame('127.0.0.1', $options->host);
        self::assertSame(0, $options->port);
        self::assertSame('', $options->database);
        self::assertSame('', $options->username);
        self::assertSame('', $options->password);
        self::assertSame([], $options->options);
        self::assertNull($options->getOption('missing'));
        self::assertSame('fallback', $options->getOption('missing', 'fallback'));
    }

    #[Test]
    public function itRejectsEmptyDriver(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ConnectionOptions('');
    }

    #[Test]
    public function itRejectsWhitespaceDriver(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ConnectionOptions('   ');
    }

    #[Test]
    public function itBuildsConnectionOptionsFromArray(): void
    {
        $options = ConnectionOptions::fromArray([
            'driver' => 'mysql',
            'host' => 'db.local',
            'port' => 3307,
            'database' => 'app',
            'user' => 'root',
            'password' => 'secret',
            'options' => ['charset' => 'utf8mb4'],
            'sslmode' => 'require',
        ]);

        self::assertSame('mysql', $options->driver);
        self::assertSame('db.local', $options->host);
        self::assertSame(3307, $options->port);
        self::assertSame('app', $options->database);
        self::assertSame('root', $options->username);
        self::assertSame('secret', $options->password);
        self::assertSame('utf8mb4', $options->getOption('charset'));
        self::assertSame('require', $options->getOption('sslmode'));
    }

    #[Test]
    public function itPrefersUsernameOverUserAlias(): void
    {
        $options = ConnectionOptions::fromArray([
            'driver' => 'pgsql',
            'username' => 'primary',
            'user' => 'alias',
        ]);

        self::assertSame('primary', $options->username);
    }

    #[Test]
    public function itRequiresDriverInArray(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ConnectionOptions::fromArray(['host' => 'localhost']);
    }

    #[Test]
    public function itRejectsNonArrayOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ConnectionOptions::fromArray(['driver' => 'pgsql', 'options' => 'bad']);
    }

    #[Test]
    public function itCreatesPoolOptionsWithDefaults(): void
    {
        $options = new PoolOptions();

        self::assertSame(10, $options->maxConnections);
        self::assertSame(0, $options->minConnections);
        self::assertSame(10, $options->maxIdle);
        self::assertSame(60.0, $options->idleTimeout);
        self::assertSame(0.0, $options->maxLifetime);
        self::assertSame(5.0, $options->acquireTimeout);
    }

    #[Test]
    public function itRejectsInvalidMaxConnections(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PoolOptions(maxConnections: 0);
    }

    #[Test]
    public function itRejectsNegativeMinConnections(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PoolOptions(minConnections: -1);
    }

    #[Test]
    public function itRejectsMinConnectionsAboveMaxConnections(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PoolOptions(maxConnections: 2, minConnections: 3);
    }

    #[Test]
    public function itRejectsNegativeMaxIdle(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PoolOptions(maxIdle: -1);
    }

    #[Test]
    public function itRejectsNegativeIdleTimeout(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PoolOptions(idleTimeout: -0.1);
    }

    #[Test]
    public function itRejectsInfiniteMaxLifetime(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PoolOptions(maxLifetime: INF);
    }

    #[Test]
    public function itRejectsNanAcquireTimeout(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PoolOptions(acquireTimeout: NAN);
    }
}
