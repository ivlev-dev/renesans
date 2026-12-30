<?php

declare(strict_types=1);

namespace Renesans\WebSocket;

use Psr\Http\Message\ServerRequestInterface;
use Renesans\Coroutine\Mutex;
use Renesans\WebSocket\Exception\ConnectionClosedException;
use Renesans\WebSocket\Exception\MessageTooBigException;
use Renesans\WebSocket\Exception\ProtocolException;
use Renesans\WebSocket\Exception\TimeoutException;
use Renesans\WebSocket\Exception\WebSocketException;
use Renesans\WebSocket\Internal\Frame;
use Renesans\WebSocket\Internal\FrameCodec;
use Renesans\WebSocket\Internal\FrameParser;
use Renesans\WebSocket\Internal\Transport;
use Renesans\WebSocket\Internal\Utf8Validator;

final class WebSocketConnection
{
    private const MAX_CONTROL_PAYLOAD = 125;

    private readonly FrameParser $parser;

    private readonly Mutex $writeMutex;

    private string $initialBuffer;

    private bool $initialConsumed = false;

    /** @var list<Frame> */
    private array $pendingFrames = [];

    private int $pendingIndex = 0;

    private bool $closed = false;

    private bool $closeSent = false;

    private bool $closeReceived = false;

    private ?Opcode $fragmentOpcode = null;

    /** @var list<string> */
    private array $fragmentChunks = [];

    private int $fragmentLength = 0;

    private ?Utf8Validator $textValidator = null;

    /**
     * @internal
     */
    public function __construct(
        private readonly Transport $transport,
        private readonly bool $isClient,
        private readonly WebSocketOptions $options,
        string $initialBuffer = '',
        private readonly ?ServerRequestInterface $request = null,
        private readonly ?string $subprotocol = null,
    ) {
        $this->parser = new FrameParser(!$isClient, $options->maxFrameBytes);
        $this->writeMutex = new Mutex();
        $this->initialBuffer = $initialBuffer;
    }

    /**
     * @throws TimeoutException
     * @throws ProtocolException
     */
    public function receive(?float $timeout = null): ?Message
    {
        if ($timeout !== null && (!\is_finite($timeout) || $timeout < 0.0)) {
            throw new \InvalidArgumentException('Timeout must be a finite non-negative number');
        }

        if ($this->closed || $this->transport->isClosed()) {
            $this->markClosed();

            return null;
        }

        $deadline = $timeout === null || $timeout === 0.0
            ? null
            : (int) (\hrtime(true) + (int) ($timeout * 1_000_000_000));

        while (true) {
            $frame = $this->dequeueFrame();

            if ($frame === null) {
                if (!$this->initialConsumed) {
                    $this->initialConsumed = true;
                    $chunk = $this->initialBuffer;
                    $this->initialBuffer = '';

                    if ($chunk !== '') {
                        $this->enqueueFrames($this->parseChunk($chunk));
                        continue;
                    }
                }

                $remaining = self::remaining($deadline);

                if ($remaining !== null && $remaining <= 0.0) {
                    throw new TimeoutException('Receive timed out');
                }

                $chunk = $this->transport->read($remaining);

                if ($chunk === '') {
                    $this->markClosed();

                    return null;
                }

                $this->enqueueFrames($this->parseChunk($chunk));
                continue;
            }

            $message = $this->handleFrame($frame);

            if ($message !== null) {
                return $message;
            }

            if ($this->closeReceived && $this->closed) {
                return null;
            }
        }
    }

    public function send(Message $message): void
    {
        if ($message->isText() && !self::isValidUtf8($message->payload)) {
            throw new \InvalidArgumentException('Text message payload must be valid UTF-8');
        }

        $this->sendMessage($message->opcode, $message->payload);
    }

    public function sendText(string $text): void
    {
        if (!self::isValidUtf8($text)) {
            throw new \InvalidArgumentException('Text message payload must be valid UTF-8');
        }

        $this->sendMessage(Opcode::Text, $text);
    }

    public function sendPrevalidatedText(string $text): void
    {
        $this->sendMessage(Opcode::Text, $text);
    }

