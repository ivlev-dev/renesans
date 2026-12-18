<?php

declare(strict_types=1);

namespace Renesans\Events;

use Renesans\Events\Exception\InvalidEventException;

final class NamedEvent implements EventInterface, StoppableEventInterface
{
    private bool $propagationStopped = false;

    /** @var array<string, mixed> */
    private readonly array $payload;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        private readonly string $name,
        array $payload = [],
    ) {
        if (\trim($name) === '') {
            throw new InvalidEventException('Event name must not be empty');
        }

        $this->payload = $payload;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->payload;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return \array_key_exists($key, $this->payload) ? $this->payload[$key] : $default;
    }

    public function has(string $key): bool
    {
        return \array_key_exists($key, $this->payload);
    }

    public function isPropagationStopped(): bool
    {
        return $this->propagationStopped;
    }

    public function stopPropagation(): void
    {
        $this->propagationStopped = true;
    }
}
