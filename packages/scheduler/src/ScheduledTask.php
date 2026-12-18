<?php

declare(strict_types=1);

namespace Renesans\Scheduler;

use Renesans\Scheduler\Exception\InvalidSchedulerException;

final class ScheduledTask
{
    public readonly CronExpression $expression;

    public readonly \Closure|JobInterface $handler;

    public readonly string $timezone;

    public function __construct(
        public readonly string $name,
        CronExpression|string $expression,
        callable|JobInterface $handler,
        ?string $timezone = null,
        public readonly bool $withoutOverlapping = false,
        public readonly int $lockTtlSeconds = 300,
    ) {
        if (\trim($this->name) === '') {
            throw new InvalidSchedulerException('Task name must not be empty');
        }

        if ($this->lockTtlSeconds <= 0) {
            throw new InvalidSchedulerException('Task lock TTL must be a positive number of seconds');
        }

        if ($timezone !== null) {
            try {
                new \DateTimeZone($timezone);
            } catch (\Throwable $error) {
                throw new InvalidSchedulerException("Invalid timezone '{$timezone}'", 0, $error);
            }
        }

        if ($expression instanceof CronExpression) {
            $this->expression = $expression;
            $this->timezone = $timezone ?? $expression->timezone();
        } else {
            $this->timezone = $timezone ?? 'UTC';
            $this->expression = new CronExpression($expression, $this->timezone);
        }

        $this->handler = $handler instanceof JobInterface ? $handler : \Closure::fromCallable($handler);
    }
}
