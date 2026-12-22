<?php

declare(strict_types=1);

namespace Renesans\Http\Sse;

use InvalidArgumentException;
use JsonException;

/**
 * Immutable Server-Sent Event according to the WHATWG EventSource format.
 */
final readonly class SseEvent
{
    public function __construct(
        public string $data = '',
        public ?string $id = null,
        public ?string $event = null,
        public ?int $retry = null,
        public ?string $comment = null,
    ) {
        if ($id !== null) {
            self::assertSingleLine($id, 'SSE event id');
        }

        if ($event !== null) {
            self::assertSingleLine($event, 'SSE event name');
        }

        if ($retry !== null && $retry < 0) {
            throw new InvalidArgumentException('SSE retry must be a non-negative integer');
        }

        if ($comment !== null) {
            self::assertComment($comment);
        }
    }

    public static function message(
        string $data,
        ?string $event = null,
        ?string $id = null,
        ?int $retry = null,
    ): self {
        return new self($data, $id, $event, $retry);
    }

    /**
     * @param array<array-key, mixed> $payload
     * @throws JsonException
     */
    public static function json(
        array $payload,
        ?string $event = null,
        ?string $id = null,
        ?int $retry = null,
    ): self {
        return new self(
            \json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
            $id,
            $event,
            $retry,
        );
    }

    public static function comment(string $comment): self
    {
        return new self('', null, null, null, $comment);
    }

    /**
     * Serializes the event including the terminating blank line.
     */
    public function format(): string
    {
        $lines = [];

        if ($this->comment !== null) {
            foreach (self::splitLines($this->comment) as $line) {
                $lines[] = ': ' . $line;
            }
        }

        if ($this->id !== null) {
            $lines[] = 'id: ' . $this->id;
        }

        if ($this->event !== null) {
            $lines[] = 'event: ' . $this->event;
        }

        if ($this->retry !== null) {
            $lines[] = 'retry: ' . $this->retry;
        }

        if ($this->data !== '' || $this->comment === null) {
            foreach (self::splitLines($this->data) as $line) {
                $lines[] = 'data: ' . $line;
            }
        }

        return \implode("\n", $lines) . "\n\n";
    }

    /**
     * @return list<string>
     */
    private static function splitLines(string $value): array
    {
        $parts = \preg_split("/\r\n|\n|\r/", $value);

        return $parts === false ? [$value] : $parts;
    }

    private static function assertSingleLine(string $value, string $label): void
    {
        if (\preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException($label . ' must not contain control characters');
        }
    }

    private static function assertComment(string $value): void
    {
        if (\preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException('SSE comment must not contain control characters other than newlines');
        }
    }
}
