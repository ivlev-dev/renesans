<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal\Http2;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Future;
use Renesans\Coroutine\Mutex;
use Renesans\EventLoop\EventLoop;
use Renesans\Http\Client\Exception\RequestException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\Connection;
use Renesans\Http\Client\Internal\Origin;
use Renesans\Http\Client\Internal\ProtocolException;
use Renesans\Http\Client\Internal\RequestBody;
use Renesans\Http\Client\Internal\ResponseDecoder;
use Renesans\Http\Client\Internal\TransportException;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Exception\CompressionException;
use Renesans\Http2\Exception\Http2Exception;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameType;
use Renesans\Http2\GoAway;
use Renesans\Http2\Hpack\HpackDecoder;
use Renesans\Http2\Hpack\HpackEncoder;
use Renesans\Http2\Ping;
use Renesans\Http2\RstStream;
use Renesans\Http2\Settings;

use function Renesans\Coroutine\await;

final class Http2Connection
{
    private const string PREFACE = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";

    private const int LOCAL_MAX_FRAME_SIZE = 16384;

    private const int LOCAL_INITIAL_WINDOW = 65535;

    private const int WINDOW_UPDATE_THRESHOLD = 16384;

    private const int MAX_FLOW_WINDOW = 0x7fffffff;

    private const string PENDING_HEADERS = 'headers';

    private const string PENDING_PUSH = 'push';

    private const int MAX_CONTINUATION_FRAMES = 32;

    private const int MAX_CONCURRENT_PUSH_STREAMS = 16;

    private const int MAX_PUSH_BODY_BYTES = 1048576;

    private const int MAX_TOTAL_PUSH_BUFFER_BYTES = 4194304;

    private const int FRAME_HEADER_SIZE = 9;

    private readonly HpackEncoder $encoder;

    private readonly HpackDecoder $decoder;

    private readonly Settings $localSettings;

    private readonly Mutex $writeMutex;

    private int $peerMaxConcurrentStreams = 0;

    private int $peerInitialWindowSize = self::LOCAL_INITIAL_WINDOW;

    private int $peerMaxFrameSize = self::LOCAL_MAX_FRAME_SIZE;

    private int $sendConnectionWindow = self::LOCAL_INITIAL_WINDOW;

    private int $recvConnectionWindow = self::LOCAL_INITIAL_WINDOW;

    private int $connectionPendingUpdate = 0;

    private int $nextStreamId = 1;

    private int $lastPromisedStreamId = 0;

    /** @var array<int, Http2Stream> */
    private array $streams = [];

    private int $pushBufferedBytes = 0;

    /** @var (\Closure(RequestInterface, ResponseInterface): void)|null */
    private readonly ?\Closure $pushHandler;

    /** @var array<int, Deferred<mixed>> */
    private array $slotWaiters = [];

    private bool $closed = false;

    private bool $goawayReceived = false;

    private bool $closedToNew = false;

    private ?int $pendingHeaderStreamId = null;

    private string $pendingHeaderBlock = '';

    private bool $pendingHeaderEndStream = false;

    private ?string $pendingHeaderType = null;

    private ?int $pendingPromisedStreamId = null;

    private int $pendingContinuationCount = 0;

    private int $lastUsedAt;

    private string $frameHeaderBuffer = '';

    private int $framePayloadLength = -1;

    private int $frameType = 0;

    private int $frameFlags = 0;

    private int $frameStreamId = 0;

    private string $framePayload = '';

    private bool $initialSettingsReceived = false;

    /**
     * @param (callable(RequestInterface, ResponseInterface): void)|null $pushHandler
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly HttpClientOptions $options,
        private readonly EventLoop $loop,
        ?callable $pushHandler = null,
        private readonly ?Origin $origin = null,
    ) {
        $this->encoder = new HpackEncoder(4096);
        $this->decoder = new HpackDecoder(4096);
        $this->localSettings = self::createLocalSettings($options);
        $this->writeMutex = new Mutex();
        $this->pushHandler = $pushHandler === null ? null : \Closure::fromCallable($pushHandler);
        $this->lastUsedAt = hrtime(true);
        $this->connection->setHoldOpen(true);
    }

    public static function createLocalSettings(HttpClientOptions $options): Settings
    {
        return new Settings(
            headerTableSize: 4096,
            enablePush: $options->http2Push,
            maxConcurrentStreams: 0,
            initialWindowSize: self::LOCAL_INITIAL_WINDOW,
            maxFrameSize: self::LOCAL_MAX_FRAME_SIZE,
            maxHeaderListSize: $options->maxHeaderBytes,
        );
    }

    public function getLoop(): EventLoop
    {
        return $this->loop;
    }

    /**
     * @phpstan-impure
     */
    public function isClosed(): bool
    {
        return $this->closed || $this->connection->isClosed();
    }

    public function isClosedToNew(): bool
    {
        return $this->closedToNew || $this->goawayReceived || $this->closed;
    }

    public function getLastUsedAt(): int
    {
        return $this->lastUsedAt;
    }

    public function getActiveStreamCount(): int
    {
        return count($this->streams);
    }

    public function touch(): void
    {
        $this->lastUsedAt = hrtime(true);
    }

    public function start(?int $deadline): void
    {
        try {
            $this->performHandshake($deadline);
        } catch (Http2Exception $error) {
            $protocol = new ProtocolException($error->getMessage(), 0, $error);
            $this->abort($protocol);

            throw $protocol;
        } catch (\Throwable $error) {
            $this->abort($this->normalizeAbortError($error));

            throw $error;
        }

        Coroutine::createOn($this->loop, $this->readLoop(...));
    }

    public function beginUpgrade(RequestInterface $request, ?int $deadline): Http2Stream
    {
        if ($this->closed || $this->closedToNew) {
            throw new TransportException('HTTP/2 connection is closed');
        }

        $stream = new Http2Stream(1, $request->getMethod(), new Deferred($this->loop));
        $stream->sendWindow = $this->peerInitialWindowSize;
        $stream->recvWindow = self::LOCAL_INITIAL_WINDOW;
        $stream->localEnded = true;
        $this->streams[1] = $stream;
        $this->nextStreamId = 3;

        try {
            $this->performHandshake($deadline);
        } catch (Http2Exception $error) {
            $protocol = new ProtocolException($error->getMessage(), 0, $error);
            $this->abort($protocol);

            throw $protocol;
        } catch (\Throwable $error) {
            $this->abort($this->normalizeAbortError($error));

            throw $error;
        }

        Coroutine::createOn($this->loop, $this->readLoop(...));

        return $stream;
    }

    public function awaitUpgradedResponse(Http2Stream $stream, ?int $deadline): Http2Response
    {
        try {
            $this->awaitFuture($stream->headersDeferred->getFuture(), $deadline);
        } catch (\Throwable $error) {
            if (isset($this->streams[$stream->id]) && $this->streams[$stream->id] === $stream) {
                $this->failStream($stream, $error, ErrorCode::CANCEL);
            }

            throw $error;
        }

        $source = new Http2ResponseBodySource($this, $stream);
        $this->lastUsedAt = hrtime(true);

        return new Http2Response(
            $stream->status,
            $stream->headers,
            $stream->expectedContentLength,
            $source,
            $stream->noBody,
        );
    }

