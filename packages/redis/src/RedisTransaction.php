<?php

declare(strict_types=1);

namespace Renesans\Redis;

final class RedisTransaction
{
    /** @var list<list<mixed>> */
    private array $commands = [];

    public function queue(string $name, mixed ...$args): void
    {
        if ($name === '') {
            throw new \InvalidArgumentException('Redis command name must not be empty');
        }

        $command = [$name];

        foreach ($args as $arg) {
            $command[] = $arg;
        }

        $this->commands[] = $command;
    }

    /**
     * @return list<list<mixed>>
     */
    public function commands(): array
    {
        return $this->commands;
    }

    public function isEmpty(): bool
    {
        return $this->commands === [];
    }
}
