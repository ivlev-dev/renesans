<?php

declare(strict_types=1);

namespace Renesans\Logger;

use DateTimeImmutable;

final class LogRecord
{
    public readonly DateTimeImmutable $timestamp;

    public readonly string $channel;

    public readonly string $level;

    public readonly string $message;

    /**
     * @var array<string, mixed>
     */
    public readonly array $context;

    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        string $channel,
        string $level,
        string $message,
        array $context = [],
        ?DateTimeImmutable $timestamp = null,
    ) {
        $this->timestamp = $timestamp ?? new DateTimeImmutable();
        $this->channel = $channel;
        $this->level = strtolower($level);
        $this->message = $message;
        $this->context = $context;
    }
}