    private function performHandshake(?int $deadline): void
    {
        $preface = self::PREFACE
            . FrameCodec::encode($this->localSettings->toFrame(), self::LOCAL_MAX_FRAME_SIZE);
        $this->connection->writeAll($preface, $deadline, 'HTTP/2 handshake timed out');

        while (!$this->initialSettingsReceived) {
            if ($this->connection->isClosed() || $this->connection->isEof()) {
                throw new TransportException('Connection closed during HTTP/2 handshake');
            }

            $chunk = $this->connection->readSomeBytes(
                65536,
                $deadline,
                true,
                'HTTP/2 handshake timed out',
            );

            if ($chunk === '') {
                continue;
            }

            $this->processIncomingData($chunk, $deadline);
        }
    }

    private function processIncomingData(string $data, ?int $deadline): void
    {
        $total = \strlen($data);
        $offset = 0;
        $maxFrameSize = self::LOCAL_MAX_FRAME_SIZE;

        while ($offset < $total && !$this->closed) {
            if ($this->framePayloadLength < 0) {
                if ($this->frameHeaderBuffer === '' && $total - $offset >= self::FRAME_HEADER_SIZE) {
                    $header = \substr($data, $offset, self::FRAME_HEADER_SIZE);
                    $offset += self::FRAME_HEADER_SIZE;
                } else {
                    $need = self::FRAME_HEADER_SIZE - \strlen($this->frameHeaderBuffer);
                    $take = \min($need, $total - $offset);
                    $this->frameHeaderBuffer .= \substr($data, $offset, $take);
                    $offset += $take;

                    if (\strlen($this->frameHeaderBuffer) < self::FRAME_HEADER_SIZE) {
                        break;
                    }

                    $header = $this->frameHeaderBuffer;
                    $this->frameHeaderBuffer = '';
                }

                $length = (\ord($header[0]) << 16)
                    | (\ord($header[1]) << 8)
                    | \ord($header[2]);

                if ($length > $maxFrameSize) {
                    throw new ProtocolException(
                        \sprintf('Frame payload length %d exceeds max frame size %d', $length, $maxFrameSize),
                    );
                }

                $type = \ord($header[3]);
                $flags = \ord($header[4]);
                $streamId = ((\ord($header[5]) << 24)
                    | (\ord($header[6]) << 16)
                    | (\ord($header[7]) << 8)
                    | \ord($header[8])) & 0x7fffffff;

                if ($length === 0) {
                    $this->dispatchIncomingFrame($type, $flags, $streamId, '', $deadline);

                    continue;
                }

                $this->frameType = $type;
                $this->frameFlags = $flags;
                $this->frameStreamId = $streamId;
                $this->framePayloadLength = $length;
                $this->framePayload = '';

                continue;
            }

            $need = $this->framePayloadLength - \strlen($this->framePayload);
            $take = \min($need, $total - $offset);

            if ($take === $this->framePayloadLength && $this->framePayload === '') {
                $payload = \substr($data, $offset, $take);
            } else {
                $this->framePayload .= \substr($data, $offset, $take);
                $offset += $take;

                if (\strlen($this->framePayload) < $this->framePayloadLength) {
                    break;
                }

                $payload = $this->framePayload;
            }

            if ($take === $this->framePayloadLength && $this->framePayload === '') {
                $offset += $take;
            }

            $type = $this->frameType;
            $flags = $this->frameFlags;
            $streamId = $this->frameStreamId;
            $this->framePayloadLength = -1;
            $this->framePayload = '';
            $this->dispatchIncomingFrame($type, $flags, $streamId, $payload, $deadline);
        }
    }

    private function dispatchIncomingFrame(int $type, int $flags, int $streamId, string $payload, ?int $deadline): void
    {
        if ($this->closed) {
            return;
        }

        if (!$this->initialSettingsReceived) {
            if ($type !== FrameType::SETTINGS->value || ($flags & Flags::ACK) !== 0) {
                throw new ProtocolException('Expected HTTP/2 SETTINGS from server');
            }

            $this->initialSettingsReceived = true;
            $this->handleSettings(new Frame($type, $flags, $streamId, $payload), $deadline);

            return;
        }

        $this->dispatchFrame($type, $flags, $streamId, $payload, $deadline);
    }

    private function hasPartialFrame(): bool
    {
        return $this->frameHeaderBuffer !== ''
            || $this->framePayloadLength >= 0
            || $this->framePayload !== '';
    }

    private function resetFrameParserState(): void
    {
        $this->frameHeaderBuffer = '';
        $this->framePayloadLength = -1;
        $this->frameType = 0;
        $this->frameFlags = 0;
        $this->frameStreamId = 0;
        $this->framePayload = '';
    }

    private function dispatchFrame(int $type, int $flags, int $streamId, string $payload, ?int $deadline): void
    {
        if ($this->pendingHeaderStreamId !== null) {
            if ($type !== FrameType::CONTINUATION->value || $streamId !== $this->pendingHeaderStreamId) {
                throw new ProtocolException('Expected HTTP/2 CONTINUATION frame');
            }
        }

        if ($type === FrameType::DATA->value) {
            $this->handleData($flags, $streamId, $payload);

            return;
        }

        if ($type === FrameType::HEADERS->value) {
            $this->handleHeadersStart($flags, $streamId, $payload);

            return;
        }

        if ($type === FrameType::CONTINUATION->value) {
            $this->handleContinuation($flags, $payload);

            return;
        }

        if ($type === FrameType::WINDOW_UPDATE->value) {
            $this->handleWindowUpdateFrame($streamId, $payload);

            return;
        }

        $this->processFrame(new Frame($type, $flags, $streamId, $payload), $deadline);
    }

    private function normalizeAbortError(\Throwable $error): \Throwable
    {
        if ($error instanceof TransportException || $error instanceof ProtocolException) {
            return $error;
        }

        return new TransportException($error->getMessage(), false, $error);
    }

    public function sendRequest(RequestInterface $request, RequestBody $body, ?int $deadline): Http2Response
    {
        $length = $body->getLength();
        $headers = Http2RequestSerializer::build($request, $this->options, $length, $this->origin);

        $this->waitForStreamSlot($deadline);

        if ($this->closed || $this->connection->isClosed() || $this->closedToNew) {
            throw new TransportException('HTTP/2 connection is closed');
        }

        $id = $this->nextStreamId;
        $this->nextStreamId += 2;
        $stream = new Http2Stream($id, $request->getMethod(), new Deferred($this->loop));
        $stream->sendWindow = $this->peerInitialWindowSize;
        $stream->recvWindow = self::LOCAL_INITIAL_WINDOW;
        $this->streams[$id] = $stream;
        $stream->localEnded = $length === 0;

        try {
            $this->sendHeaderBlock($id, $headers, $stream->localEnded, $deadline);

            if (!$stream->localEnded) {
                $this->sendRequestStreamBody($request, $stream, $body, $length, $deadline);
                $stream->localEnded = true;

                if ($stream->remoteEnded) {
                    $this->removeActiveStream($stream);
                }
            }

            $this->awaitFuture($stream->headersDeferred->getFuture(), $deadline);

            $source = new Http2ResponseBodySource($this, $stream);
            $this->lastUsedAt = hrtime(true);

            return new Http2Response(
                $stream->status,
                $stream->headers,
                $stream->expectedContentLength,
                $source,
                $stream->noBody,
            );
        } catch (\Throwable $error) {
            if (isset($this->streams[$id]) && $this->streams[$id] === $stream) {
                $this->failStream($stream, $error, ErrorCode::CANCEL);
            }

            throw $error;
        }
    }