    public function sendBinary(string $data): void
    {
        $this->sendMessage(Opcode::Binary, $data);
    }

    public function ping(string $payload = ''): void
    {
        if (\strlen($payload) > self::MAX_CONTROL_PAYLOAD) {
            throw new \InvalidArgumentException('Control frame payload must not exceed 125 bytes');
        }

        $this->sendFrame(Opcode::Ping, $payload);
    }

    public function pong(string $payload = ''): void
    {
        if (\strlen($payload) > self::MAX_CONTROL_PAYLOAD) {
            throw new \InvalidArgumentException('Control frame payload must not exceed 125 bytes');
        }

        $this->sendFrame(Opcode::Pong, $payload);
    }

    public function close(int $code = 1000, string $reason = ''): void
    {
        CloseCode::assertValid($code);

        if (\strlen($reason) > 123) {
            throw new \InvalidArgumentException('Close reason must not exceed 123 bytes');
        }

        if (!self::isValidUtf8($reason)) {
            throw new \InvalidArgumentException('Close reason must be valid UTF-8');
        }

        if ($this->closed) {
            return;
        }

        if ($this->closeSent) {
            $this->markClosed();

            return;
        }

        $this->trySendClose(\pack('n', $code) . $reason);
        $this->markClosed();
    }

    public function isClosed(): bool
    {
        return $this->closed || $this->transport->isClosed();
    }

    public function getSubprotocol(): ?string
    {
        return $this->subprotocol;
    }

    public function getRequest(): ?ServerRequestInterface
    {
        return $this->request;
    }

    public function getRemoteAddress(): ?string
    {
        return $this->transport->getRemoteAddress();
    }

    private function handleFrame(Frame $frame): ?Message
    {
        switch ($frame->opcode) {
            case Opcode::Ping:
                if ($this->options->autoPong) {
                    try {
                        $this->sendFrame(Opcode::Pong, $frame->payload);
                    } catch (ConnectionClosedException) {
                        // Peer closed while sending automatic pong; ignore.
                    }
                }

                return null;

            case Opcode::Pong:
                return null;

            case Opcode::Close:
                $this->handleClose($frame->payload);

                return null;

            case Opcode::Text:
            case Opcode::Binary:
                if ($this->fragmentOpcode !== null) {
                    $this->failProtocol(new ProtocolException('New data frame received before fragmented message completed', 1002));
                }

                if (\strlen($frame->payload) > $this->options->maxMessageBytes) {
                    $this->failProtocol(new MessageTooBigException(
                        \sprintf(
                            'Message of %d bytes exceeds limit of %d bytes',
                            \strlen($frame->payload),
                            $this->options->maxMessageBytes,
                        ),
                    ));
                }

                if ($frame->fin) {
                    return $this->finishMessage($frame->opcode, $frame->payload, false);
                }

                $this->fragmentOpcode = $frame->opcode;
                $this->fragmentChunks = [$frame->payload];
                $this->fragmentLength = \strlen($frame->payload);

                if ($frame->opcode === Opcode::Text) {
                    $validator = new Utf8Validator();

                    if (!$validator->feed($frame->payload, false)) {
                        $this->failProtocol(new ProtocolException('Text message payload is not valid UTF-8', 1007));
                    }

                    $this->textValidator = $validator;
                }

                return null;

            case Opcode::Continuation:
                if ($this->fragmentOpcode === null) {
                    $this->failProtocol(new ProtocolException('Unexpected continuation frame', 1002));
                }

                $newLength = $this->fragmentLength + \strlen($frame->payload);

                if ($newLength > $this->options->maxMessageBytes) {
                    $this->failProtocol(new MessageTooBigException(
                        \sprintf(
                            'Message of %d bytes exceeds limit of %d bytes',
                            $newLength,
                            $this->options->maxMessageBytes,
                        ),
                    ));
                }

                if ($this->textValidator !== null && !$this->textValidator->feed($frame->payload, $frame->fin)) {
                    $this->failProtocol(new ProtocolException('Text message payload is not valid UTF-8', 1007));
                }

                $this->fragmentChunks[] = $frame->payload;
                $this->fragmentLength = $newLength;

                if ($frame->fin) {
                    $opcode = $this->fragmentOpcode;
                    $payload = \count($this->fragmentChunks) === 1
                        ? $this->fragmentChunks[0]
                        : \implode('', $this->fragmentChunks);
                    $this->fragmentOpcode = null;
                    $this->fragmentChunks = [];
                    $this->fragmentLength = 0;
                    $this->textValidator = null;

                    return $this->finishMessage($opcode, $payload, true);
                }

                return null;
        }
    }

