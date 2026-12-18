<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Database\CoroutineRunner;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Queue\QueueMessage;

abstract class QueueTestCase extends TestCase
{
    protected EventLoop $loop;

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        Loop::reset();
    }

    protected function runCoroutine(callable $callback): mixed
    {
        return CoroutineRunner::run($callback, $this->loop);
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected function message(
        string $id,
        string $queue = 'default',
        int $availableAt = 1000,
        array $payload = ['value' => 1],
        int $maxAttempts = 3,
        int $createdAt = 1000,
    ): QueueMessage {
        return new QueueMessage(
            id: $id,
            queue: $queue,
            jobClass: 'test.job',
            payload: $payload,
            attempts: 0,
            maxAttempts: $maxAttempts,
            availableAt: $availableAt,
            createdAt: $createdAt,
        );
    }
}