    public function cancelStreamFromSource(Http2Stream $stream, ?\Throwable $error = null): void
    {
        if (isset($this->streams[$stream->id]) && $this->streams[$stream->id] === $stream) {
            $this->failStream(
                $stream,
                $error ?? new TransportException('HTTP/2 stream cancelled'),
                ErrorCode::CANCEL,
            );

            return;
        }

        if ($stream->remoteEnded) {
            $stream->bodyBuffer = '';
            $stream->bodyOffset = 0;
        }
    }

    public function closeResponseStream(Http2Stream $stream): void
    {
        $this->cancelStreamFromSource($stream);
    }

    public function creditStreamData(Http2Stream $stream, int $amount, ?int $deadline = null): void
    {
        if ($this->closed || $amount <= 0) {
            return;
        }

        $this->connectionPendingUpdate += $amount;

        if (
            $this->connectionPendingUpdate >= self::WINDOW_UPDATE_THRESHOLD
            || $this->recvConnectionWindow <= 32767
        ) {
            $this->flushConnectionPending(false, $deadline);
        }

        $this->creditStreamWindow($stream, $amount, $deadline);
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->abort(new TransportException('Connection is closed'));
    }

    /**
     * @internal
     * @template T
     * @param Future<T> $future
     * @return T
     */
    public function awaitFuture(Future $future, ?int $deadline): mixed
    {
        if ($future->isSettled()) {
            return $future->await();
        }

        if ($deadline === null) {
            return await($future);
        }

        $remaining = ($deadline - hrtime(true)) / 1_000_000_000;

        if ($remaining <= 0) {
            throw new TransportException('Request timed out', true);
        }

        $source = new CancellationSource();
        $timer = $this->loop->delay($remaining, static function () use ($source): void {
            if (!$source->isCancelled()) {
                $source->cancel(new TransportException('Request timed out', true));
            }
        });

        try {
            return await($future, $source->getToken());
        } finally {
            $timer->cancel();
        }
    }

    private function waitForStreamSlot(?int $deadline): void
    {
        while (
            !$this->closed
            && !$this->closedToNew
            && $this->peerMaxConcurrentStreams > 0
            && count($this->streams) >= $this->peerMaxConcurrentStreams
        ) {
            if ($deadline !== null && $deadline <= hrtime(true)) {
                throw new TransportException('Request timed out', true);
            }

            $deferred = new Deferred($this->loop);
            $this->slotWaiters[] = $deferred;

            try {
                $this->awaitFuture($deferred->getFuture(), $deadline);
            } finally {
                foreach ($this->slotWaiters as $index => $candidate) {
                    if ($candidate === $deferred) {
                        unset($this->slotWaiters[$index]);
                        $this->slotWaiters = array_values($this->slotWaiters);

                        break;
                    }
                }
            }
        }

        if ($this->closed || $this->connection->isClosed() || $this->closedToNew) {
            throw new TransportException('HTTP/2 connection is closed');
        }
    }

    private function notifySlotWaiters(): void
    {
        $waiters = $this->slotWaiters;
        $this->slotWaiters = [];

        foreach ($waiters as $deferred) {
            if (!$deferred->isSettled()) {
                $deferred->resolve(null);
            }
        }
    }

    private function sendRequestStreamBody(
        RequestInterface $request,
        Http2Stream $stream,
        RequestBody $body,
        ?int $length,
        ?int $deadline,
    ): void {
        if ($length !== null) {
            $remaining = $length;

            while ($remaining > 0) {
                $chunk = $body->read(min(16384, $remaining));

                if ($chunk === '') {
                    throw new RequestException(
                        'Request body ended before declared Content-Length',
                        $request,
                    );
                }

                $remaining -= strlen($chunk);
                $this->sendDataWithFlowControl($stream, $chunk, $remaining === 0, $deadline);
            }

            return;
        }

        $chunk = $body->read(16384);

        if ($chunk === '') {
            $this->sendDataWithFlowControl($stream, '', true, $deadline);

            return;
        }

        while (true) {
            $next = $body->read(16384);
            $isEnd = $next === '';
            $this->sendDataWithFlowControl($stream, $chunk, $isEnd, $deadline);

            if ($isEnd) {
                break;
            }

            $chunk = $next;
        }
    }

    private function sendDataWithFlowControl(
        Http2Stream $stream,
        string $data,
        bool $endStream,
        ?int $deadline,
    ): void {
        if ($stream->error !== null) {
            throw $stream->error;
        }

        if ($data === '') {
            if ($endStream) {
                $this->writeDataFrame($stream->id, '', true, $deadline);
                $stream->localEnded = true;
            }

            return;
        }

        $offset = 0;
        $length = strlen($data);

        while ($offset < $length) {
            if ($stream->error !== null) {
                throw $stream->error;
            }

            $available = min(
                $stream->sendWindow,
                $this->sendConnectionWindow,
                $this->peerMaxFrameSize,
            );

            if ($available <= 0) {
                $this->waitForSendWindow($stream, $deadline);

                continue;
            }

            $take = min($available, $length - $offset);
            $chunk = ($offset === 0 && $take === $length) ? $data : substr($data, $offset, $take);
            $isLast = $offset + $take >= $length;
            $this->writeDataFrame($stream->id, $chunk, $endStream && $isLast, $deadline);
            $stream->sendWindow -= $take;
            $this->sendConnectionWindow -= $take;
            $offset += $take;
        }

        if ($endStream) {
            $stream->localEnded = true;
        }
    }