    private function isSendClosed(): bool
    {
        return $this->closed || $this->closeSent || $this->transport->isClosed();
    }

    private function finishMessage(Opcode $opcode, string $payload, bool $validated): Message
    {
        if (!$validated && $opcode === Opcode::Text && !self::isValidUtf8($payload)) {
            $this->failProtocol(new ProtocolException('Text message payload is not valid UTF-8', 1007));
        }

        return new Message($opcode, $payload);
    }

    private function handleClose(string $payload): void
    {
        $length = \strlen($payload);

        if ($length === 1) {
            $this->failProtocol(new ProtocolException('Close frame payload must be empty or at least 2 bytes', 1002));
        }

        $responsePayload = '';

        if ($length >= 2) {
            $unpacked = \unpack('ncode', \substr($payload, 0, 2));
            if ($unpacked === false) {
                $this->failProtocol(new ProtocolException('Invalid close frame payload', 1002));
            }
            $code = $unpacked['code'];

            if (!CloseCode::isValid($code)) {
                $this->failProtocol(new ProtocolException(\sprintf('Invalid close code received: %d', $code), 1002));
            }

            $reason = \substr($payload, 2);

            if (!self::isValidUtf8($reason)) {
                $this->failProtocol(new ProtocolException('Close reason is not valid UTF-8', 1007));
            }

            $responsePayload = $payload;
        }

        $this->closeReceived = true;

        if (!$this->closeSent) {
            $this->trySendClose($responsePayload);
        }

        $this->markClosed();
    }

    /**
     * @return list<Frame>
     */
    private function parseChunk(string $chunk): array
    {
        try {
            return $this->parser->push($chunk);
        } catch (ProtocolException $error) {
            $this->failProtocol($error);
        }
    }

    private function dequeueFrame(): ?Frame
    {
        if ($this->pendingIndex < \count($this->pendingFrames)) {
            $frame = $this->pendingFrames[$this->pendingIndex++];

            if ($this->pendingIndex >= \count($this->pendingFrames)) {
                $this->pendingFrames = [];
                $this->pendingIndex = 0;
            }

            return $frame;
        }

        $this->pendingFrames = [];
        $this->pendingIndex = 0;

        return null;
    }

    /**
     * @param list<Frame> $frames
     */
    private function enqueueFrames(array $frames): void
    {
        if ($frames === []) {
            return;
        }

        $count = \count($this->pendingFrames);

        if ($this->pendingIndex >= $count) {
            $this->pendingFrames = $frames;
            $this->pendingIndex = 0;

            return;
        }

        if ($this->pendingIndex > 64 && $this->pendingIndex * 2 >= $count) {
            $this->pendingFrames = \array_slice($this->pendingFrames, $this->pendingIndex);
            $this->pendingIndex = 0;
        }

        foreach ($frames as $frame) {
            $this->pendingFrames[] = $frame;
        }
    }

