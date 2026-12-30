<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Future;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\ReasonPhrases;
use Renesans\Http\RequestScopeInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Stream;
use Renesans\Http\Message\Uri;
use Renesans\Http2\Connection\ConnectionCore;
use Renesans\Http2\Connection\ConnectionError;
use Renesans\Http2\Connection\FlowControl;
use Renesans\Http2\Connection\FlowControlConfig;
use Renesans\Http2\Connection\FrameValidator;
use Renesans\Http2\Connection\HeaderValidator;
use Renesans\Http2\Connection\Role;
use Renesans\Http2\Connection\SettingsState;
use Renesans\Http2\Connection\SettingsUpdate;
use Renesans\Http2\ConnectionPreface;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Exception\CompressionException;
use Renesans\Http2\Exception\FrameSizeException;
use Renesans\Http2\Exception\HeaderListLimitException;
use Renesans\Http2\Exception\HeaderException;
use Renesans\Http2\Exception\ProtocolException;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameParser;
use Renesans\Http2\FrameType;
use Renesans\Http2\GoAway;
use Renesans\Http2\Hpack\HpackDecoder;
use Renesans\Http2\Hpack\HpackEncoder;
use Renesans\Http2\Ping;
use Renesans\Http2\Server\RequestHead;
use Renesans\Http2\Server\RequestHeaderValidator;
use Renesans\Http2\Settings;
use Renesans\Http2\WindowUpdate;
use Renesans\Server\Connection;
use Renesans\Server\Exception\ConnectionClosedException;
use Renesans\Server\Exception\TimeoutException;
use RuntimeException;
use Throwable;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

final class Http2Connection
{
    private const int WINDOW_UPDATE_THRESHOLD = 16384;

    private const int CONNECTION_UNREAD_HIGH_WATERMARK = 65535;

    private const float DEFAULT_FRAME_TIMEOUT = 30.0;

    private const float DEFAULT_HEADER_TIMEOUT = 60.0;

    private readonly FrameParser $parser;

    /**
     * @var \Closure(int, int, int, string): bool
     */
    private readonly \Closure $rawFrameHandler;

    private readonly HpackEncoder $encoder;

    private readonly HpackDecoder $decoder;

    private readonly ConnectionCore $core;

    private readonly SettingsState $settingsState;

    private readonly FlowControl $flow;

    private readonly Http2StreamRegistry $streams;

    private readonly Http2HeaderBlockAssembler $headerBlocks;

    private readonly Http2FrameWriter $writer;

    private Http2ResponseSender $sender;

    private readonly Http2PushManager $pushManager;

    /** @var array{string, int} */
    private readonly array $remoteAddress;

    /** @var array{string, int} */
    private readonly array $localAddress;

    /** @var array<int, Future<mixed>> */
    private array $tasks = [];

    private int $nextTaskId = 0;

    private int $connectionUnreadBytes = 0;

    private ?int $frameDeadline = null;

    private ?int $headerDeadline = null;

    private readonly float $frameTimeout;

    private readonly float $headerTimeout;

    private readonly float $bodyTimeout;

    /** @var (\Closure(Throwable, ServerRequestInterface): ResponseInterface)|null */
    private readonly ?\Closure $errorDispatch;

    private ?int $trailingStreamId = null;

    private bool $closing = false;

    private bool $goAwaySent = false;

    private bool $goAwayReceived = false;

