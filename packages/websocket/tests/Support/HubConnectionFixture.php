<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests\Support;

use Renesans\WebSocket\Opcode;
use Renesans\WebSocket\WebSocketConnection;
use Renesans\WebSocket\WebSocketOptions;

require_once __DIR__ . '/ScriptedTransport.php';

final class HubConnectionFixture
{
    public readonly ScriptedTransport $transport;

    public readonly WebSocketConnection $connection;

    public function __construct()
    {
        $this->transport = new ScriptedTransport();
        $this->connection = new WebSocketConnection($this->transport, false, new WebSocketOptions());
    }

    /**
     * @return list<string>
     */
    public function payloads(): array
    {
        $payloads = [];

        foreach ($this->transport->writtenFrames(false) as $frame) {
            if ($frame->opcode === Opcode::Text) {
                $payloads[] = $frame->payload;
            }
        }

        return $payloads;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function events(): array
    {
        $events = [];

        foreach ($this->payloads() as $payload) {
            $decoded = \json_decode($payload, true, 512, \JSON_THROW_ON_ERROR);

            if (!\is_array($decoded)) {
                throw new \RuntimeException('Expected JSON object payload');
            }

            $events[] = $decoded;
        }

        return $events;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function eventsNamed(string $event): array
    {
        return \array_values(\array_filter(
            $this->events(),
            static fn (array $message): bool => ($message['event'] ?? null) === $event,
        ));
    }
}
