<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal\Http2;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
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
use Renesans\Http\Client\Internal\TimeoutManager;
use Renesans\Http\Client\Internal\TransportException;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http2\Connection\ConnectionCore;
use Renesans\Http2\Connection\ConnectionError;
use Renesans\Http2\Connection\FlowControl;
use Renesans\Http2\Connection\FlowControlConfig;
use Renesans\Http2\Connection\FrameValidator;
use Renesans\Http2\Connection\HeaderBlock;
use Renesans\Http2\Connection\HeaderBlockAssembler;
use Renesans\Http2\Connection\HeaderBlockType;
use Renesans\Http2\Connection\Role;
use Renesans\Http2\Connection\SettingsState;
use Renesans\Http2\Connection\StreamRegistry;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Exception\CompressionException;
use Renesans\Http2\Exception\HeaderListLimitException;
use Renesans\Http2\Exception\Http2Exception;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameParser;
use Renesans\Http2\FrameType;
use Renesans\Http2\GoAway;
use Renesans\Http2\Hpack\HpackDecoder;
use Renesans\Http2\Hpack\HpackEncoder;
use Renesans\Http2\RstStream;
use Renesans\Http2\Settings;

use function Renesans\Coroutine\await;

final class Http2Connection
{
    private const string PREFACE = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";

    private const int LOCAL_MAX_FRAME_SIZE = 16384;

    private const int LOCAL_INITIAL_WINDOW = 65535;

    private const int MAX_CONCURRENT_PUSH_STREAMS = 16;

    private const int MAX_PUSH_BODY_BYTES = 1048576;

    private const int MAX_TOTAL_PUSH_BUFFER_BYTES = 4194304;

    private const float DEFAULT_STREAM_SLOT_TIMEOUT = 30.0;

    private readonly HpackEncoder $encoder;

    private readonly HpackDecoder $decoder;

    private readonly ConnectionCore $core;

    private readonly SettingsState $settingsState;

    private readonly FlowControl $flow;

    private readonly StreamRegistry $streams;

    private readonly HeaderBlockAssembler $headerBlocks;

    private readonly FrameParser $parser;

    private readonly Mutex $writeMutex;

    private int $lastPromisedStreamId = 0;

    private int $pushBufferedBytes = 0;

    /** @var (\Closure(RequestInterface, ResponseInterface): void)|null */
    private readonly ?\Closure $pushHandler;

    /** @var array<int, Deferred<mixed>> */
    private array $slotWaiters = [];

    /** @var list<array{request: RequestInterface, status: int, headers: array<string, list<string>>, body: string, noBody: bool}> */
    private array $pushQueue = [];

    private bool $pushDispatchScheduled = false;

    private bool $closed = false;

    private bool $goawayReceived = false;

    private bool $closedToNew = false;

    private int $lastUsedAt;

    private bool $initialSettingsReceived = false;

    private readonly TimeoutManager $timeouts;