    /**
     * @param callable(ServerRequestInterface): ResponseInterface $dispatch
     * @param (callable(ServerRequestInterface): iterable<mixed>)|null $pushHandler
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly HttpServerOptions $options,
        private readonly mixed $dispatch,
        private readonly mixed $pushHandler = null,
        ?float $frameTimeout = null,
        ?float $headerTimeout = null,
        private readonly ?RequestScopeInterface $requestScope = null,
        private readonly ?LoggerInterface $logger = null,
        ?callable $errorDispatch = null,
    ) {
        $defaultTimeout = $options->keepAliveTimeout > 0.0 ? $options->keepAliveTimeout : null;
        $resolvedFrameTimeout = $frameTimeout ?? $defaultTimeout ?? self::DEFAULT_FRAME_TIMEOUT;
        $resolvedHeaderTimeout = $headerTimeout ?? $defaultTimeout ?? self::DEFAULT_HEADER_TIMEOUT;
        $this->frameTimeout = $resolvedFrameTimeout > 0.0 ? $resolvedFrameTimeout : 0.0;
        $this->headerTimeout = $resolvedHeaderTimeout > 0.0 ? $resolvedHeaderTimeout : 0.0;
        $this->bodyTimeout = $options->requestBodyTimeout > 0.0 ? $options->requestBodyTimeout : 0.0;
        $this->errorDispatch = $errorDispatch === null ? null : \Closure::fromCallable($errorDispatch);

        $this->parser = new FrameParser($options->http2MaxFrameSize);
        $this->rawFrameHandler = $this->handleRawFrame(...);
        $this->encoder = new HpackEncoder();
        $this->decoder = new HpackDecoder();
        $localSettings = self::createSettingsFrame($options);
        $this->core = new ConnectionCore(
            Role::Server,
            $localSettings,
            flowConfig: new FlowControlConfig(
                localInitialWindowSize: $localSettings->initialWindowSize,
                peerInitialWindowSize: 65535,
                connectionSendWindow: 65535,
                connectionReceiveWindow: 65535,
                connectionCreditThreshold: self::WINDOW_UPDATE_THRESHOLD,
                connectionCreditLowWatermark: 0,
                streamCreditThreshold: \min(self::WINDOW_UPDATE_THRESHOLD, \max(1, $localSettings->initialWindowSize)),
                streamCreditLowWatermark: 0,
            ),
            initialPeerSettings: new Settings(maxConcurrentStreams: 0xFFFFFFFF),
        );
        $this->settingsState = $this->core->settings;
        $this->flow = $this->core->flow;
        $this->streams = new Http2StreamRegistry($this->core->streams);
        $this->headerBlocks = new Http2HeaderBlockAssembler($this->core->headers);
        $this->writer = new Http2FrameWriter($connection);
        $this->remoteAddress = Http2RequestBuilder::splitAddress($connection->getRemoteAddress());
        $this->localAddress = Http2RequestBuilder::splitAddress($connection->getLocalAddress());
        $this->sender = new Http2ResponseSender(
            $options,
            $this->writer,
            $this->encoder,
            $this->flow,
            fn (Http2Stream $stream): bool => $this->isStreamWritable($stream),
            function (Http2Stream $stream, ErrorCode $code): void {
                $this->resetStream($stream, $code);
            },
        );
        $this->pushManager = new Http2PushManager(
            $options,
            $this->streams,
            $this->writer,
            $this->encoder,
            $pushHandler,
            fn (Http2Stream $stream): bool => $this->isStreamWritable($stream),
            fn (): bool => !$this->closing && !$this->goAwayReceived && !$connection->isClosed(),
            function (callable $callback): void {
                $this->spawn($callback);
            },
            function (Http2Stream $stream, RequestHead $head): void {
                $this->runPushedRequest($stream, $head);
            },
            fn (): int => $this->flow->peerInitialWindowSize(),
        );
    }

    public static function createSettingsFrame(HttpServerOptions $options): Settings
    {
        return new Settings(
            headerTableSize: 4096,
            enablePush: false,
            maxConcurrentStreams: $options->http2MaxConcurrentStreams,
            initialWindowSize: $options->http2InitialWindowSize,
            maxFrameSize: $options->http2MaxFrameSize,
            maxHeaderListSize: $options->maxHeaderBytes,
        );
    }

    public function run(
        string $initialData,
        bool $prefaceExpected,
        ?string $upgradeSettingsPayload = null,
        ?ServerRequestInterface $upgradeRequest = null,
    ): void {
        $stream = $this->connection->getStream();

        if (\is_resource($stream)) {
            self::quietBool(fn (): bool => \stream_set_blocking($stream, false));
        }

        try {
            $this->writer->writeFrame($this->settingsState->initialLocalFrame());

            if ($upgradeSettingsPayload !== null) {
                $this->applySettingsPayload($upgradeSettingsPayload);
            }

            if ($upgradeRequest !== null) {
                $this->startUpgradeRequest($upgradeRequest);
            }

            $input = $initialData;

            if ($prefaceExpected) {
                $prefaceLength = \strlen(ConnectionPreface::BYTES);

                while (\strlen($input) < $prefaceLength) {
                    $chunk = $this->connection->read($this->options->readChunkSize);

                    if ($chunk === '') {
                        return;
                    }

                    $input .= $chunk;
                }

                if (!\str_starts_with($input, ConnectionPreface::BYTES)) {
                    throw new Http2ConnectionError(ErrorCode::PROTOCOL_ERROR, 'Invalid HTTP/2 connection preface');
                }

                $input = \substr($input, $prefaceLength);
            }

            if ($input !== '') {
                $this->processBytes($input);
            }

            while (!$this->closing && !$this->connection->isClosed()) {
                $chunk = $this->connection->read($this->options->readChunkSize, $this->nextReadTimeout());

                if ($chunk === '') {
                    break;
                }

                $this->processBytes($chunk);
            }
        } catch (Http2ConnectionError $error) {
            $this->sendGoAway($error->errorCode, $error->getMessage());
        } catch (ConnectionError $error) {
            $this->sendGoAway($error->errorCode, $error->getMessage());
        } catch (TimeoutException) {
            $this->sendGoAway(ErrorCode::ENHANCE_YOUR_CALM, 'HTTP/2 frame or header timeout');
        } catch (FrameSizeException $error) {
            $this->sendGoAway(ErrorCode::FRAME_SIZE_ERROR, $error->getMessage());
        } catch (CompressionException $error) {
            $this->sendGoAway(ErrorCode::COMPRESSION_ERROR, $error->getMessage());
        } catch (ProtocolException $error) {
            $this->sendGoAway(ErrorCode::PROTOCOL_ERROR, $error->getMessage());
        } catch (ConnectionClosedException) {
            // Peer already closed the connection; no GOAWAY can be sent.
        } catch (Throwable $error) {
            $this->logError('HTTP/2 connection failed', $error);
            $this->sendGoAway(ErrorCode::INTERNAL_ERROR, 'Internal server error');
        } finally {
            $this->closing = true;
            $this->failOpenStreams();
            $this->awaitTasks();
        }
    }

    private function startUpgradeRequest(ServerRequestInterface $request): void
    {
        $stream = new Http2Stream(
            1,
            $this->flow->peerInitialWindowSize(),
            $this->flow->localInitialWindowSize(),
        );
        $stream->markHeadersReceived();
        $stream->markRemoteEnd();
        $stream->requestTime = \microtime(true);
        $body = $request->getBody();
        $rawBody = $body->getContents();
        $bodySize = $body->getSize();

        if ($body->isSeekable()) {
            try {
                $body->rewind();
            } catch (Throwable $error) {
                $this->logWarning('Failed to rewind HTTP/2 upgrade request body', $error);
                $request = $request->withBody(new Stream($rawBody));
            }
        } else {
            $request = $request->withBody(new Stream($rawBody));
        }

        $bodyStream = new Http2BodyStream($bodySize);

        try {
            $bodyStream->push($rawBody);
        } finally {
            $bodyStream->finish();
        }

        $stream->bodyStream = $bodyStream;
        $stream->head = null;
        $this->streams->add($stream);
        $this->streams->advanceClientStreamId(1);

        $this->spawn(function () use ($stream, $request): void {
            $this->runInRequestScope(function () use ($stream, $request): void {
                try {
                    $response = ($this->dispatch)($request);

                    try {
                        $this->pushManager->maybeStartPushes($stream, $request);
                    } catch (Throwable $error) {
                        $this->logWarning(
                            'HTTP/2 push initiation failed',
                            $error,
                            ['stream_id' => $stream->id],
                        );
                    }

                    $this->sender->sendResponse($stream, $response, $request->getMethod(), $request);
                } catch (Throwable $error) {
                    $this->logError(
                        'HTTP/2 upgrade request handler failed',
                        $error,
                        ['stream_id' => $stream->id],
                    );
                } finally {
                    $stream->responseDone = true;
                    $stream->bodyStream?->close();
                    $this->maybeCloseStream($stream);
                }
            });
        });
    }

    private function processBytes(string $data): void
    {
        $this->parser->parse($data, $this->rawFrameHandler);
    }

    private function nextReadTimeout(): ?float
    {
        $now = \hrtime(true);

        if ($this->parser->hasBufferedData()) {
            if ($this->frameTimeout <= 0.0) {
                $this->frameDeadline = null;
            } else {
                $this->frameDeadline ??= $now + (int) ($this->frameTimeout * 1_000_000_000.0);
            }
        } else {
            $this->frameDeadline = null;
        }

        if ($this->headerBlocks->pendingStreamId() !== null) {
            if ($this->headerTimeout <= 0.0) {
                $this->headerDeadline = null;
            } else {
                $this->headerDeadline ??= $now + (int) ($this->headerTimeout * 1_000_000_000.0);
            }
        } else {
            $this->headerDeadline = null;
        }

        $deadline = null;

        if ($this->frameDeadline !== null) {
            $deadline = $this->frameDeadline;
        }

        if ($this->headerDeadline !== null && ($deadline === null || $this->headerDeadline < $deadline)) {
            $deadline = $this->headerDeadline;
        }

        if ($deadline === null) {
            return null;
        }

        $remaining = ($deadline - $now) / 1_000_000_000.0;

        if ($remaining <= 0.0) {
            throw new Http2ConnectionError(ErrorCode::ENHANCE_YOUR_CALM, 'HTTP/2 frame or header timeout');
        }

        return \max($remaining, 0.000001);
    }

    private function handleRawFrame(int $type, int $flags, int $streamId, string $payload): bool
    {
        if ($this->closing) {
            return false;
        }

        $pendingHeadersStreamId = $this->headerBlocks->pendingStreamId();

        if ($pendingHeadersStreamId !== null) {
            if ($type !== FrameType::CONTINUATION->value || $streamId !== $pendingHeadersStreamId) {
                throw new Http2ConnectionError(ErrorCode::PROTOCOL_ERROR, 'Expected CONTINUATION frame');
            }

            $this->handleContinuation($flags, $payload);

            return !$this->closing;
        }

        match ($type) {
            FrameType::DATA->value => $this->handleData($streamId, $flags, $payload),
            FrameType::HEADERS->value => $this->handleHeaders($streamId, $flags, $payload),
            FrameType::PRIORITY->value => $this->handlePriority($streamId, $payload),
            FrameType::RST_STREAM->value => $this->handleRstStream($streamId, $payload),
            FrameType::SETTINGS->value => $this->handleSettings($streamId, $flags, $payload),
            FrameType::PUSH_PROMISE->value => throw new Http2ConnectionError(ErrorCode::PROTOCOL_ERROR, 'Client must not send PUSH_PROMISE'),
            FrameType::PING->value => $this->handlePing($streamId, $flags, $payload),
            FrameType::GOAWAY->value => $this->handleGoAway($streamId, $payload),
            FrameType::WINDOW_UPDATE->value => $this->handleWindowUpdate($streamId, $payload),
            FrameType::CONTINUATION->value => throw new Http2ConnectionError(ErrorCode::PROTOCOL_ERROR, 'Unexpected CONTINUATION frame'),
            default => null,
        };

        return !$this->closing;
    }

    private function handleHeaders(int $streamId, int $flags, string $payload): void
    {
        if ($streamId === 0) {
            throw new Http2ConnectionError(ErrorCode::PROTOCOL_ERROR, 'HEADERS frame must not be on stream 0');
        }

        $existingStream = $this->streams->get($streamId);

        if ($existingStream !== null) {
            if ($existingStream->reset || $existingStream->endStreamReceived) {
                $this->writer->sendRstStream($streamId, ErrorCode::STREAM_CLOSED);

                return;
            }

            $this->trailingStreamId = $streamId;
        } elseif (!$this->streams->isValidNewPeerStreamId($streamId)) {
            throw new Http2ConnectionError(ErrorCode::PROTOCOL_ERROR, 'Invalid stream identifier');
        } else {
            $this->trailingStreamId = null;
        }

        $block = null;
        $endStream = false;
        $completed = $this->headerBlocks->startFlat(
            $streamId,
            $flags,
            $payload,
            $this->options->maxHeaderBytes,
            $block,
            $endStream,
        );

        if ($existingStream === null) {
            $this->streams->advanceClientStreamId($streamId);
        }

        $this->headerDeadline = null;

        if ($completed) {
            $this->finishHeaders($streamId, $block ?? '', $endStream);
        }
    }

    private function handleContinuation(int $flags, string $payload): void
    {
        $block = null;
        $endStream = false;
        $streamId = $this->headerBlocks->appendFlat(
            $flags,
            $payload,
            $this->options->maxHeaderBytes,
            $block,
            $endStream,
        );

        if ($streamId !== null) {
            $this->headerDeadline = null;
            $this->finishHeaders($streamId, $block ?? '', $endStream);
        }
    }

    private function finishHeaders(int $streamId, string $block, bool $endStream): void
    {
        $isTrailing = $this->trailingStreamId === $streamId;
        $this->trailingStreamId = null;

        try {
            $headers = $this->decoder->decode(
                $block,
                \max(1024, $this->options->maxHeaderCount * 4),
            );
        } catch (HeaderListLimitException $error) {
            throw new Http2ConnectionError(
                ErrorCode::ENHANCE_YOUR_CALM,
                $error->countExceeded
                    ? 'Header list exceeds maximum header count'
                    : 'Header list exceeds maximum size',
            );
        } catch (CompressionException $error) {
            throw new Http2ConnectionError(ErrorCode::COMPRESSION_ERROR, $error->getMessage());
        }

        if ($this->goAwayReceived) {
            $this->writer->sendRstStream($streamId, ErrorCode::REFUSED_STREAM);

            return;
        }

        if ($isTrailing) {
            $stream = $this->streams->get($streamId);

            if ($stream === null) {
                return;
            }

            if (
                !$endStream
                || $this->decoder->getLastHeaderCount() > $this->options->maxHeaderCount
                || $this->decoder->getLastHeaderSize() > $this->options->maxHeaderBytes
                || HeaderValidator::validateHeaderList($headers, false, false, true) !== null
            ) {
                $this->resetStream($stream, ErrorCode::PROTOCOL_ERROR);

                return;
            }

            $stream->trailers = $headers;
            $stream->markRemoteEnd();
            $stream->cancelDeadline();
            $this->flow->discardStreamCredit($stream);

            if (
                $stream->contentLength !== null
                && $stream->contentLength !== $stream->receivedBodyBytes
            ) {
                $stream->bodyStream?->fail(new HttpException(400, 'Content-Length mismatch'));
                $this->resetStream($stream, ErrorCode::PROTOCOL_ERROR);

                return;
            }

            $stream->bodyStream?->finish();
            $this->maybeCloseStream($stream);

            return;
        }

        if (
            $this->decoder->getLastHeaderCount() > $this->options->maxHeaderCount
            || $this->decoder->getLastHeaderSize() > $this->options->maxHeaderBytes
        ) {
            $rejectionHead = null;

            try {
                $rejectionHead = RequestHeaderValidator::validate($headers);
            } catch (HeaderException $error) {
                \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
            }

            $this->startRejectingStream($streamId, 431, $endStream, $rejectionHead);

            return;
        }

        try {
            $head = RequestHeaderValidator::validate($headers);
            $contentLength = Http2RequestValidator::validate($head);
        } catch (HeaderException) {
            $this->writer->sendRstStream($streamId, ErrorCode::PROTOCOL_ERROR);

            return;
        }

        if (($this->connection->isTls() && $head->scheme !== 'https') || (!$this->connection->isTls() && $head->scheme !== 'http')) {
            $this->writer->sendRstStream($streamId, ErrorCode::PROTOCOL_ERROR);

            return;
        }

        if ($this->streams->count() >= $this->options->http2MaxConcurrentStreams) {
            $this->writer->sendRstStream($streamId, ErrorCode::REFUSED_STREAM);

            return;
        }

        if ($contentLength !== null && $contentLength > $this->options->maxBodyBytes) {
            $this->startRejectingStream($streamId, 413, $endStream, $head);

            return;
        }

        $stream = new Http2Stream(
            $streamId,
            $this->flow->peerInitialWindowSize(),
            $this->flow->localInitialWindowSize(),
        );
        $stream->markHeadersReceived();
        $stream->head = $head;
        $stream->contentLength = $contentLength;
        $stream->requestTime = \microtime(true);
        $deadline = $this->bodyTimeout > 0.0
            ? (int) \hrtime(true) + (int) ($this->bodyTimeout * 1_000_000_000.0)
            : null;
        $bodyStream = new Http2BodyStream(
            $contentLength,
            function (int $bytes) use ($stream): void {
                $this->onBodyConsumed($stream, $bytes);
            },
            function () use ($stream): void {
                $this->onBodyWait($stream);
            },
            $deadline,
            function () use ($stream): void {
                $this->resetStream($stream, ErrorCode::CANCEL);
            },
        );
        $stream->bodyStream = $bodyStream;
        $this->streams->add($stream);

        if ($endStream) {
            $stream->markRemoteEnd();

            if ($contentLength !== null && $contentLength !== 0) {
                $bodyStream->fail(new HttpException(400, 'Content-Length mismatch'));
                $this->resetStream($stream, ErrorCode::PROTOCOL_ERROR);

                return;
            }

            $bodyStream->finish();
        } else {
            $this->startStreamDeadline($stream);
        }

        $this->startRequest($stream, $head);
    }

    private function startRejectingStream(int $streamId, int $status, bool $endStream, ?RequestHead $head = null): void
    {
        $stream = new Http2Stream(
            $streamId,
            $this->flow->peerInitialWindowSize(),
            $this->flow->localInitialWindowSize(),
        );
        $stream->markHeadersReceived();
        $stream->rejecting = true;

        if ($endStream) {
            $stream->markRemoteEnd();
        }

        $stream->head = $head;
        $stream->requestTime = \microtime(true);
        $this->streams->add($stream);
        $request = $this->fallbackRequest($head, $stream->requestTime);

        $this->spawn(function () use ($stream, $status, $request): void {
            $this->runInRequestScope(function () use ($stream, $status, $request): void {
                try {
                    if ($this->errorDispatch !== null) {
                        $response = ($this->errorDispatch)(new HttpException($status), $request);
                    } else {
                        $response = new Response($status, ['Content-Type' => 'text/plain'], ReasonPhrases::get($status));
                    }

                    $this->sender->sendResponse($stream, $response, 'GET', $request);
                } catch (Throwable $error) {
                    $this->logWarning(
                        'Failed to send HTTP/2 rejection response',
                        $error,
                        ['stream_id' => $stream->id, 'status' => $status],
                    );
                } finally {
                    $stream->responseDone = true;
                    $this->maybeCloseStream($stream);
                }
            });
        });
    }

    private function startRequest(Http2Stream $stream, RequestHead $head): void
    {
        $this->spawn(function () use ($stream, $head): void {
            $this->runInRequestScope(function () use ($stream, $head): void {
                $request = null;

                try {
                    $bodyStream = $stream->bodyStream;

                    if ($bodyStream === null) {
                        return;
                    }

                    try {
                        $request = Http2RequestBuilder::build(
                            $head,
                            $bodyStream,
                            $this->connection,
                            $stream->requestTime,
                            $this->remoteAddress,
                            $this->localAddress,
                            $this->options->maxBodyBytes,
                            $this->options->maxMultipartFieldBytes,
                        );
                    } catch (Throwable $error) {
                        $request = $this->fallbackRequest($head, $stream->requestTime);
                        $response = $this->resolveStreamError($error, $request);

                        if (!$stream->reset && !$this->closing) {
                            $this->sender->sendResponse($stream, $response, $head->method, $request);
                        }

                        return;
                    }

                    $response = ($this->dispatch)($request);

                    if ($stream->errorStatus !== null) {
                        $status = $stream->errorStatus;
                        $response = new Response(
                            $status,
                            ['Content-Type' => 'text/plain'],
                            ReasonPhrases::get($status),
                        );
                    }

                    try {
                        $this->pushManager->maybeStartPushes($stream, $request);
                    } catch (Throwable $error) {
                        $this->logWarning(
                            'HTTP/2 push initiation failed',
                            $error,
                            ['stream_id' => $stream->id],
                        );
                    }

                    $this->sender->sendResponse($stream, $response, $head->method, $request);
                } catch (HttpException $error) {
                    if (!$stream->reset && !$this->closing) {
                        try {
                            $fallback = $request ?? $this->fallbackRequest($head, $stream->requestTime);
                            $this->sender->sendResponse(
                                $stream,
                                $this->resolveStreamError($error, $fallback),
                                $head->method,
                                $fallback,
                            );
                        } catch (Throwable $sendError) {
                            $this->logWarning(
                                'Failed to send HTTP/2 error response',
                                $sendError,
                                ['stream_id' => $stream->id, 'status' => $error->getStatusCode()],
                            );
                        }
                    }
                } catch (Throwable $error) {
                    $this->logError(
                        'HTTP/2 request handler failed',
                        $error,
                        ['stream_id' => $stream->id, 'method' => $head->method],
                    );

                    if (!$stream->reset && !$this->closing) {
                        try {
                            $fallback = $request ?? $this->fallbackRequest($head, $stream->requestTime);
                            $response = $this->resolveStreamError($error, $fallback);
                            $this->sender->sendResponse($stream, $response, $head->method, $fallback);
                        } catch (Throwable $sendError) {
                            $this->logWarning(
                                'Failed to send HTTP/2 internal error response',
                                $sendError,
                                ['stream_id' => $stream->id, 'status' => 500],
                            );
                            $this->resetStream($stream, ErrorCode::INTERNAL_ERROR);
                        }
                    }
                } finally {
                    $stream->responseDone = true;
                    $stream->bodyStream?->close();
                    $this->maybeCloseStream($stream);
                }
            });
        });
    }

    private function startStreamDeadline(Http2Stream $stream): void
    {
        if ($this->bodyTimeout <= 0.0) {
            return;
        }

        $source = new CancellationSource();
        $stream->deadlineSource = $source;
        $token = $source->getToken();
        $timeout = $this->bodyTimeout;

        $this->spawn(function () use ($stream, $token, $timeout): void {
            try {
                delay($timeout, $token);
            } catch (OperationCancelledException) {
                return;
            }

            if (
                $stream->reset
                || $stream->endStreamReceived
                || $this->closing
                || $this->streams->get($stream->id) !== $stream
            ) {
                return;
            }

            $stream->deadlineSource = null;
            $stream->bodyStream?->fail(new HttpException(408, 'Request body timeout'));
            $this->resetStream($stream, ErrorCode::CANCEL);
        });
    }

    private function fallbackRequest(?RequestHead $head, float $requestTime): ServerRequestInterface
    {
        if ($head !== null) {
            try {
                return Http2RequestBuilder::skeleton(
                    $head,
                    $this->connection,
                    $requestTime,
                    $this->remoteAddress,
                    $this->localAddress,
                );
            } catch (Throwable $error) {
                \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
            }
        }

        $scheme = $this->connection->isTls() ? 'https' : 'http';
        $localAddress = $this->connection->getLocalAddress();

        try {
            $uri = $localAddress !== ''
                ? Uri::fromTrustedHttpRequest($localAddress, '/', '', $scheme)
                : new Uri($scheme . '://localhost/');
        } catch (Throwable) {
            $uri = new Uri($scheme . '://localhost/');
        }

        [$localHost, $localPort] = $this->localAddress;

        return new ServerRequest(
            'GET',
            $uri,
            [],
            new Stream(''),
            '2.0',
            [
                'REMOTE_ADDR' => $this->remoteAddress[0],
                'REMOTE_PORT' => $this->remoteAddress[1],
                'REQUEST_URI' => '/',
                'REQUEST_TIME_FLOAT' => $requestTime,
                'REQUEST_METHOD' => 'GET',
                'SERVER_PROTOCOL' => 'HTTP/2.0',
                'SERVER_ADDR' => $localHost,
                'SERVER_PORT' => $localPort,
            ],
        );
    }

    private function resolveStreamError(Throwable $error, ServerRequestInterface $request): ResponseInterface
    {
        if ($this->errorDispatch !== null) {
            try {
                return ($this->errorDispatch)($error, $request);
            } catch (Throwable $dispatchError) {
                $this->logWarning(
                    'HTTP/2 error dispatch failed',
                    $dispatchError,
                    ['request_path' => $request->getUri()->getPath()],
                );
            }
        }

        $status = $error instanceof HttpException
            ? $error->getStatusCode()
            : ($error instanceof HeaderException ? 400 : 500);
        $reason = ReasonPhrases::get($status);

        return new Response(
            $status,
            ['Content-Type' => 'text/plain'],
            $reason !== '' ? $reason : 'Internal Server Error',
        );
    }

    private function handleData(int $streamId, int $flags, string $payload): void
    {
        if ($streamId === 0) {
            throw new Http2ConnectionError(ErrorCode::PROTOCOL_ERROR, 'DATA frame must not be on stream 0');
        }

        $stream = $this->streams->get($streamId);

        if ($stream === null) {
            if ($this->streams->isIdleStream($streamId)) {
                throw new Http2ConnectionError(ErrorCode::PROTOCOL_ERROR, 'DATA frame on idle stream');
            }

            $this->writer->sendRstStream($streamId, ErrorCode::STREAM_CLOSED);

            return;
        }

        if ($stream->endStreamReceived) {
            $this->resetStream($stream, ErrorCode::STREAM_CLOSED);

            return;
        }

        try {
            $data = FrameValidator::extractDataPayload($flags, $payload);
        } catch (ConnectionError $error) {
            throw new Http2ConnectionError($error->errorCode, $error->getMessage());
        }

        $endStream = ($flags & Flags::END_STREAM) !== 0;
        $flowLength = \strlen($payload);

        try {
            $this->flow->receiveConnection($flowLength);
        } catch (ConnectionError $error) {
            throw new Http2ConnectionError($error->errorCode, $error->getMessage());
        }

        if (!$this->flow->receiveStream($stream, $flowLength)) {
            $this->creditConnection($flowLength, true);
            $this->resetStream($stream, ErrorCode::FLOW_CONTROL_ERROR);

            return;
        }

        $dataLength = \strlen($data);
        $nonData = $flowLength - $dataLength;

        if ($nonData > 0) {
            $this->creditConnection($nonData);
            $this->creditStream($stream, $nonData);
        }

        if ($dataLength > 0) {
            $discarded = false;

            if (!$stream->rejecting && $stream->errorStatus === null) {
                $newLength = $stream->receivedBodyBytes + $dataLength;

                if ($stream->contentLength !== null && $newLength > $stream->contentLength) {
                    $this->creditConnection($dataLength);
                    $stream->bodyStream?->fail(new HttpException(400, 'Content-Length mismatch'));
                    $this->resetStream($stream, ErrorCode::PROTOCOL_ERROR);

                    return;
                }

                if ($newLength > $this->options->maxBodyBytes) {
                    $stream->errorStatus = 413;
                    $stream->rejecting = true;
                    $stream->bodyStream?->fail(new HttpException(413));
                    $discarded = true;
                } else {
                    $stream->receivedBodyBytes = $newLength;

                    if ($stream->responseDone || $stream->bodyStream === null) {
                        $discarded = true;
                    } else {
                        $this->connectionUnreadBytes += $dataLength;
                        $stream->bodyStream->push($data);
                    }
                }
            } else {
                $discarded = true;
            }

            if ($discarded) {
                $this->creditConnection($dataLength);
                $this->creditStream($stream, $dataLength);
            }
        }

        if ($endStream) {
            $stream->markRemoteEnd();
            $stream->cancelDeadline();
            $this->flow->discardStreamCredit($stream);

            if (
                $stream->errorStatus === null
                && !$stream->rejecting
                && $stream->contentLength !== null
                && $stream->contentLength !== $stream->receivedBodyBytes
            ) {
                $stream->bodyStream?->fail(new HttpException(400, 'Content-Length mismatch'));
                $this->resetStream($stream, ErrorCode::PROTOCOL_ERROR);

                return;
            }

            $stream->bodyStream?->finish();
            $this->maybeCloseStream($stream);
        }
    }

    private function onBodyConsumed(Http2Stream $stream, int $bytes): void
    {
        if ($bytes <= 0) {
            return;
        }

        $this->connectionUnreadBytes = \max(0, $this->connectionUnreadBytes - $bytes);
        $drained = ($stream->bodyStream?->getUnreadBytes() ?? 0) === 0;
        $this->creditConnection($bytes, $drained);
        $this->creditStream($stream, $bytes, $drained);
    }

    private function onBodyWait(Http2Stream $stream): void
    {
        try {
            $this->flushStreamCredit($stream, true);
            $this->flushConnectionCredit(true);
        } catch (Throwable $error) {
            $this->logWarning(
                'Failed to flush HTTP/2 flow-control credit',
                $error,
                ['stream_id' => $stream->id],
            );
        }
    }

    private function creditConnection(int $bytes, bool $force = false): void
    {
        if ($bytes <= 0 || $this->closing) {
            return;
        }

        try {
            $increment = $this->flow->creditConnection(
                $bytes,
                $force,
                $this->connectionUnreadBytes >= self::CONNECTION_UNREAD_HIGH_WATERMARK,
            );
        } catch (ConnectionError $error) {
            throw new Http2ConnectionError($error->errorCode, $error->getMessage());
        }

        if ($increment !== null) {
            $this->writeWindowUpdate(0, $increment);
        }
    }

    private function flushConnectionCredit(bool $force): void
    {
        if ($this->closing || $this->connection->isClosed()) {
            return;
        }

        try {
            $increment = $this->flow->flushConnectionReceiveCredit(
                $force,
                $this->connectionUnreadBytes >= self::CONNECTION_UNREAD_HIGH_WATERMARK,
            );
        } catch (ConnectionError $error) {
            throw new Http2ConnectionError($error->errorCode, $error->getMessage());
        }

        if ($increment !== null) {
            $this->writeWindowUpdate(0, $increment);
        }
    }

    private function creditStream(Http2Stream $stream, int $bytes, bool $force = false): void
    {
        if ($bytes <= 0 || $this->closing || $stream->reset || $stream->endStreamReceived) {
            return;
        }

        if ($this->streams->get($stream->id) !== $stream) {
            return;
        }

        $initialWindow = \max(1, $this->flow->localInitialWindowSize());
        $unread = $stream->bodyStream?->getUnreadBytes() ?? 0;

        try {
            $increment = $this->flow->creditStream($stream, $bytes, $force, $unread >= $initialWindow);
        } catch (ConnectionError $error) {
            $this->resetStream($stream, $error->errorCode);

            return;
        }

        if ($increment !== null) {
            $this->writeWindowUpdate($stream->id, $increment);
        }
    }

    private function flushStreamCredit(Http2Stream $stream, bool $force): void
    {
        if ($this->closing || $this->connection->isClosed()) {
            return;
        }

        if ($stream->reset || $stream->endStreamReceived || $this->streams->get($stream->id) !== $stream) {
            $this->flow->discardStreamCredit($stream);

            return;
        }

        $initialWindow = \max(1, $this->flow->localInitialWindowSize());
        $unread = $stream->bodyStream?->getUnreadBytes() ?? 0;

        try {
            $increment = $this->flow->flushStreamReceiveCredit($stream, $force, $unread >= $initialWindow);
        } catch (ConnectionError $error) {
            $this->resetStream($stream, $error->errorCode);

            return;
        }

        if ($increment !== null) {
            $this->writeWindowUpdate($stream->id, $increment);
        }
    }

    private function writeWindowUpdate(int $streamId, int $increment): void
    {
        try {
            $this->writer->writeWindowUpdate($streamId, $increment);
        } catch (Throwable $error) {
            $this->logWarning(
                'Failed to write HTTP/2 WINDOW_UPDATE frame',
                $error,
                ['stream_id' => $streamId, 'increment' => $increment],
            );
        }
    }

    private function handlePriority(int $streamId, string $payload): void
    {
        FrameValidator::requireNonZeroStreamId($streamId, 'PRIORITY');
        FrameValidator::requirePayloadSize($payload, 5, 'PRIORITY');
    }

    private function handleRstStream(int $streamId, string $payload): void
    {
        try {
            FrameValidator::decodeRstStream(
                new Frame(FrameType::RST_STREAM->value, 0, $streamId, $payload),
            );
        } catch (ConnectionError $error) {
            throw new Http2ConnectionError($error->errorCode, $error->getMessage());
        }

        $stream = $this->streams->get($streamId);

        if ($stream === null) {
            if ($this->streams->isIdleStream($streamId)) {
                throw new Http2ConnectionError(ErrorCode::PROTOCOL_ERROR, 'RST_STREAM on idle stream');
            }

            return;
        }

        $this->resetStream($stream, null, false);
    }

    private function handleSettings(int $streamId, int $flags, string $payload): void
    {
        try {
            $update = $this->settingsState->applyPeerFrame(
                new Frame(FrameType::SETTINGS->value, $flags, $streamId, $payload),
            );
        } catch (ConnectionError $error) {
            throw new Http2ConnectionError($error->errorCode, $error->getMessage());
        }

        if ($update->acknowledged) {
            return;
        }

        $this->applySettingsUpdate($update);
        $this->writer->writeFrame(Frame::settings('', true));
    }

    private function handlePing(int $streamId, int $flags, string $payload): void
    {
        try {
            $ping = FrameValidator::decodePing(
                new Frame(FrameType::PING->value, $flags, $streamId, $payload),
            );
        } catch (ConnectionError $error) {
            throw new Http2ConnectionError($error->errorCode, $error->getMessage());
        }

        if ($ping['ack']) {
            return;
        }

        $this->writer->writeFrame(Ping::encode($ping['opaqueData'], true));
    }

    private function handleGoAway(int $streamId, string $payload): void
    {
        try {
            FrameValidator::decodeGoAway(new Frame(FrameType::GOAWAY->value, 0, $streamId, $payload));
        } catch (ConnectionError $error) {
            throw new Http2ConnectionError($error->errorCode, $error->getMessage());
        }

        $this->goAwayReceived = true;
        $this->maybeCloseAfterGoAway();
    }

    private function handleWindowUpdate(int $streamId, string $payload): void
    {
        try {
            $increment = FrameValidator::decodeWindowUpdateIncrement($streamId, $payload);
        } catch (ConnectionError $error) {
            if ($streamId === 0) {
                throw new Http2ConnectionError($error->errorCode, $error->getMessage());
            }

            $stream = $this->streams->get($streamId);

            if ($stream !== null) {
                $this->resetStream($stream, $error->errorCode);
            } else {
                $this->writer->sendRstStream($streamId, $error->errorCode);
            }

            return;
        }

        if ($streamId === 0) {
            if (!$this->flow->tryAddConnectionSendWindow($increment)) {
                throw new Http2ConnectionError(ErrorCode::FLOW_CONTROL_ERROR, 'Connection send window overflow');
            }

            foreach ($this->streams->all() as $stream) {
                $this->sender->wakeStream($stream);
            }

            return;
        }

        $stream = $this->streams->get($streamId);

        if ($stream === null) {
            if ($this->streams->isIdleStream($streamId)) {
                throw new Http2ConnectionError(ErrorCode::PROTOCOL_ERROR, 'WINDOW_UPDATE on idle stream');
            }

            return;
        }

        if (!$this->flow->tryAddStreamSendWindow($stream, $increment)) {
            $this->resetStream($stream, ErrorCode::FLOW_CONTROL_ERROR);

            return;
        }

        $this->sender->wakeStream($stream);
    }

    private function applySettingsPayload(string $payload): void
    {
        try {
            $update = $this->settingsState->applyPeerPayload($payload);
        } catch (ConnectionError $error) {
            throw new Http2ConnectionError($error->errorCode, $error->getMessage());
        }

        $this->applySettingsUpdate($update);
    }

    private function applySettingsUpdate(SettingsUpdate $update): void
    {
        foreach ($update->entries as $id => $value) {
            switch ($id) {
                case Settings::HEADER_TABLE_SIZE:
                    $this->encoder->setMaxTableSize(\min($value, 4096));
                    break;
                case Settings::INITIAL_WINDOW_SIZE:
                    try {
                        $this->flow->applyPeerInitialWindowSize($update->next->initialWindowSize, $this->streams->all());
                    } catch (ConnectionError $error) {
                        throw new Http2ConnectionError($error->errorCode, $error->getMessage());
                    }

                    foreach ($this->streams->all() as $stream) {
                        if ($stream->sendWindow > 0) {
                            $this->sender->wakeStream($stream);
                        }
                    }
                    break;
                case Settings::MAX_FRAME_SIZE:
                    $this->writer->setPeerMaxFrameSize($value);
                    break;
                case Settings::ENABLE_PUSH:
                    $this->pushManager->setPeerEnablePush($value === 1);
                    break;
                default:
                    break;
            }
        }
    }

    private function runPushedRequest(Http2Stream $stream, RequestHead $head): void
    {
        $this->runInRequestScope(function () use ($stream, $head): void {
            try {
                if (!$this->isStreamWritable($stream)) {
                    return;
                }

                $request = Http2RequestBuilder::build(
                    $head,
                    new Stream(''),
                    $this->connection,
                    $stream->requestTime,
                    $this->remoteAddress,
                    $this->localAddress,
                    $this->options->maxBodyBytes,
                );

                $response = ($this->dispatch)($request);
                $this->sender->sendResponse($stream, $response, $head->method, $request);
            } catch (HttpException $error) {
                if (!$stream->reset && !$this->closing) {
                    try {
                        $status = $error->getStatusCode();
                        $this->sender->sendResponse(
                            $stream,
                            new Response($status, ['Content-Type' => 'text/plain'], ReasonPhrases::get($status)),
                            $head->method,
                        );
                    } catch (Throwable $sendError) {
                        $this->logWarning(
                            'Failed to send pushed HTTP/2 error response',
                            $sendError,
                            ['stream_id' => $stream->id, 'status' => $error->getStatusCode()],
                        );
                    }
                }
            } catch (Throwable $error) {
                $this->logError(
                    'Pushed HTTP/2 request handler failed',
                    $error,
                    ['stream_id' => $stream->id, 'method' => $head->method],
                );

                if (!$stream->reset && !$this->closing) {
                    try {
                        $this->sender->sendResponse(
                            $stream,
                            new Response(500, ['Content-Type' => 'text/plain'], ReasonPhrases::get(500)),
                            $head->method,
                        );
                    } catch (Throwable $sendError) {
                        $this->logWarning(
                            'Failed to send pushed HTTP/2 error response',
                            $sendError,
                            ['stream_id' => $stream->id, 'status' => 500],
                        );
                    }
                }
            } finally {
                $stream->responseDone = true;
                $this->maybeCloseStream($stream);
            }
        });
    }

    private function isStreamWritable(Http2Stream $stream): bool
    {
        return !$stream->reset
            && !$this->closing
            && !$this->connection->isClosed()
            && $this->streams->get($stream->id) === $stream;
    }

    private function resetStream(Http2Stream $stream, ?ErrorCode $code, bool $sendFrame = true): void
    {
        if ($stream->reset) {
            return;
        }

        $stream->markReset();
        $stream->cancelDeadline();
        $this->flow->discardStreamCredit($stream);
        $this->streams->remove($stream);
        $stream->bodyStream?->fail(new RuntimeException('HTTP/2 stream reset'));
        $this->sender->wakeStream($stream);

        if ($sendFrame && $code !== null) {
            $this->writer->sendRstStream($stream->id, $code);
        }

        $this->maybeCloseAfterGoAway();
    }

    private function maybeCloseStream(Http2Stream $stream): void
    {
        $stream->cancelDeadline();

        if ($stream->reset) {
            $this->maybeCloseAfterGoAway();

            return;
        }

        if ($stream->responseDone) {
            $stream->markLocalEnd();

            if ($stream->endStreamReceived) {
                $this->streams->remove($stream);
            } else {
                $this->resetStream($stream, ErrorCode::NO_ERROR);

                return;
            }
        }

        $this->maybeCloseAfterGoAway();
    }

    private function maybeCloseAfterGoAway(): void
    {
        if (!$this->goAwayReceived || !$this->streams->isEmpty() || $this->closing) {
            return;
        }

        $this->closing = true;

        if (!$this->connection->isClosed()) {
            $this->connection->close();
        }
    }

    private function sendGoAway(ErrorCode $code, string $debug = ''): void
    {
        if ($this->goAwaySent) {
            return;
        }

        $this->goAwaySent = true;
        $this->closing = true;

        if ($this->connection->isClosed()) {
            return;
        }

        try {
            $debugData = \substr($debug, 0, 256);
            $this->writer->writeFrame(GoAway::encode($this->streams->getLastClientStreamId(), $code, $debugData));
        } catch (Throwable $error) {
            $this->logWarning(
                'Failed to send HTTP/2 GOAWAY frame',
                $error,
                ['error_code' => $code->name],
            );
        }
    }

    private function failOpenStreams(): void
    {
        $error = new ConnectionClosedException('Connection is closed');

        foreach ($this->streams->all() as $stream) {
            $stream->cancelDeadline();
            $stream->bodyStream?->fail($error);
            $this->sender->wakeStream($stream);
        }
    }

    private function runInRequestScope(callable $callback): mixed
    {
        $scope = $this->requestScope;

        if ($scope === null) {
            return $callback();
        }

        return $scope->run($callback);
    }

    private function spawn(callable $callback): void
    {
        $id = ++$this->nextTaskId;

        $future = async(function () use ($callback, $id): void {
            try {
                $callback();
            } catch (Throwable $error) {
                $this->logError(
                    'Detached HTTP/2 task failed',
                    $error,
                    ['task_id' => $id],
                );
            } finally {
                unset($this->tasks[$id]);
            }
        });

        $this->tasks[$id] = $future;
    }

    private function awaitTasks(): void
    {
        while ($this->tasks !== []) {
            $tasks = $this->tasks;

            foreach ($tasks as $task) {
                try {
                    await($task);
                } catch (Throwable $error) {
                    $this->logWarning('HTTP/2 task failed during connection shutdown', $error);
                }
            }
        }
    }

    /**
     * @param array<string, int|string> $context
     */
    private function logWarning(string $message, Throwable $error, array $context = []): void
    {
        $this->logger?->warning($message, ['exception' => $error] + $context);
    }

    /**
     * @param array<string, int|string> $context
     */
    private function logError(string $message, Throwable $error, array $context = []): void
    {
        $this->logger?->error($message, ['exception' => $error] + $context);
    }

    private static function quietBool(callable $operation): bool
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            return (bool) $operation();
        } finally {
            restore_error_handler();
        }
    }
}
