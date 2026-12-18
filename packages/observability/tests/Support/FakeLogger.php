<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Support;

use Psr\Log\AbstractLogger;
use Stringable;

final class FakeLogger extends AbstractLogger
{
    /**
     * @var list<array{level: mixed, message: string, context: array<array-key, mixed>}>
     */
    public array $records = [];

    public bool $throw = false;

    /**
     * @param array<array-key, mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        if ($this->throw) {
            throw new \RuntimeException('Logger failure');
        }

        $this->records[] = [
            'level' => $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}