    /**
     * @param (callable(RequestInterface, ResponseInterface): void)|null $pushHandler
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly HttpClientOptions $options,
        private readonly EventLoop $loop,
        ?callable $pushHandler = null,
        private readonly ?Origin $origin = null,
        ?TimeoutManager $timeouts = null,
    ) {
        $this->timeouts = $timeouts ?? new TimeoutManager($loop);
        $this->encoder = new HpackEncoder(4096);
        $this->decoder = new HpackDecoder(4096);
        $localSettings = self::createLocalSettings($options);
        $this->core = new ConnectionCore(
            Role::Client,
            $localSettings,
            flowConfig: new FlowControlConfig(
                localInitialWindowSize: self::LOCAL_INITIAL_WINDOW,
                peerInitialWindowSize: self::LOCAL_INITIAL_WINDOW,
                connectionSendWindow: self::LOCAL_INITIAL_WINDOW,
                connectionReceiveWindow: self::LOCAL_INITIAL_WINDOW,
                connectionCreditThreshold: 16384,
                connectionCreditLowWatermark: 32767,
                streamCreditThreshold: 16384,
                streamCreditLowWatermark: 32767,
            ),
            initialPeerSettings: new Settings(maxConcurrentStreams: 0xFFFFFFFF),
        );
        $this->settingsState = $this->core->settings;
        $this->flow = $this->core->flow;
        $this->streams = $this->core->streams;
        $this->headerBlocks = $this->core->headers;
        $this->parser = new FrameParser(self::LOCAL_MAX_FRAME_SIZE);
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
            maxConcurrentStreams: $options->http2Push ? self::MAX_CONCURRENT_PUSH_STREAMS : 0,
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
        return $this->streams->count();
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

        $stream = new Http2Stream(
            1,
            $request->getMethod(),
            new Deferred($this->loop),
            true,
            $this->flow->peerInitialWindowSize(),
            $this->flow->localInitialWindowSize(),
        );
        $stream->markLocalEnd();
        $this->streams->add($stream);
        $this->streams->markLocalStreamId(1);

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
            if ($this->getStream($stream->id) === $stream) {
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
            . FrameCodec::encode($this->settingsState->initialLocalFrame(), self::LOCAL_MAX_FRAME_SIZE);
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
        $this->parser->parse(
            $data,
            function (int $type, int $flags, int $streamId, string $payload) use ($deadline): bool {
                if ($this->closed) {
                    return false;
                }

                $this->dispatchIncomingFrame($type, $flags, $streamId, $payload, $deadline);

                return !$this->closed;
            },
        );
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
        return $this->parser->hasBufferedData();
    }

    private function resetFrameParserState(): void
    {
        $this->parser->reset();
    }

    private function dispatchFrame(int $type, int $flags, int $streamId, string $payload, ?int $deadline): void
    {
        $pendingHeaderStreamId = $this->headerBlocks->pendingStreamId();

        if ($pendingHeaderStreamId !== null) {
            if ($type !== FrameType::CONTINUATION->value || $streamId !== $pendingHeaderStreamId) {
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

    /**
     * @param list<string> $suppressedHeaders
     */
    public function sendRequest(
        RequestInterface $request,
        RequestBody $body,
        ?int $deadline,
        array $suppressedHeaders = [],
    ): Http2Response {
        $length = $body->getLength();
        $headers = Http2RequestSerializer::build(
            $request,
            $this->options,
            $length,
            $this->origin,
            $suppressedHeaders,
        );

        $this->waitForStreamSlot($deadline);

        if ($this->closed || $this->connection->isClosed() || $this->closedToNew) {
            throw new TransportException('HTTP/2 connection is closed');
        }

        $id = $this->streams->allocateLocalStreamId();

        if ($id === null) {
            throw new TransportException('HTTP/2 stream identifiers exhausted');
        }

        $stream = new Http2Stream(
            $id,
            $request->getMethod(),
            new Deferred($this->loop),
            true,
            $this->flow->peerInitialWindowSize(),
            $this->flow->localInitialWindowSize(),
        );
        $this->streams->add($stream);

        if ($length === 0) {
            $stream->markLocalEnd();
        }

        try {
            $this->sendHeaderBlock($id, $headers, $stream->endStreamSent, $deadline);

            if (!$stream->endStreamSent) {
                $this->sendRequestStreamBody($request, $stream, $body, $length, $deadline);
                $stream->markLocalEnd();

                if ($stream->endStreamReceived) {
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
            if ($this->getStream($id) === $stream) {
                $this->failStream($stream, $error, ErrorCode::CANCEL);
            }

            throw $error;
        }
    }

    public function cancelStreamFromSource(Http2Stream $stream, ?\Throwable $error = null): void
    {
        if ($this->getStream($stream->id) === $stream) {
            $this->failStream(
                $stream,
                $error ?? new TransportException('HTTP/2 stream cancelled'),
                ErrorCode::CANCEL,
            );

            return;
        }

        if ($stream->endStreamReceived) {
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

        $this->creditConnection($amount, false, $deadline);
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

        if ($deadline <= hrtime(true)) {
            throw new TransportException('Request timed out', true);
        }

        $deferred = $future->getDeferred();
        $timeoutId = $this->timeouts->add($deadline, static function () use ($deferred): void {
            if (!$deferred->isSettled()) {
                $deferred->reject(new TransportException('Request timed out', true));
            }
        });

        try {
            return await($future);
        } finally {
            $this->timeouts->remove($timeoutId);
        }
    }

    private function waitForStreamSlot(?int $deadline): void
    {
        $slotDeadline = $this->slotDeadline($deadline);

        while (
            !$this->closed
            && !$this->closedToNew
            && $this->streams->activeLocalCount() >= $this->settingsState->peer()->maxConcurrentStreams
        ) {
            if ($slotDeadline <= hrtime(true)) {
                throw new TransportException('Request timed out', true);
            }

            $deferred = new Deferred($this->loop);
            $this->slotWaiters[] = $deferred;

            try {
                $this->awaitFuture($deferred->getFuture(), $slotDeadline);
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

    private function slotDeadline(?int $deadline): int
    {
        if ($deadline !== null) {
            return $deadline;
        }

        $timeout = $this->options->requestTimeout > 0.0
            ? $this->options->requestTimeout
            : self::DEFAULT_STREAM_SLOT_TIMEOUT;

        return hrtime(true) + (int) ($timeout * 1_000_000_000);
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
                $stream->markLocalEnd();
            }

            return;
        }

        $offset = 0;
        $length = strlen($data);

        while ($offset < $length) {
            if ($stream->error !== null) {
                throw $stream->error;
            }

            $available = $this->flow->availableSend($stream, $this->settingsState->peer()->maxFrameSize);

            if ($available <= 0) {
                $this->waitForSendWindow($stream, $deadline);

                continue;
            }

            $take = min($available, $length - $offset);
            $chunk = ($offset === 0 && $take === $length) ? $data : substr($data, $offset, $take);
            $isLast = $offset + $take >= $length;
            $this->writeDataFrame($stream->id, $chunk, $endStream && $isLast, $deadline);
            $this->flow->consumeSend($stream, $take);
            $offset += $take;
        }

        if ($endStream) {
            $stream->markLocalEnd();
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
            $max = $this->settingsState->peer()->maxFrameSize;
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
            $data = FrameCodec::encode($frame, $this->settingsState->peer()->maxFrameSize);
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
        } catch (ConnectionError $error) {
            $this->abortWithProtocolError(
                new ProtocolException($error->getMessage(), 0, $error),
                $error->errorCode,
            );

            return;
        } catch (Http2Exception $error) {
            $this->abortWithProtocolError(
                new ProtocolException($error->getMessage(), 0, $error),
                FrameValidator::mapException($error),
            );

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
        if ($this->headerBlocks->pendingStreamId() !== null) {
            if (!$frame->is(FrameType::CONTINUATION) || $frame->streamId !== $this->headerBlocks->pendingStreamId()) {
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
            $ping = FrameValidator::decodePing($frame);

            if (!$ping['ack']) {
                $this->writeFrame(Frame::ping($ping['opaqueData'], true), $deadline);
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
            $code = FrameValidator::decodeRstStream($frame);
            $stream = $this->getStream($frame->streamId);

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
            if ($this->headerBlocks->pendingStreamId() === null) {
                throw new ProtocolException('Unexpected HTTP/2 CONTINUATION frame');
            }

            $this->handleContinuation($frame->flags, $frame->payload);

            return;
        }

        if ($frame->is(FrameType::PUSH_PROMISE)) {
            if (!$this->settingsState->local()->enablePush) {
                throw new ProtocolException('HTTP/2 server push is disabled');
            }

            $this->handlePushPromise($frame);

            return;
        }
    }

    private function handleSettings(Frame $frame, ?int $deadline): void
    {
        $update = $this->settingsState->applyPeerFrame($frame);

        if ($update->acknowledged) {
            return;
        }

        if ($update->has(Settings::HEADER_TABLE_SIZE)) {
            $this->encoder->setMaxTableSize(\min(4096, $update->next->headerTableSize));
        }

        if ($update->has(Settings::MAX_CONCURRENT_STREAMS)) {
            $this->notifySlotWaiters();
        }

        if ($update->has(Settings::INITIAL_WINDOW_SIZE)) {
            $this->flow->applyPeerInitialWindowSize($update->next->initialWindowSize, $this->allStreams());
            $this->wakeWindowWaiters();
        }

        $this->writeFrame(Frame::settings('', true), $deadline);
    }

    private function handleGoAway(Frame $frame): void
    {
        $info = FrameValidator::decodeGoAway($frame);
        $this->goawayReceived = true;
        $this->closedToNew = true;
        $error = new TransportException(
            'HTTP/2 connection received GOAWAY with error code ' . $info['errorCode'],
        );
        $streams = $this->allStreams();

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
        $increment = FrameValidator::decodeWindowUpdateIncrement($streamId, $payload);

        if ($streamId === 0) {
            if (!$this->flow->tryAddConnectionSendWindow($increment)) {
                throw new ProtocolException('HTTP/2 connection flow control window overflow');
            }

            $this->wakeWindowWaiters();

            return;
        }

        $stream = $this->getStream($streamId);

        if ($stream === null) {
            return;
        }

        if (!$this->flow->tryAddStreamSendWindow($stream, $increment)) {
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
        foreach ($this->allStreams() as $stream) {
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

        $parent = $this->getStream($frame->streamId);

        if ($parent === null || $parent->reset || $parent->error !== null) {
            throw new ProtocolException('HTTP/2 PUSH_PROMISE frame received on an unknown or closed stream');
        }

        $block = '';
        $promisedId = 0;
        $completed = $this->headerBlocks->startPushPromise(
            $frame->streamId,
            $frame->flags,
            $frame->payload,
            $this->options->maxHeaderBytes,
            $block,
            $promisedId,
        );

        if ($promisedId <= $this->lastPromisedStreamId) {
            $this->headerBlocks->reset();

            throw new ProtocolException('Invalid HTTP/2 PUSH_PROMISE promised stream ID');
        }

        if ($this->streams->has($promisedId)) {
            $this->headerBlocks->reset();

            throw new ProtocolException('Conflicting HTTP/2 PUSH_PROMISE promised stream ID');
        }

        if ($completed) {
            $this->finishPushPromise($frame->streamId, $promisedId, $block ?? '');

            return;
        }
    }

    private function finishPushPromise(int $parentStreamId, int $promisedId, string $block): void
    {
        $parent = $this->getStream($parentStreamId);

        if ($parent === null || $parent->reset || $parent->error !== null) {
            throw new ProtocolException('HTTP/2 PUSH_PROMISE parent stream is no longer active');
        }

        if ($this->goawayReceived || $this->closedToNew) {
            throw new ProtocolException('HTTP/2 PUSH_PROMISE frame received after GOAWAY');
        }

        if ($promisedId <= 0 || ($promisedId % 2) !== 0 || $promisedId <= $this->lastPromisedStreamId) {
            throw new ProtocolException('Invalid HTTP/2 PUSH_PROMISE promised stream ID');
        }

        if ($this->streams->has($promisedId)) {
            throw new ProtocolException('Conflicting HTTP/2 PUSH_PROMISE promised stream ID');
        }

        try {
            $decoded = $this->decoder->decode($block, 512);
        } catch (HeaderListLimitException $error) {
            throw ConnectionError::connection(
                ErrorCode::ENHANCE_YOUR_CALM,
                $error->countExceeded
                    ? 'Header list exceeds maximum header count'
                    : 'Header list exceeds maximum size',
            );
        } catch (CompressionException $error) {
            throw ConnectionError::connection(
                ErrorCode::COMPRESSION_ERROR,
                'HTTP/2 HPACK decoding failed: ' . $error->getMessage(),
                $error,
            );
        }

        if ($this->decoder->getLastHeaderSize() > $this->options->maxHeaderBytes) {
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

        foreach ($this->allStreams() as $activeStream) {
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
        $stream = new Http2Stream(
            $promisedId,
            $parsed['method'],
            new Deferred($this->loop),
            false,
            $this->flow->peerInitialWindowSize(),
            $this->flow->localInitialWindowSize(),
        );
        $stream->markLocalEnd();
        $stream->isPush = true;
        $stream->dataCreditedOnReceive = true;
        $stream->pushRequest = $request;
        $this->streams->add($stream);
        $this->streams->markPeerStreamId($promisedId);
        $this->lastPromisedStreamId = $promisedId;
        $this->lastUsedAt = hrtime(true);
    }

    private function handleHeadersStart(int $flags, int $streamId, string $payload): void
    {
        if ($streamId === 0) {
            throw new ProtocolException('HTTP/2 HEADERS frame must have a non-zero stream ID');
        }

        if (($streamId % 2) === 0 && !$this->streams->has($streamId)) {
            throw new ProtocolException('HTTP/2 HEADERS frame received for an unpromised stream');
        }

        $block = '';
        $endStream = false;
        $completed = $this->headerBlocks->startFlat(
            $streamId,
            $flags,
            $payload,
            $this->options->maxHeaderBytes,
            $block,
            $endStream,
        );

        if ($completed) {
            $this->finishHeaderBlock($streamId, $block ?? '', $endStream);
        }
    }

    private function handleContinuation(int $flags, string $payload): void
    {
        $pendingStreamId = $this->headerBlocks->pendingStreamId();

        if ($pendingStreamId === null) {
            throw new ProtocolException('Unexpected HTTP/2 CONTINUATION frame');
        }

        $block = $this->headerBlocks->appendFrame(
            new Frame(FrameType::CONTINUATION->value, $flags, $pendingStreamId, $payload),
            $this->options->maxHeaderBytes,
        );

        if ($block === null) {
            return;
        }

        if ($block->type === HeaderBlockType::PushPromise) {
            $this->finishPushPromise($block->streamId, $block->promisedStreamId ?? 0, $block->block);

            return;
        }

        $this->finishHeaderBlock($block->streamId, $block->block, $block->endStream);
    }

    private function finishHeaderBlock(int $streamId, string $block, bool $endStream): void
    {
        try {
            $decoded = $this->decoder->decode($block, 512);
        } catch (HeaderListLimitException $error) {
            throw ConnectionError::connection(
                ErrorCode::ENHANCE_YOUR_CALM,
                $error->countExceeded
                    ? 'Header list exceeds maximum header count'
                    : 'Header list exceeds maximum size',
            );
        } catch (CompressionException $error) {
            throw ConnectionError::connection(
                ErrorCode::COMPRESSION_ERROR,
                'HTTP/2 HPACK decoding failed: ' . $error->getMessage(),
                $error,
            );
        }

        $stream = $this->getStream($streamId);

        if ($stream === null) {
            return;
        }

        if ($this->decoder->getLastHeaderSize() > $this->options->maxHeaderBytes) {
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

            if ($status === 101) {
                $this->failStream(
                    $stream,
                    new ProtocolException('HTTP/2 does not permit 101 Switching Protocols'),
                    ErrorCode::PROTOCOL_ERROR,
                );

                return;
            }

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
            $stream->markHeadersReceived();
            $stream->status = $status;
            $stream->headers = $parsed['headers'];
            $stream->expectedContentLength = $parsed['contentLength'];
            $stream->noBody = strtoupper($stream->method) === 'HEAD' || $status === 204 || $status === 304;

            if (
                !$stream->noBody
                && $stream->expectedContentLength !== null
                && $stream->expectedContentLength > $this->options->maxResponseBytes
            ) {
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

        if (($streamId % 2) === 0 && !$this->streams->has($streamId)) {
            throw new ProtocolException('HTTP/2 DATA frame received for an unpromised stream');
        }

        $flowLength = \strlen($payload);
        $data = FrameValidator::extractDataPayload($flags, $payload);

        try {
            $this->flow->receiveConnection($flowLength);
        } catch (ConnectionError $error) {
            throw new ProtocolException($error->getMessage(), 0, $error);
        }

        $stream = $this->getStream($streamId);

        if ($stream === null) {
            $this->creditConnection($flowLength);

            return;
        }

        if (!$this->flow->receiveStream($stream, $flowLength)) {
            $this->creditConnection($flowLength);
            $this->flushConnectionPending(false);
            $this->failStream(
                $stream,
                new ProtocolException('HTTP/2 stream flow control window exceeded'),
                ErrorCode::FLOW_CONTROL_ERROR,
            );

            return;
        }

        if (!$stream->headersResolved) {
            $this->creditConnection($flowLength);
            $this->flushConnectionPending(false);
            $this->failStream(
                $stream,
                new ProtocolException('HTTP/2 DATA frame received before response headers'),
                ErrorCode::PROTOCOL_ERROR,
            );

            return;
        }

        $dataLength = \strlen($data);

        if ($stream->isPush) {
            if (!$stream->noBody && $dataLength > 0) {
                $newPushBytes = $stream->bodyReceived + $dataLength;

                if (
                    $newPushBytes > $this->options->maxResponseBytes
                    || $newPushBytes > self::MAX_PUSH_BODY_BYTES
                    || $this->pushBufferedBytes + $dataLength > self::MAX_TOTAL_PUSH_BUFFER_BYTES
                ) {
                    $this->creditConnection($flowLength);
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

            $this->creditConnection($flowLength);
            $this->creditStreamWindow($stream, $flowLength);

            if (($flags & Flags::END_STREAM) !== 0) {
                $this->completeRemoteStream($stream);
            }

            return;
        }

        if ($stream->noBody) {
            $this->creditConnection($flowLength);
            $this->creditStreamWindow($stream, $flowLength);
            $dataLength = 0;
        } elseif ($dataLength > 0) {
            if ($stream->bodyReceived + $dataLength > $this->options->maxResponseBytes) {
                $this->creditConnection($flowLength);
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
                $this->creditConnection($nonData);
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
            $this->creditConnection($flowLength);
        }

        if (($flags & Flags::END_STREAM) !== 0) {
            $this->completeRemoteStream($stream);
        }
    }

    private function completeRemoteStream(Http2Stream $stream): void
    {
        if ($stream->error !== null || $stream->endStreamReceived) {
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

        $stream->markRemoteEnd();

        if (!$stream->dataCreditedOnReceive) {
            $remaining = $stream->availableBodyBytes();

            if ($remaining > 0) {
                $stream->creditOnRead = false;
            }

            if ($remaining > 0) {
                $this->creditConnection($remaining);
            }

            $this->flushConnectionPending(false);
        }

        if ($stream->bodyWaiter !== null) {
            $waiter = $stream->bodyWaiter;
            $stream->bodyWaiter = null;

            if (!$waiter->isSettled()) {
                $waiter->resolve(null);
            }
        }

        if ($stream->endStreamSent) {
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
        $noBody = $stream->noBody;
        $this->removeActiveStream($stream);

        if ($request === null || $this->pushHandler === null) {
            return;
        }

        $this->pushQueue[] = [
            'request' => $request,
            'status' => $status,
            'headers' => $headers,
            'body' => $body,
            'noBody' => $noBody,
        ];

        if (!$this->pushDispatchScheduled) {
            $this->pushDispatchScheduled = true;
            Coroutine::createOn($this->loop, $this->drainPushQueue(...));
        }
    }

    private function drainPushQueue(): void
    {
        try {
            while ($this->pushQueue !== []) {
                $item = array_shift($this->pushQueue);
                $handler = $this->pushHandler;

                if ($handler === null) {
                    continue;
                }

                $headers = $item['headers'];
                $body = $item['body'];

                $codings = $item['noBody']
                    ? null
                    : ResponseDecoder::codingsForResponse(
                        $headers,
                        $this->options,
                        $item['request']->getMethod(),
                        $item['status'],
                    );

                if ($codings !== null) {
                    try {
                        $decoded = ResponseDecoder::decodeWithCodings($headers, $body, $this->options, $codings);
                        $headers = $decoded['headers'];
                        $body = $decoded['body'];
                    } catch (ProtocolException $error) {
                        $this->reportError('pushed response decompression failed', $error);

                        continue;
                    }
                }

                try {
                    $handler($item['request'], new Response($item['status'], $headers, $body, '2.0'));
                } catch (\Throwable $error) {
                    $this->reportError('push handler failed', $error);
                }
            }
        } finally {
            $this->pushDispatchScheduled = false;

            if ($this->pushQueue !== []) {
                $this->pushDispatchScheduled = true;
                Coroutine::createOn($this->loop, $this->drainPushQueue(...));
            }
        }
    }

    private function reportError(string $context, \Throwable $error): void
    {
        \error_log(sprintf('HTTP/2 %s: %s: %s', $context, $error::class, $error->getMessage()));
    }

    private function creditConnection(int $amount, bool $force = false, ?int $deadline = null): void
    {
        if ($this->closed || $amount <= 0) {
            return;
        }

        try {
            $increment = $this->flow->creditConnection($amount, $force);
        } catch (ConnectionError $error) {
            throw new ProtocolException($error->getMessage(), 0, $error);
        }

        if ($increment !== null) {
            $this->writeWindowUpdate(0, $increment, $deadline);
        }
    }

    private function creditStreamWindow(Http2Stream $stream, int $amount, ?int $deadline = null): void
    {
        if ($this->closed || $amount <= 0) {
            return;
        }

        if ($this->getStream($stream->id) !== $stream) {
            return;
        }

        try {
            $increment = $this->flow->creditStream($stream, $amount);
        } catch (ConnectionError $error) {
            throw new ProtocolException($error->getMessage(), 0, $error);
        }

        if ($increment !== null) {
            $this->writeWindowUpdate($stream->id, $increment, $deadline);
        }
    }

    private function flushConnectionPending(bool $force, ?int $deadline = null): void
    {
        if ($this->closed) {
            return;
        }

        try {
            $increment = $this->flow->flushConnectionReceiveCredit($force);
        } catch (ConnectionError $error) {
            throw new ProtocolException($error->getMessage(), 0, $error);
        }

        if ($increment !== null) {
            $this->writeWindowUpdate(0, $increment, $deadline);
        }
    }

    private function failStream(Http2Stream $stream, \Throwable $error, ?ErrorCode $rstCode): void
    {
        $active = $this->getStream($stream->id) === $stream;

        if ($stream->error === null) {
            $stream->error = $error;
        }

        $stream->markReset();
        $this->flow->discardStreamCredit($stream);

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
                $this->creditConnection($remaining, true);
            }
        }

        $this->releasePushBuffer($stream);

        if ($active) {
            try {
                $this->flushConnectionPending(true);
            } catch (\Throwable $error) {
                $this->reportError('stream cleanup flush failed', $error);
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
            $this->streams->remove($stream);
            $this->notifySlotWaiters();
            $this->maybeFinishGoAway();
        }
    }

    private function removeActiveStream(Http2Stream $stream): void
    {
        if ($this->getStream($stream->id) !== $stream) {
            return;
        }

        $this->releasePushBuffer($stream);
        $this->streams->remove($stream);
        $stream->markReset();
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

    private function getStream(int $streamId): ?Http2Stream
    {
        $stream = $this->streams->get($streamId);

        return $stream instanceof Http2Stream ? $stream : null;
    }

    /**
     * @return array<int, Http2Stream>
     */
    private function allStreams(): array
    {
        $streams = [];

        foreach ($this->streams->all() as $id => $stream) {
            if ($stream instanceof Http2Stream) {
                $streams[$id] = $stream;
            }
        }

        return $streams;
    }

    private function maybeFinishGoAway(): void
    {
        if ($this->goawayReceived && $this->streams->isEmpty() && !$this->closed) {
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
            $data = FrameCodec::encode(
                RstStream::encode($streamId, $code),
                $this->settingsState->peer()->maxFrameSize,
            );
            $this->connection->writeAll($data, hrtime(true) + 100_000_000);
        } catch (\Throwable $error) {
            $this->reportError('RST_STREAM write failed', $error);
        } finally {
            try {
                $this->writeMutex->unlock();
            } catch (\Throwable $error) {
                $this->reportError('write mutex unlock failed', $error);
            }
        }
    }

    private function abortWithProtocolError(
        ProtocolException $error,
        ErrorCode $errorCode = ErrorCode::PROTOCOL_ERROR,
    ): void {
        $this->sendGoAwayBestEffort($error->getMessage(), $errorCode);
        $this->abort($error);
    }

    private function sendGoAwayBestEffort(
        string $message,
        ErrorCode $errorCode = ErrorCode::PROTOCOL_ERROR,
    ): void {
        if ($this->closed || $this->connection->isClosed() || !$this->writeMutex->tryLock()) {
            return;
        }

        try {
            $frame = GoAway::encode(0, $errorCode, substr($message, 0, 256));
            $data = FrameCodec::encode($frame, $this->settingsState->peer()->maxFrameSize);
            $this->connection->writeAll($data, hrtime(true) + 100_000_000);
        } catch (\Throwable $error) {
            $this->reportError('GOAWAY write failed', $error);
        } finally {
            try {
                $this->writeMutex->unlock();
            } catch (\Throwable $error) {
                $this->reportError('write mutex unlock failed', $error);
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
        $streams = $this->allStreams();
        $this->streams->clear();
        $waiters = $this->slotWaiters;
        $this->slotWaiters = [];
        $this->headerBlocks->reset();
        $this->flow->clearWithheldStreamCredits();
        $this->resetFrameParserState();
        $this->pushBufferedBytes = 0;

        foreach ($streams as $stream) {
            $stream->markReset();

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
