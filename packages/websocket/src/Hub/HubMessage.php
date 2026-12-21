<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Hub;

use JsonException;
use Renesans\WebSocket\Message;

final class HubMessage
{
    private const JSON_FLAGS = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES;

    public function __construct(
        public readonly string $event,
        public readonly mixed $data = null,
    ) {
        if ($event === '') {
            throw new \InvalidArgumentException('Event name must not be empty');
        }

        if (\strlen($event) > 128) {
            throw new \InvalidArgumentException('Event name must not exceed 128 bytes');
        }

        if (\preg_match('/[\x00-\x1F\x7F]/', $event) === 1) {
            throw new \InvalidArgumentException('Event name must not contain control characters');
        }
    }

    public static function fromJson(string $json): self
    {
        try {
            $decoded = \json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new \InvalidArgumentException('Invalid hub message JSON: ' . $error->getMessage(), 0, $error);
        }

        if (!\is_array($decoded)) {
            throw new \InvalidArgumentException('Hub message must be a JSON object');
        }

        $event = $decoded['event'] ?? null;

        if (!\is_string($event) || $event === '') {
            throw new \InvalidArgumentException('Hub message must contain a non-empty string "event" field');
        }

        return new self($event, \array_key_exists('data', $decoded) ? $decoded['data'] : null);
    }

    public static function fromMessage(Message $message): self
    {
        if (!$message->isText()) {
            throw new \InvalidArgumentException('Hub messages must be text frames');
        }

        return self::fromJson($message->payload);
    }

    public function toJson(): string
    {
        try {
            $encoded = \json_encode(
                ['event' => $this->event, 'data' => $this->data],
                self::JSON_FLAGS,
            );
        } catch (JsonException $error) {
            throw new \InvalidArgumentException('Unable to encode hub message: ' . $error->getMessage(), 0, $error);
        }

        return $encoded;
    }
}
