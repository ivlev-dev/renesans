<?php

declare(strict_types=1);

namespace Renesans\Observability\Tracing;

use Closure;
use InvalidArgumentException;
use Throwable;

final class Span
{
    private readonly float $startTime;

    private ?float $endTime = null;

    /**
     * @var array<string, string|int|float|bool>
     */
    private array $attributes = [];

    /**
     * @var list<SpanEvent>
     */
    private array $events = [];

    private SpanStatus $status = SpanStatus::Unset;

    private ?string $statusDescription = null;

    private readonly ClockInterface $clock;

    /**
     * @var (Closure(Span): void)|null
     */
    private readonly ?Closure $onEnd;

    /**
     * @param callable(Span): void|null $onEnd
     * @param array<string, string|int|float|bool> $attributes
     */
    public function __construct(
        private string $name,
        private readonly SpanKind $kind,
        private readonly SpanContext $context,
        private readonly ?SpanContext $parentContext = null,
        ?float $startTime = null,
        ?callable $onEnd = null,
        ?ClockInterface $clock = null,
        array $attributes = [],
    ) {
        $this->clock = $clock ?? new SystemClock();
        $this->startTime = $startTime ?? $this->clock->now();
        $this->onEnd = $onEnd === null
            ? null
            : ($onEnd instanceof Closure ? $onEnd : Closure::fromCallable($onEnd));

        if ($attributes !== []) {
            foreach ($attributes as $key => $value) {
                if (self::isBlank($key)) {
                    throw new InvalidArgumentException('Span attribute key must not be empty');
                }

                $this->attributes[$key] = $value;
            }
        }
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function updateName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getKind(): SpanKind
    {
        return $this->kind;
    }

    public function getContext(): SpanContext
    {
        return $this->context;
    }

    public function getParentContext(): ?SpanContext
    {
        return $this->parentContext;
    }

    public function isSampled(): bool
    {
        return $this->context->isSampled();
    }

    public function getStartTime(): float
    {
        return $this->startTime;
    }

    public function getEndTime(): ?float
    {
        return $this->endTime;
    }

    public function isEnded(): bool
    {
        return $this->endTime !== null;
    }

    public function durationSeconds(): ?float
    {
        if ($this->endTime === null) {
            return null;
        }

        return $this->endTime - $this->startTime;
    }

    public function setAttribute(string $key, string|int|float|bool $value): self
    {
        if (self::isBlank($key)) {
            throw new InvalidArgumentException('Span attribute key must not be empty');
        }

        $this->attributes[$key] = $value;

        return $this;
    }

    /**
     * @param array<string, string|int|float|bool> $attributes
     */
    public function setAttributes(array $attributes): self
    {
        foreach ($attributes as $key => $value) {
            if (self::isBlank($key)) {
                throw new InvalidArgumentException('Span attribute key must not be empty');
            }

            $this->attributes[$key] = $value;
        }

        return $this;
    }

    public function getAttribute(string $key): string|int|float|bool|null
    {
        return $this->attributes[$key] ?? null;
    }

    /**
     * @return array<string, string|int|float|bool>
     */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    /**
     * @param array<string, string|int|float|bool> $attributes
     */
    public function addEvent(string $name, array $attributes = [], ?float $timestamp = null): self
    {
        if (self::isBlank($name)) {
            throw new InvalidArgumentException('Span event name must not be empty');
        }

        $this->events[] = new SpanEvent($name, $timestamp ?? $this->clock->now(), $attributes);

        return $this;
    }

    /**
     * @return list<SpanEvent>
     */
    public function getEvents(): array
    {
        return $this->events;
    }

    /**
     * @param array<string, string|int|float|bool> $attributes
     */
    public function recordException(Throwable $exception, ?float $timestamp = null, array $attributes = []): self
    {
        $eventAttributes = [
            'exception.type' => $exception::class,
            'exception.message' => $exception->getMessage(),
            'exception.stacktrace' => $exception->getTraceAsString(),
        ];

        foreach ($attributes as $key => $value) {
            $eventAttributes[$key] = $value;
        }

        $this->addEvent('exception', $eventAttributes, $timestamp);

        if ($this->status !== SpanStatus::Error) {
            $this->setStatus(SpanStatus::Error, $exception->getMessage());
        }

        return $this;
    }

    public function setStatus(SpanStatus $status, ?string $description = null): self
    {
        $this->status = $status;
        $this->statusDescription = $description;

        return $this;
    }

    public function getStatus(): SpanStatus
    {
        return $this->status;
    }

    public function getStatusDescription(): ?string
    {
        return $this->statusDescription;
    }

    private static function isBlank(string $value): bool
    {
        return $value === '' || strspn($value, " \t\n\r\0\x0B") === strlen($value);
    }

    public function end(?float $endTime = null): void
    {
        if ($this->endTime !== null) {
            return;
        }

        $this->endTime = $endTime ?? $this->clock->now();
        $onEnd = $this->onEnd;

        if ($onEnd === null) {
            return;
        }

        try {
            $onEnd($this);
        } catch (Throwable) {
            // Span end callback failure must not break instrumentation.
        }
    }
}