    private function waitForSendWindow(Http2Stream $stream, ?int $deadline): void
    {
        if ($stream->error !== null) {
            throw $stream->error;
        }

        if ($deadline !== null && $deadline <= hrtime(true)) {
            throw new TransportException('Request timed out', true);
        }

        $deferred = new Deferred($this->loop);
        $stream->windowWaiter = $deferred;

        try {
            $this->awaitFuture($deferred->getFuture(), $deadline);
        } finally {
            if ($stream->windowWaiter === $deferred) {
                $stream->windowWaiter = null;
            }
        }
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function sendHeaderBlock(int $streamId, array $headers, bool $endStream, ?int $deadline): void
    {
        $unlocked = false;
        $this->writeMutex->lock();

        try {
            if ($this->closed || $this->connection->isClosed()) {
                throw new TransportException('HTTP/2 connection is closed');
            }

            $block = $this->encoder->encode($headers);
            $max = $this->peerMaxFrameSize;
            $total = strlen($block);
            $offset = 0;
            $first = true;
            $wire = '';

            do {
                $chunk = ($offset === 0 && $total <= $max) ? $block : substr($block, $offset, $max);
                $chunkLength = strlen($chunk);
                $offset += $chunkLength;
                $isLast = $offset >= $total;

                if ($first) {
                    $flags = ($isLast ? Flags::END_HEADERS : 0) | ($endStream ? Flags::END_STREAM : 0);
                    $type = FrameType::HEADERS->value;
                    $first = false;
                } else {
                    $flags = $isLast ? Flags::END_HEADERS : 0;
                    $type = FrameType::CONTINUATION->value;
                }

                $wire .= chr(($chunkLength >> 16) & 0xFF)
                    . chr(($chunkLength >> 8) & 0xFF)
                    . chr($chunkLength & 0xFF)
                    . chr($type)
                    . chr($flags)
                    . pack('N', $streamId & 0x7fffffff)
                    . $chunk;
            } while (!$isLast);

            $this->connection->writeAll($wire, $deadline);
        } catch (Http2Exception $error) {
            $this->writeMutex->unlock();
            $unlocked = true;

            throw new ProtocolException($error->getMessage(), 0, $error);
        } catch (TransportException $error) {
            $this->writeMutex->unlock();
            $unlocked = true;
            $this->abort($error);

            throw $error;
        } finally {
            if (!$unlocked) {
                $this->writeMutex->unlock();
            }
        }
    }

    private function writeDataFrame(int $streamId, string $payload, bool $endStream, ?int $deadline): void
    {
        if ($this->closed || $this->connection->isClosed()) {
            throw new TransportException('HTTP/2 connection is closed');
        }

        $length = strlen($payload);
        $data = chr(($length >> 16) & 0xFF)
            . chr(($length >> 8) & 0xFF)
            . chr($length & 0xFF)
            . chr(FrameType::DATA->value)
            . chr($endStream ? Flags::END_STREAM : 0)
            . pack('N', $streamId & 0x7fffffff)
            . $payload;

        $this->writeRaw($data, $deadline);
    }

    private function writeWindowUpdate(int $streamId, int $increment, ?int $deadline): void
    {
        $data = "\x00\x00\x04"
            . chr(FrameType::WINDOW_UPDATE->value)
            . "\x00"
            . pack('N', $streamId & 0x7fffffff)
            . pack('N', $increment & 0x7fffffff);

        $this->writeRaw($data, $deadline);
    }

    private function writeRaw(string $data, ?int $deadline): void
    {
        $unlocked = false;
        $this->writeMutex->lock();

        try {
            if ($this->isClosed()) {
                throw new TransportException('HTTP/2 connection is closed');
            }

            $this->connection->writeAll($data, $deadline);
        } catch (TransportException $error) {
            $this->writeMutex->unlock();
            $unlocked = true;
            $this->abort($error);

            throw $error;
        } finally {
            if (!$unlocked) {
                $this->writeMutex->unlock();
            }
        }
    }

    private function writeFrame(Frame $frame, ?int $deadline): void
    {
        if ($this->closed || $this->connection->isClosed()) {
            throw new TransportException('HTTP/2 connection is closed');
        }

        try {
            $data = FrameCodec::encode($frame, $this->peerMaxFrameSize);
        } catch (Http2Exception $error) {
            throw new ProtocolException($error->getMessage(), 0, $error);
        }

        $this->writeRaw($data, $deadline);
    }

    private function readLoop(): void
    {
        try {
            while (!$this->closed) {
                $chunk = $this->connection->readSomeBytes(65536, null, true);

                if ($chunk === '') {
                    if ($this->hasPartialFrame()) {
                        throw new TransportException('Connection closed in the middle of an HTTP/2 frame');
                    }

                    break;
                }

                $this->processIncomingData($chunk, null);
            }
        } catch (ProtocolException $error) {
            $this->abortWithProtocolError($error);

            return;
        } catch (Http2Exception $error) {
            $this->abortWithProtocolError(new ProtocolException($error->getMessage(), 0, $error));

            return;
        } catch (TransportException $error) {
            $this->abort($error);

            return;
        } catch (\Throwable $error) {
            $this->abort(new TransportException($error->getMessage(), false, $error));

            return;
        }

        if (!$this->closed) {
            $this->abort(new TransportException('Connection closed by peer'));
        }
    }

    private function processFrame(Frame $frame, ?int $deadline): void
    {
        if ($this->pendingHeaderStreamId !== null) {
            if (!$frame->is(FrameType::CONTINUATION) || $frame->streamId !== $this->pendingHeaderStreamId) {
                throw new ProtocolException('Expected HTTP/2 CONTINUATION frame');
            }
        }

        if ($frame->is(FrameType::SETTINGS)) {
            if ($frame->streamId !== 0) {
                throw new ProtocolException('SETTINGS frame must be on stream 0');
            }

            $this->handleSettings($frame, $deadline);

            return;
        }

        if ($frame->is(FrameType::PING)) {
            $ping = Ping::decode($frame);

            if (!$ping['ack']) {
                $this->writeFrame(Ping::encode($ping['opaqueData'], true), $deadline);
            }

            return;
        }

        if ($frame->is(FrameType::GOAWAY)) {
            $this->handleGoAway($frame);

            return;
        }

        if ($frame->is(FrameType::WINDOW_UPDATE)) {
            $this->handleWindowUpdateFrame($frame->streamId, $frame->payload);

            return;
        }

        if ($frame->is(FrameType::RST_STREAM)) {
            $code = RstStream::decode($frame);
            $stream = $this->streams[$frame->streamId] ?? null;

            if ($stream !== null) {
                $this->failStream(
                    $stream,
                    new TransportException('HTTP/2 stream reset with error code ' . $code),
                    null,
                );
            }

            return;
        }

        if ($frame->is(FrameType::DATA)) {
            $this->handleData($frame->flags, $frame->streamId, $frame->payload);

            return;
        }

        if ($frame->is(FrameType::HEADERS)) {
            $this->handleHeadersStart($frame->flags, $frame->streamId, $frame->payload);

            return;
        }

        if ($frame->is(FrameType::CONTINUATION)) {
            if ($this->pendingHeaderStreamId === null) {
                throw new ProtocolException('Unexpected HTTP/2 CONTINUATION frame');
            }

            $this->handleContinuation($frame->flags, $frame->payload);

            return;
        }

        if ($frame->is(FrameType::PUSH_PROMISE)) {
            if (!$this->localSettings->enablePush) {
                throw new ProtocolException('HTTP/2 server push is disabled');
            }

            $this->handlePushPromise($frame);

            return;
        }
    }

    private function handleSettings(Frame $frame, ?int $deadline): void
    {
        $settings = Settings::fromFrame($frame);

        if (Settings::isAck($frame)) {
            return;
        }

        $oldInitialWindow = $this->peerInitialWindowSize;
        $payload = $frame->payload;
        $length = strlen($payload);

        for ($offset = 0; $offset < $length; $offset += 6) {
            $entry = unpack('nid/Nvalue', $payload, $offset);

            if ($entry === false) {
                throw new ProtocolException('Unable to decode HTTP/2 SETTINGS entry');
            }

            $id = $entry['id'];
            $value = $entry['value'];

            if ($id === Settings::HEADER_TABLE_SIZE) {
                $this->encoder->setMaxTableSize(min(4096, $value));
            } elseif ($id === Settings::MAX_CONCURRENT_STREAMS) {
                $this->peerMaxConcurrentStreams = $value;
                $this->notifySlotWaiters();
            } elseif ($id === Settings::INITIAL_WINDOW_SIZE) {
                if ($value !== $oldInitialWindow) {
                    $delta = $value - $oldInitialWindow;

                    foreach ($this->streams as $stream) {
                        $stream->sendWindow += $delta;

                        if ($stream->sendWindow > self::MAX_FLOW_WINDOW) {
                            throw new ProtocolException('HTTP/2 flow control window overflow');
                        }
                    }

                    $oldInitialWindow = $value;
                    $this->peerInitialWindowSize = $value;
                    $this->wakeWindowWaiters();
                }
            } elseif ($id === Settings::MAX_FRAME_SIZE) {
                $this->peerMaxFrameSize = $value;
            } elseif ($id === Settings::MAX_HEADER_LIST_SIZE) {
            }
        }

        $this->writeFrame(Frame::settings('', true), $deadline);
    }

    private function handleGoAway(Frame $frame): void
    {
        $info = GoAway::decode($frame);
        $this->goawayReceived = true;
        $this->closedToNew = true;
        $error = new TransportException(
            'HTTP/2 connection received GOAWAY with error code ' . $info['errorCode'],
        );
        $streams = $this->streams;

        foreach ($streams as $stream) {
            if (
                $stream->isPush
                || $info['errorCode'] !== ErrorCode::NO_ERROR->value
                || $stream->id > $info['lastStreamId']
            ) {
                $this->failStream($stream, $error, null);
            }
        }

        $this->maybeFinishGoAway();
    }

    private function handleWindowUpdateFrame(int $streamId, string $payload): void
    {
        if (strlen($payload) !== 4) {
            throw new ProtocolException('WINDOW_UPDATE payload must be exactly 4 bytes');
        }

        $increment = ((ord($payload[0]) << 24)
            | (ord($payload[1]) << 16)
            | (ord($payload[2]) << 8)
            | ord($payload[3])) & 0x7fffffff;

        if ($increment === 0) {
            throw new ProtocolException('WINDOW_UPDATE increment must not be zero');
        }

        if ($streamId === 0) {
            $this->sendConnectionWindow += $increment;

            if ($this->sendConnectionWindow > self::MAX_FLOW_WINDOW) {
                throw new ProtocolException('HTTP/2 connection flow control window overflow');
            }

            $this->wakeWindowWaiters();

            return;
        }

        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            return;
        }

        $stream->sendWindow += $increment;

        if ($stream->sendWindow > self::MAX_FLOW_WINDOW) {
            $this->failStream(
                $stream,
                new ProtocolException('HTTP/2 stream flow control window overflow'),
                ErrorCode::FLOW_CONTROL_ERROR,
            );

            return;
        }

        $this->wakeWindowWaiters();
    }

