<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests\Support;

use Renesans\Queue\JobInterface;

final class TestJob implements JobInterface
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        private readonly array $payload = ['name' => 'test'],
    ) {
    }

    public function payload(): array
    {
        return $this->payload;
    }

    public function handle(): mixed
    {
        return null;
    }
}
