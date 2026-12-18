<?php

declare(strict_types=1);

namespace Renesans\Queue;

interface JobSerializerInterface
{
    public function encode(QueueMessage $message): string;

    public function decode(string $encoded): QueueMessage;

    /**
     * @param array<string, mixed> $payload
     */
    public function encodePayload(array $payload): string;

    /**
     * @return array<string, mixed>
     */
    public function decodePayload(string $payload): array;
}
