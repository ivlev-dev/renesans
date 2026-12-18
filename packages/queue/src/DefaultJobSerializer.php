<?php

declare(strict_types=1);

namespace Renesans\Queue;

use JsonException;
use Renesans\Queue\Exception\InvalidJobException;
use Renesans\Queue\Exception\InvalidQueueMessageException;

final class DefaultJobSerializer implements JobSerializerInterface
{
    public function encode(QueueMessage $message): string
    {
        try {
            return json_encode(
                $message,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException $error) {
            throw new InvalidJobException('Unable to encode queue message payload: ' . $error->getMessage(), 0, $error);
        }
    }

    public function decode(string $encoded): QueueMessage
    {
        try {
            $data = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new InvalidQueueMessageException('Invalid queue message JSON: ' . $error->getMessage(), 0, $error);
        }

        if (!is_array($data)) {
            throw new InvalidQueueMessageException('Queue message JSON must decode to an object');
        }

        /** @var array<string, mixed> $data */
        return QueueMessage::fromArray($data);
    }

    public function encodePayload(array $payload): string
    {
        try {
            return json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException $error) {
            throw new InvalidJobException('Unable to encode job payload: ' . $error->getMessage(), 0, $error);
        }
    }

    public function decodePayload(string $payload): array
    {
        try {
            $data = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new InvalidQueueMessageException('Invalid queue payload JSON: ' . $error->getMessage(), 0, $error);
        }

        if (!is_array($data)) {
            throw new InvalidQueueMessageException('Queue payload JSON must decode to an array');
        }

        /** @var array<string, mixed> $data */
        return $data;
    }
}
