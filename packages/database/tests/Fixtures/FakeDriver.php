<?php

declare(strict_types=1);

namespace Renesans\Database\Tests\Fixtures;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\DriverInterface;
use Renesans\EventLoop\EventLoop;

final class FakeDriver implements DriverInterface
{
    /** @var list<FakeConnection> */
    public array $connections = [];

    public int $connectCalls = 0;

    public ?\Throwable $connectError = null;

    public ?ConnectionOptions $lastOptions = null;

    public ?EventLoop $lastLoop = null;

    /** @var (\Closure(FakeConnection): void)|null */
    public ?\Closure $onConnection = null;

    private int $nextId = 0;

    public function __construct(
        private readonly string $name = 'fake',
    ) {
    }

    public function connect(ConnectionOptions $options, ?EventLoop $loop = null): ConnectionInterface
    {
        $this->connectCalls++;
        $this->lastOptions = $options;
        $this->lastLoop = $loop;

        if ($this->connectError !== null) {
            throw $this->connectError;
        }

        $connection = new FakeConnection(++$this->nextId, $this->name);
        $this->connections[] = $connection;

        if ($this->onConnection !== null) {
            ($this->onConnection)($connection);
        }

        return $connection;
    }

    public function getName(): string
    {
        return $this->name;
    }
}
