<?php

declare(strict_types=1);

namespace Renesans\Logger\Tests\Fixtures;

use JsonSerializable;
use Renesans\Logger\HandlerInterface;
use Renesans\Logger\LogRecord;
use RuntimeException;
use Stringable;

final class RecordingHandler implements HandlerInterface
{
    /**
     * @var list<LogRecord>
     */
    public array $records = [];

    public int $closeCount = 0;

    public function handle(LogRecord $record): void
    {
        $this->records[] = $record;
    }

    public function close(): void
    {
        $this->closeCount++;
    }
}

final class ThrowingHandler implements HandlerInterface
{
    public function handle(LogRecord $record): void
    {
        throw new RuntimeException('handler failed');
    }

    public function close(): void
    {
    }
}

final class StringableValue implements Stringable
{
    public function __construct(private readonly string $value)
    {
    }

    public function __toString(): string
    {
        return $this->value;
    }
}

final class ThrowingStringable implements Stringable
{
    public function __toString(): string
    {
        throw new RuntimeException('cannot stringify');
    }
}

final class RecursiveValue
{
    public mixed $self = null;

    public string $name = 'root';
}

final class DagNode
{
    public mixed $first = null;

    public mixed $second = null;

    public string $name = 'node';
}

final class CountedDagNode implements JsonSerializable
{
    public static int $expansions = 0;

    public ?CountedDagNode $child = null;

    public string $name = 'counted';

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        self::$expansions++;

        return ['name' => $this->name, 'first' => $this->child, 'second' => $this->child];
    }
}

final class JsonValue implements JsonSerializable
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(private readonly array $data)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->data;
    }
}