    private function wakeWindowWaiters(): void
    {
        foreach ($this->streams as $stream) {
            $waiter = $stream->windowWaiter;

            if ($waiter !== null) {
                $stream->windowWaiter = null;

                if (!$waiter->isSettled()) {
                    $waiter->resolve(null);
                }
            }
        }
    }

    private function handlePushPromise(Frame $frame): void
    {
        if ($frame->streamId === 0 || ($frame->streamId % 2) === 0) {
            throw new ProtocolException('HTTP/2 PUSH_PROMISE frame must be on a client-initiated stream');
        }

        if ($this->goawayReceived || $this->closedToNew) {
            throw new ProtocolException('HTTP/2 PUSH_PROMISE frame received after GOAWAY');
        }

        $parent = $this->streams[$frame->streamId] ?? null;

        if ($parent === null || $parent->closed || $parent->error !== null) {
            throw new ProtocolException('HTTP/2 PUSH_PROMISE frame received on an unknown or closed stream');
        }

        $payload = $frame->payload;

        if ($frame->hasFlag(Flags::PADDED)) {
            if ($payload === '') {
                throw new ProtocolException('HTTP/2 PUSH_PROMISE padding length is missing');
            }

            $padding = ord($payload[0]);
            $payload = substr($payload, 1);

            if ($padding > strlen($payload)) {
                throw new ProtocolException('HTTP/2 PUSH_PROMISE padding exceeds payload length');
            }

            $payload = substr($payload, 0, strlen($payload) - $padding);
        }

        if (strlen($payload) < 4) {
            throw new ProtocolException('HTTP/2 PUSH_PROMISE promised stream ID is missing');
        }

        $unpacked = unpack('Nid', substr($payload, 0, 4));

        if ($unpacked === false) {
            throw new ProtocolException('Unable to decode HTTP/2 PUSH_PROMISE promised stream ID');
        }

        $promisedId = $unpacked['id'];

        if ($promisedId <= 0 || ($promisedId % 2) !== 0 || $promisedId <= $this->lastPromisedStreamId) {
            throw new ProtocolException('Invalid HTTP/2 PUSH_PROMISE promised stream ID');
        }

        if (isset($this->streams[$promisedId])) {
            throw new ProtocolException('Conflicting HTTP/2 PUSH_PROMISE promised stream ID');
        }

        $block = substr($payload, 4);

        if (strlen($block) > $this->options->maxHeaderBytes) {
            throw new ProtocolException('Pushed request header size limit exceeded');
        }

        if ($frame->hasFlag(Flags::END_HEADERS)) {
            $this->finishPushPromise($frame->streamId, $promisedId, $block);

            return;
        }

        $this->pendingHeaderStreamId = $frame->streamId;
        $this->pendingHeaderBlock = $block;
        $this->pendingHeaderEndStream = false;
        $this->pendingHeaderType = self::PENDING_PUSH;
        $this->pendingPromisedStreamId = $promisedId;
        $this->pendingContinuationCount = 0;
    }

    private function finishPushPromise(int $parentStreamId, int $promisedId, string $block): void
    {
        $parent = $this->streams[$parentStreamId] ?? null;

        if ($parent === null || $parent->closed || $parent->error !== null) {
            throw new ProtocolException('HTTP/2 PUSH_PROMISE parent stream is no longer active');
        }

        if ($this->goawayReceived || $this->closedToNew) {
            throw new ProtocolException('HTTP/2 PUSH_PROMISE frame received after GOAWAY');
        }

        if ($promisedId <= 0 || ($promisedId % 2) !== 0 || $promisedId <= $this->lastPromisedStreamId) {
            throw new ProtocolException('Invalid HTTP/2 PUSH_PROMISE promised stream ID');
        }

        if (isset($this->streams[$promisedId])) {
            throw new ProtocolException('Conflicting HTTP/2 PUSH_PROMISE promised stream ID');
        }

        try {
            $decoded = $this->decoder->decode($block);
        } catch (CompressionException $error) {
            throw new ProtocolException('HTTP/2 HPACK decoding failed: ' . $error->getMessage(), 0, $error);
        }

        $listSize = 0;

        foreach ($decoded as $header) {
            $listSize += strlen($header[0]) + strlen($header[1]) + 32;
        }

        if ($listSize > $this->options->maxHeaderBytes) {
            throw new ProtocolException('Pushed request header size limit exceeded');
        }

        $parsed = Http2PushPromiseHeaders::parse($decoded);

        if ($this->origin !== null) {
            if ($parsed['scheme'] !== $this->origin->scheme) {
                throw new ProtocolException('HTTP/2 PUSH_PROMISE scheme does not match connection origin');
            }

            if (strtolower($parsed['authority']) !== strtolower($this->origin->getHostHeader())) {
                throw new ProtocolException('HTTP/2 PUSH_PROMISE authority does not match connection origin');
            }
        }

        $activePushes = 0;

        foreach ($this->streams as $activeStream) {
            if ($activeStream->isPush) {
                $activePushes++;
            }
        }

        if (
            $activePushes >= self::MAX_CONCURRENT_PUSH_STREAMS
            || $this->pushBufferedBytes >= self::MAX_TOTAL_PUSH_BUFFER_BYTES
        ) {
            $this->lastPromisedStreamId = $promisedId;
            $this->writeFrame(RstStream::encode($promisedId, ErrorCode::REFUSED_STREAM), null);

            return;
        }

        $uri = $parsed['scheme'] . '://' . $parsed['authority'] . $parsed['path'];
        $request = new Request($parsed['method'], $uri, $parsed['headers'], null, '2.0');
        $stream = new Http2Stream($promisedId, $parsed['method'], new Deferred($this->loop));
        $stream->sendWindow = $this->peerInitialWindowSize;
        $stream->recvWindow = self::LOCAL_INITIAL_WINDOW;
        $stream->localEnded = true;
        $stream->isPush = true;
        $stream->dataCreditedOnReceive = true;
        $stream->pushRequest = $request;
        $this->streams[$promisedId] = $stream;
        $this->lastPromisedStreamId = $promisedId;
        $this->lastUsedAt = hrtime(true);
    }

