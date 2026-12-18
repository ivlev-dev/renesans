<?php

declare(strict_types=1);

namespace Renesans\Mailer\Transport;

use Renesans\Mailer\Message;
use Renesans\Mailer\MessageRenderer;

final class MemoryTransport implements TransportInterface
{
    /**
     * @var list<Message>
     */
    private array $messages = [];

    /**
     * @var list<string>
     */
    private array $rendered = [];

    private readonly MessageRenderer $renderer;

    public function __construct(?MessageRenderer $renderer = null)
    {
        $this->renderer = $renderer ?? new MessageRenderer();
    }

    public function send(Message $message, ?string $mime = null): void
    {
        $this->messages[] = $message;
        $this->rendered[] = $mime ?? $this->renderer->render($message);
    }

    /**
     * @return list<Message>
     */
    public function messages(): array
    {
        return $this->messages;
    }

    /**
     * @return list<string>
     */
    public function rendered(): array
    {
        return $this->rendered;
    }

    public function last(): ?Message
    {
        $count = count($this->messages);

        return $count === 0 ? null : $this->messages[$count - 1];
    }

    public function lastRendered(): ?string
    {
        $count = count($this->rendered);

        return $count === 0 ? null : $this->rendered[$count - 1];
    }

    public function count(): int
    {
        return count($this->messages);
    }

    public function clear(): void
    {
        $this->messages = [];
        $this->rendered = [];
    }
}