    private function sendMessage(Opcode $opcode, string $payload): void
    {
        $length = \strlen($payload);

        if ($length > $this->options->maxMessageBytes) {
            throw new MessageTooBigException(\sprintf(
                'Message of %d bytes exceeds limit of %d bytes',
                $length,
                $this->options->maxMessageBytes,
            ));
        }

        if ($this->closed || $this->closeSent) {
            throw new ConnectionClosedException('Connection is closed');
        }

        try {
            $this->writeMutex->lock();
        } catch (\Throwable $error) {
            throw new ConnectionClosedException('Connection is closed', 0, $error);
        }

        try {
            if ($this->isSendClosed()) {
                throw new ConnectionClosedException('Connection is closed');
            }

            $deadline = self::writeDeadline($this->options->writeTimeout);

            if ($length <= $this->options->maxFrameBytes) {
                $this->writeFrame($opcode, $payload, true, $deadline);

                return;
            }

            $maxFrameBytes = $this->options->maxFrameBytes;
            $offset = 0;
            $first = true;

            while ($offset < $length) {
                $chunk = \substr($payload, $offset, $maxFrameBytes);
                $offset += \strlen($chunk);
                $this->writeFrame(
                    $first ? $opcode : Opcode::Continuation,
                    $chunk,
                    $offset >= $length,
                    $deadline,
                );
                $first = false;
            }
        } finally {
            $this->unlockQuietly();
        }
    }

    private function sendFrame(Opcode $opcode, string $payload): void
    {
        if ($this->closed || $this->closeSent) {
            throw new ConnectionClosedException('Connection is closed');
        }

        try {
            $this->writeMutex->lock();
        } catch (\Throwable $error) {
            throw new ConnectionClosedException('Connection is closed', 0, $error);
        }

        try {
            if ($this->isSendClosed()) {
                throw new ConnectionClosedException('Connection is closed');
            }

            $this->writeFrame($opcode, $payload, true, self::writeDeadline($this->options->writeTimeout));
        } finally {
            $this->unlockQuietly();
        }
    }

    private function writeFrame(Opcode $opcode, string $payload, bool $fin, ?int $deadline): void
    {
        $frame = FrameCodec::encode($opcode, $payload, $fin, $this->isClient);
        $remaining = self::remaining($deadline);

        if ($remaining !== null && $remaining <= 0.0) {
            $this->markClosed();

            throw new TimeoutException('Write timed out');
        }

        try {
            $this->transport->write($frame, $remaining);
        } catch (\Throwable $error) {
            $this->markClosed();

            throw $error;
        }
    }

    private function trySendClose(string $payload): void
    {
        try {
            $this->writeMutex->lock();
        } catch (\Throwable) {
            $this->closeSent = true;

            return;
        }

        try {
            if ($this->closeSent) {
                return;
            }

            $this->closeSent = true;

            if ($this->transport->isClosed()) {
                return;
            }

            $frame = FrameCodec::encode(Opcode::Close, $payload, true, $this->isClient);

            try {
                $this->transport->write($frame, $this->options->writeTimeout);
            } catch (WebSocketException) {
                // Best-effort close frame; the transport may already be closed.
            } catch (\Throwable) {
                $this->markClosed();

                return;
            }
        } finally {
            $this->unlockQuietly();
        }
    }

    private function markClosed(): void
    {
        $this->closed = true;
        $this->pendingFrames = [];
        $this->pendingIndex = 0;
        $this->fragmentOpcode = null;
        $this->fragmentChunks = [];
        $this->fragmentLength = 0;
        $this->textValidator = null;
        $this->initialConsumed = true;
        $this->initialBuffer = '';
        $this->transport->close();
    }

    private function failProtocol(ProtocolException $error): never
    {
        $code = $error->getCloseCode();

        if (!CloseCode::isValid($code)) {
            $code = CloseCode::ProtocolError->value;
        }

        if (!$this->closeSent) {
            $this->trySendClose(\pack('n', $code));
        }

        $this->markClosed();

        throw $error;
    }

    private function unlockQuietly(): void
    {
        try {
            $this->writeMutex->unlock();
        } catch (\LogicException) {
            // Best-effort unlock; the mutex may already be released.
        }
    }

    private static function writeDeadline(?float $timeout): ?int
    {
        if ($timeout === null || $timeout === 0.0) {
            return null;
        }

        return (int) (\hrtime(true) + (int) ($timeout * 1_000_000_000));
    }

    private static function remaining(?int $deadline): ?float
    {
        if ($deadline === null) {
            return null;
        }

        return ($deadline - \hrtime(true)) / 1_000_000_000;
    }

    private static function isValidUtf8(string $data): bool
    {
        return Utf8Validator::isValid($data);
    }
}