    private function handleHeadersStart(int $flags, int $streamId, string $payload): void
    {
        if ($streamId === 0) {
            throw new ProtocolException('HTTP/2 HEADERS frame must have a non-zero stream ID');
        }

        if (($streamId % 2) === 0 && !isset($this->streams[$streamId])) {
            throw new ProtocolException('HTTP/2 HEADERS frame received for an unpromised stream');
        }

        if (($flags & Flags::PADDED) !== 0) {
            if ($payload === '') {
                throw new ProtocolException('HTTP/2 HEADERS padding length is missing');
            }

            $padding = ord($payload[0]);
            $remaining = strlen($payload) - 1;

            if ($padding > $remaining) {
                throw new ProtocolException('HTTP/2 HEADERS padding exceeds payload length');
            }

            $payload = $padding === 0 ? substr($payload, 1) : substr($payload, 1, $remaining - $padding);
        }

        if (($flags & Flags::PRIORITY) !== 0) {
            if (strlen($payload) < 5) {
                throw new ProtocolException('HTTP/2 HEADERS priority payload is truncated');
            }

            $payload = substr($payload, 5);
        }

        if (strlen($payload) > $this->options->maxHeaderBytes) {
            throw new ProtocolException('Response header size limit exceeded');
        }

        if (($flags & Flags::END_HEADERS) !== 0) {
            $this->finishHeaderBlock($streamId, $payload, ($flags & Flags::END_STREAM) !== 0);

            return;
        }

        $this->pendingHeaderStreamId = $streamId;
        $this->pendingHeaderBlock = $payload;
        $this->pendingHeaderEndStream = ($flags & Flags::END_STREAM) !== 0;
        $this->pendingHeaderType = self::PENDING_HEADERS;
        $this->pendingPromisedStreamId = null;
        $this->pendingContinuationCount = 0;
    }

    private function handleContinuation(int $flags, string $payload): void
    {
        $this->pendingContinuationCount++;

        if ($this->pendingContinuationCount > self::MAX_CONTINUATION_FRAMES) {
            throw new ProtocolException('Too many HTTP/2 CONTINUATION frames');
        }

        $isPush = $this->pendingHeaderType === self::PENDING_PUSH;

        if (strlen($this->pendingHeaderBlock) + strlen($payload) > $this->options->maxHeaderBytes) {
            throw new ProtocolException(
                $isPush ? 'Pushed request header size limit exceeded' : 'Response header size limit exceeded',
            );
        }

        $this->pendingHeaderBlock .= $payload;

        if (($flags & Flags::END_HEADERS) === 0) {
            return;
        }

        $streamId = $this->pendingHeaderStreamId ?? 0;
        $block = $this->pendingHeaderBlock;
        $endStream = $this->pendingHeaderEndStream;
        $type = $this->pendingHeaderType;
        $promisedId = $this->pendingPromisedStreamId ?? 0;
        $this->pendingHeaderStreamId = null;
        $this->pendingHeaderBlock = '';
        $this->pendingHeaderEndStream = false;
        $this->pendingHeaderType = null;
        $this->pendingPromisedStreamId = null;
        $this->pendingContinuationCount = 0;

        if ($type === self::PENDING_PUSH) {
            $this->finishPushPromise($streamId, $promisedId, $block);

            return;
        }

        $this->finishHeaderBlock($streamId, $block, $endStream);
    }

    private function finishHeaderBlock(int $streamId, string $block, bool $endStream): void
    {
        try {
            $decoded = $this->decoder->decode($block);
        } catch (CompressionException $error) {
            throw new ProtocolException('HTTP/2 HPACK decoding failed: ' . $error->getMessage(), 0, $error);
        }

        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            return;
        }

        $listSize = 0;

        foreach ($decoded as $header) {
            $listSize += strlen($header[0]) + strlen($header[1]) + 32;
        }

        if ($listSize > $this->options->maxHeaderBytes) {
            $this->failStream(
                $stream,
                new ProtocolException('Response header size limit exceeded'),
                ErrorCode::PROTOCOL_ERROR,
            );

            return;
        }

        if (!$stream->headersResolved) {
            try {
                $parsed = Http2ResponseHeaders::parse($decoded);
            } catch (ProtocolException $error) {
                $this->failStream($stream, $error, ErrorCode::PROTOCOL_ERROR);

                return;
            }

            $status = $parsed['status'];

            if ($status >= 100 && $status < 200) {
                if ($endStream) {
                    $this->failStream(
                        $stream,
                        new ProtocolException('Informational HTTP/2 response ended the stream'),
                        ErrorCode::PROTOCOL_ERROR,
                    );
                }

                return;
            }

            $stream->headersResolved = true;
            $stream->status = $status;
            $stream->headers = $parsed['headers'];
            $stream->expectedContentLength = $parsed['contentLength'];
            $stream->noBody = strtoupper($stream->method) === 'HEAD' || $status === 204 || $status === 304;

            if ($stream->expectedContentLength !== null && $stream->expectedContentLength > $this->options->maxResponseBytes) {
                $this->failStream(
                    $stream,
                    new ProtocolException('Response body size limit exceeded'),
                    ErrorCode::CANCEL,
                );

                return;
            }

            if (!$stream->headersDeferred->isSettled()) {
                $stream->headersDeferred->resolve(null);
            }

            if ($endStream) {
                $this->completeRemoteStream($stream);
            }

            return;
        }

        try {
            Http2ResponseHeaders::parseTrailers($decoded);
        } catch (ProtocolException $error) {
            $this->failStream($stream, $error, ErrorCode::PROTOCOL_ERROR);

            return;
        }

        if (!$endStream) {
            $this->failStream(
                $stream,
                new ProtocolException('HTTP/2 trailers must end the stream'),
                ErrorCode::PROTOCOL_ERROR,
            );

            return;
        }

        $this->completeRemoteStream($stream);
    }

    private function handleData(int $flags, int $streamId, string $payload): void
    {
        if ($streamId === 0) {
            throw new ProtocolException('HTTP/2 DATA frame must have a non-zero stream ID');
        }

        if (($streamId % 2) === 0 && !isset($this->streams[$streamId])) {
            throw new ProtocolException('HTTP/2 DATA frame received for an unpromised stream');
        }

        $flowLength = strlen($payload);
        $data = $payload;

        if (($flags & Flags::PADDED) !== 0) {
            if ($payload === '') {
                throw new ProtocolException('HTTP/2 DATA padding length is missing');
            }

            $padding = ord($payload[0]);

            if (1 + $padding > $flowLength) {
                throw new ProtocolException('HTTP/2 DATA padding exceeds payload length');
            }

            $data = substr($payload, 1, $flowLength - 1 - $padding);
        }

        if ($flowLength > $this->recvConnectionWindow) {
            throw new ProtocolException('HTTP/2 connection flow control window exceeded');
        }

        $this->recvConnectionWindow -= $flowLength;
        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            $this->connectionPendingUpdate += $flowLength;

            if (
                $this->connectionPendingUpdate >= self::WINDOW_UPDATE_THRESHOLD
                || $this->recvConnectionWindow <= 32767
            ) {
                $this->flushConnectionPending(false);
            }

            return;
        }

        if ($flowLength > $stream->recvWindow) {
            $this->connectionPendingUpdate += $flowLength;
            $this->flushConnectionPending(false);
            $this->failStream(
                $stream,
                new ProtocolException('HTTP/2 stream flow control window exceeded'),
                ErrorCode::FLOW_CONTROL_ERROR,
            );

            return;
        }

        $stream->recvWindow -= $flowLength;

        if (!$stream->headersResolved) {
            $this->connectionPendingUpdate += $flowLength;
            $this->flushConnectionPending(false);
            $this->failStream(
                $stream,
                new ProtocolException('HTTP/2 DATA frame received before response headers'),
                ErrorCode::PROTOCOL_ERROR,
            );

            return;
        }

        $dataLength = strlen($data);

        if ($stream->isPush) {
            if (!$stream->noBody && $dataLength > 0) {
                $newPushBytes = $stream->bodyReceived + $dataLength;

                if (
                    $newPushBytes > $this->options->maxResponseBytes
                    || $newPushBytes > self::MAX_PUSH_BODY_BYTES
                    || $this->pushBufferedBytes + $dataLength > self::MAX_TOTAL_PUSH_BUFFER_BYTES
                ) {
                    $this->connectionPendingUpdate += $flowLength;
                    $message = $newPushBytes > $this->options->maxResponseBytes
                        ? 'Response body size limit exceeded'
                        : 'HTTP/2 push buffer limit exceeded';
                    $this->failStream(
                        $stream,
                        new ProtocolException($message),
                        ErrorCode::CANCEL,
                    );

                    return;
                }

                $stream->bodyBuffer .= $data;
                $stream->bodyReceived += $dataLength;
                $this->pushBufferedBytes += $dataLength;
            }

            $this->connectionPendingUpdate += $flowLength;

            if (
                $this->connectionPendingUpdate >= self::WINDOW_UPDATE_THRESHOLD
                || $this->recvConnectionWindow <= 32767
            ) {
                $this->flushConnectionPending(false);
            }

            $this->creditStreamWindow($stream, $flowLength);

            if (($flags & Flags::END_STREAM) !== 0) {
                $this->completeRemoteStream($stream);
            }

            return;
        }

        if ($stream->noBody) {
            $this->connectionPendingUpdate += $flowLength;

            if (
                $this->connectionPendingUpdate >= self::WINDOW_UPDATE_THRESHOLD
                || $this->recvConnectionWindow <= 32767
            ) {
                $this->flushConnectionPending(false);
            }

            $this->creditStreamWindow($stream, $flowLength);
            $dataLength = 0;
        } elseif ($dataLength > 0) {
            if ($stream->bodyReceived + $dataLength > $this->options->maxResponseBytes) {
                $this->connectionPendingUpdate += $flowLength;
                $this->flushConnectionPending(false);
                $this->failStream(
                    $stream,
                    new ProtocolException('Response body size limit exceeded'),
                    ErrorCode::CANCEL,
                );

                return;
            }

            $stream->bodyBuffer .= $data;
            $stream->bodyReceived += $dataLength;
            $nonData = $flowLength - $dataLength;

            if ($nonData > 0) {
                $this->connectionPendingUpdate += $nonData;

                if (
                    $this->connectionPendingUpdate >= self::WINDOW_UPDATE_THRESHOLD
                    || $this->recvConnectionWindow <= 32767
                ) {
                    $this->flushConnectionPending(false);
                }

                $this->creditStreamWindow($stream, $nonData);
            }

            if ($stream->bodyWaiter !== null) {
                $waiter = $stream->bodyWaiter;
                $stream->bodyWaiter = null;

                if (!$waiter->isSettled()) {
                    $waiter->resolve(null);
                }
            }
        } else {
            $this->connectionPendingUpdate += $flowLength;

            if (
                $this->connectionPendingUpdate >= self::WINDOW_UPDATE_THRESHOLD
                || $this->recvConnectionWindow <= 32767
            ) {
                $this->flushConnectionPending(false);
            }
        }

        if (($flags & Flags::END_STREAM) !== 0) {
            $this->completeRemoteStream($stream);
        }
    }

    private function completeRemoteStream(Http2Stream $stream): void
    {
        if ($stream->error !== null || $stream->remoteEnded) {
            return;
        }

        if (!$stream->headersResolved) {
            $this->failStream(
                $stream,
                new ProtocolException('HTTP/2 stream ended before response headers'),
                ErrorCode::PROTOCOL_ERROR,
            );

            return;
        }

        if (
            !$stream->noBody
            && $stream->expectedContentLength !== null
            && $stream->bodyReceived !== $stream->expectedContentLength
        ) {
            $this->failStream(
                $stream,
                new ProtocolException('HTTP/2 response Content-Length mismatch'),
                ErrorCode::PROTOCOL_ERROR,
            );

            return;
        }

        $stream->remoteEnded = true;

        if (!$stream->dataCreditedOnReceive) {
            $remaining = $stream->availableBodyBytes();

            if ($remaining > 0) {
                $stream->creditOnRead = false;
                $this->connectionPendingUpdate += $remaining;
            }

            try {
                $this->flushConnectionPending(false);
            } catch (\Throwable) {
            }
        }

        if ($stream->bodyWaiter !== null) {
            $waiter = $stream->bodyWaiter;
            $stream->bodyWaiter = null;

            if (!$waiter->isSettled()) {
                $waiter->resolve(null);
            }
        }

        if ($stream->localEnded) {
            if ($stream->isPush) {
                $this->completePushedStream($stream);

                return;
            }

            $this->removeActiveStream($stream);
        }
    }

    private function completePushedStream(Http2Stream $stream): void
    {
        $request = $stream->pushRequest;
        $status = $stream->status;
        $headers = $stream->headers;
        $body = $stream->noBody ? '' : $stream->bodyBuffer;
        $this->removeActiveStream($stream);

        if ($request === null || $this->pushHandler === null) {
            return;
        }

        if (!$stream->noBody && ResponseDecoder::shouldDecode($headers, $this->options)) {
            try {
                $decoded = ResponseDecoder::decode($headers, $body, $this->options);
                $headers = $decoded['headers'];
                $body = $decoded['body'];
            } catch (ProtocolException) {
                return;
            }
        }

        try {
            $response = new Response($status, $headers, $body, '2.0');
            ($this->pushHandler)($request, $response);
        } catch (\Throwable) {
        }
    }

    private function creditStreamWindow(Http2Stream $stream, int $amount, ?int $deadline = null): void
    {
        if ($this->closed || $amount <= 0) {
            return;
        }

        if (!isset($this->streams[$stream->id]) || $this->streams[$stream->id] !== $stream) {
            return;
        }

        $stream->recvPendingUpdate += $amount;

        if (
            $stream->recvPendingUpdate >= self::WINDOW_UPDATE_THRESHOLD
            || ($stream->recvWindow <= 32767 && $stream->recvPendingUpdate > 0)
        ) {
            $increment = $stream->recvPendingUpdate;
            $stream->recvPendingUpdate = 0;
            $stream->recvWindow += $increment;

            if ($stream->recvWindow > self::MAX_FLOW_WINDOW) {
                throw new ProtocolException('HTTP/2 stream flow control window overflow');
            }

            $this->writeWindowUpdate($stream->id, $increment, $deadline);
        }
    }

    private function flushConnectionPending(bool $force, ?int $deadline = null): void
    {
        if ($this->closed || $this->connectionPendingUpdate <= 0) {
            return;
        }

        if (
            !$force
            && $this->connectionPendingUpdate < self::WINDOW_UPDATE_THRESHOLD
            && $this->recvConnectionWindow > 32767
        ) {
            return;
        }

        $increment = $this->connectionPendingUpdate;
        $this->connectionPendingUpdate = 0;

        if ($this->recvConnectionWindow + $increment > self::MAX_FLOW_WINDOW) {
            throw new ProtocolException('HTTP/2 connection flow control window overflow');
        }

        $this->recvConnectionWindow += $increment;
        $this->writeWindowUpdate(0, $increment, $deadline);
    }

    private function failStream(Http2Stream $stream, \Throwable $error, ?ErrorCode $rstCode): void
    {
        $active = isset($this->streams[$stream->id]) && $this->streams[$stream->id] === $stream;

        if ($stream->error === null) {
            $stream->error = $error;
        }

        $stream->closed = true;

        if ($active && $rstCode !== null && !$this->closed) {
            $this->sendRstBestEffort($stream->id, $rstCode);
        }

        if ($stream->dataCreditedOnReceive) {
            $stream->bodyBuffer = '';
            $stream->bodyOffset = 0;
        } else {
            $remaining = $stream->availableBodyBytes();

            if ($remaining > 0) {
                $stream->creditOnRead = false;
                $stream->bodyBuffer = '';
                $stream->bodyOffset = 0;
                $this->connectionPendingUpdate += $remaining;
            }
        }

        $this->releasePushBuffer($stream);

        if ($active) {
            try {
                $this->flushConnectionPending(true);
            } catch (\Throwable) {
            }
        }

        if ($stream->windowWaiter !== null) {
            $waiter = $stream->windowWaiter;
            $stream->windowWaiter = null;

            if (!$waiter->isSettled()) {
                $waiter->reject($error);
            }
        }

        if ($stream->bodyWaiter !== null) {
            $waiter = $stream->bodyWaiter;
            $stream->bodyWaiter = null;

            if (!$waiter->isSettled()) {
                $waiter->reject($error);
            }
        }

        if (!$stream->headersDeferred->isSettled()) {
            $stream->headersDeferred->reject($error);
        }

        if ($active) {
            unset($this->streams[$stream->id]);
            $this->notifySlotWaiters();
            $this->maybeFinishGoAway();
        }
    }

    private function removeActiveStream(Http2Stream $stream): void
    {
        if (!isset($this->streams[$stream->id]) || $this->streams[$stream->id] !== $stream) {
            return;
        }

        $this->releasePushBuffer($stream);
        unset($this->streams[$stream->id]);
        $stream->closed = true;
        $this->notifySlotWaiters();
        $this->maybeFinishGoAway();
    }

    private function releasePushBuffer(Http2Stream $stream): void
    {
        if (!$stream->isPush) {
            return;
        }

        $buffered = \strlen($stream->bodyBuffer);

        if ($buffered > 0) {
            $this->pushBufferedBytes = \max(0, $this->pushBufferedBytes - $buffered);
            $stream->bodyBuffer = '';
            $stream->bodyOffset = 0;
        }
    }

    private function maybeFinishGoAway(): void
    {
        if ($this->goawayReceived && $this->streams === [] && !$this->closed) {
            $this->closed = true;
            $this->closedToNew = true;
            $this->connection->close();
        }
    }

    private function sendRstBestEffort(int $streamId, ErrorCode $code): void
    {
        if ($this->closed || $this->connection->isClosed() || !$this->writeMutex->tryLock()) {
            return;
        }

        try {
            $data = FrameCodec::encode(RstStream::encode($streamId, $code), $this->peerMaxFrameSize);
            $this->connection->writeAll($data, hrtime(true) + 100_000_000);
        } catch (\Throwable) {
        } finally {
            try {
                $this->writeMutex->unlock();
            } catch (\Throwable) {
            }
        }
    }

    private function abortWithProtocolError(ProtocolException $error): void
    {
        $this->sendGoAwayBestEffort($error->getMessage());
        $this->abort($error);
    }

    private function sendGoAwayBestEffort(string $message): void
    {
        if ($this->closed || $this->connection->isClosed() || !$this->writeMutex->tryLock()) {
            return;
        }

        try {
            $frame = GoAway::encode(0, ErrorCode::PROTOCOL_ERROR, substr($message, 0, 256));
            $data = FrameCodec::encode($frame, $this->peerMaxFrameSize);
            $this->connection->writeAll($data, hrtime(true) + 100_000_000);
        } catch (\Throwable) {
        } finally {
            try {
                $this->writeMutex->unlock();
            } catch (\Throwable) {
            }
        }
    }

    private function abort(\Throwable $error): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->closedToNew = true;
        $streams = $this->streams;
        $this->streams = [];
        $waiters = $this->slotWaiters;
        $this->slotWaiters = [];
        $this->pendingHeaderStreamId = null;
        $this->pendingHeaderBlock = '';
        $this->pendingHeaderEndStream = false;
        $this->pendingHeaderType = null;
        $this->pendingPromisedStreamId = null;
        $this->pendingContinuationCount = 0;
        $this->resetFrameParserState();
        $this->pushBufferedBytes = 0;

        foreach ($streams as $stream) {
            $stream->closed = true;

            if ($stream->error === null) {
                $stream->error = $error;
            }

            if ($stream->windowWaiter !== null) {
                $waiter = $stream->windowWaiter;
                $stream->windowWaiter = null;

                if (!$waiter->isSettled()) {
                    $waiter->reject($error);
                }
            }

            if ($stream->bodyWaiter !== null) {
                $waiter = $stream->bodyWaiter;
                $stream->bodyWaiter = null;

                if (!$waiter->isSettled()) {
                    $waiter->reject($error);
                }
            }

            if (!$stream->headersDeferred->isSettled()) {
                $stream->headersDeferred->reject($error);
            }
        }

        foreach ($waiters as $deferred) {
            if (!$deferred->isSettled()) {
                $deferred->reject($error);
            }
        }

        $this->connection->close();
    }
}
