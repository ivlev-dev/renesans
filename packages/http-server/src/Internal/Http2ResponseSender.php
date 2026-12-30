<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Renesans\Coroutine\Deferred;
use Renesans\Http\Compression\ResponseCompressor;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\ReasonPhrases;
use Renesans\Http\Message\Response;
use Renesans\Http2\Connection\FlowControl;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Flags;
use Renesans\Http2\Hpack\HpackEncoder;
use Throwable;

use function Renesans\Coroutine\await;

final class Http2ResponseSender
{
    private const int BODY_CHUNK_SIZE = 65536;

    private const array FORBIDDEN_RESPONSE_HEADERS = [
        'connection' => true,
        'keep-alive' => true,
        'proxy-connection' => true,
        'transfer-encoding' => true,
        'upgrade' => true,
    ];

    private static int $dateSecond = -1;

    private static string $dateHeader = '';

    /**
     * @param callable(Http2Stream): bool $isWritable
     * @param callable(Http2Stream, ErrorCode): void $resetStream
     */
    public function __construct(
        private readonly HttpServerOptions $options,
        private readonly Http2FrameWriter $writer,
        private readonly HpackEncoder $encoder,
        private readonly FlowControl $flow,
        private readonly mixed $isWritable,
        private readonly mixed $resetStream,
    ) {
    }

    public function addConnectionWindow(int $increment): bool
    {
        return $this->flow->tryAddConnectionSendWindow($increment);
    }

    public function addStreamWindow(Http2Stream $stream, int $increment): bool
    {
        return $this->flow->tryAddStreamSendWindow($stream, $increment);
    }

    public function wakeStream(Http2Stream $stream): void
    {
        $waiter = $stream->windowWaiter;

        if ($waiter !== null && !$waiter->isSettled()) {
            $stream->windowWaiter = null;
            $waiter->resolve(null);
        }
    }

    public function sendResponse(
        Http2Stream $stream,
        ResponseInterface $response,
        string $method,
        ?ServerRequestInterface $request = null,
    ): void {
        if (!$this->streamWritable($stream)) {
            return;
        }

        if ($request !== null && $this->options->compression->enabled) {
            $response = ResponseCompressor::transform($response, $request, $method, $this->options->compression);
        }

        $status = $response->getStatusCode();
        $statusAllowsBody = $status >= 200 && $status !== 204 && $status !== 205 && $status !== 304;
        $headerMap = ResponseHeaders::headerMap($response);
        $prepared = $this->prepareBody($stream, $response, $method, $statusAllowsBody);

        if ($prepared === null) {
            return;
        }

        $body = $prepared['body'];
        $size = $prepared['size'];
        $sendBody = $prepared['sendBody'];
        $prefetched = $prepared['prefetched'];
        $hasPrefetched = $prepared['hasPrefetched'];
        $sent = 0;
        $finished = false;
        $this->writer->lockHeaders();

        try {
            if (!$this->streamWritable($stream)) {
                return;
            }

            $block = $this->buildHeaderBlock($headerMap, $status, $statusAllowsBody, $method, $size);
            $this->writer->writeHeadersLocked(
                $stream->id,
                $block,
                $sendBody ? 0 : Flags::END_STREAM,
            );

            if ($hasPrefetched && $prefetched !== '') {
                [$sent, $hasPrefetched, $finished] = $this->writePrefetchedLocked($stream, $prefetched, $size);
            }
        } finally {
            $this->writer->unlockHeaders();
        }

        if ($finished || !$sendBody) {
            return;
        }

        $this->sendBody($stream, $body, $prefetched, $hasPrefetched, $size, $sent);
    }

    /**
     * @return array{body: StreamInterface, size: ?int, sendBody: bool, prefetched: string, hasPrefetched: bool}|null
     */
    private function prepareBody(
        Http2Stream $stream,
        ResponseInterface $response,
        string $method,
        bool $statusAllowsBody,
    ): ?array {
        $body = $response->getBody();
        $size = $body->getSize();
        $isHead = \strcasecmp($method, 'HEAD') === 0;
        $sendBody = $statusAllowsBody && !$isHead;

        if ($sendBody && $size === 0) {
            $sendBody = false;
        }

        if ($sendBody && $body->isSeekable()) {
            try {
                $body->rewind();
            } catch (Throwable) {
                ($this->resetStream)($stream, ErrorCode::INTERNAL_ERROR);

                return null;
            }
        }

        $prefetched = '';
        $hasPrefetched = false;

        if ($sendBody && $size !== null && $size > 0 && $size <= self::BODY_CHUNK_SIZE && $body->isSeekable()) {
            try {
                $prefetched = $body->read(self::BODY_CHUNK_SIZE);
                $hasPrefetched = true;
            } catch (Throwable) {
                $hasPrefetched = false;
            }
        }

        return [
            'body' => $body,
            'size' => $size,
            'sendBody' => $sendBody,
            'prefetched' => $prefetched,
            'hasPrefetched' => $hasPrefetched,
        ];
    }

    /**
     * @param array<string, array{name: string, values: list<string>}> $headerMap
     */
    private function buildHeaderBlock(
        array $headerMap,
        int $status,
        bool $statusAllowsBody,
        string $method,
        ?int $size,
    ): string {
        $block = $this->encoder->beginBlock();
        $block .= $this->encoder->encodeHeader(':status', (string) $status);
        $hasDate = false;
        $contentLengthHeader = $headerMap['content-length'] ?? null;
        $declaredContentLength = null;

        if ($contentLengthHeader !== null && \count($contentLengthHeader['values']) === 1) {
            $token = \trim((string) $contentLengthHeader['values'][0]);

            if ($token !== '' && \ctype_digit($token)) {
                $declaredContentLength = (int) $token;
            }
        }

        $contentLengthValue = null;
        $isHead = \strtoupper($method) === 'HEAD';

        if ($statusAllowsBody) {
            if ($isHead) {
                if ($declaredContentLength !== null) {
                    $contentLengthValue = (string) $declaredContentLength;
                } elseif ($contentLengthHeader === null && $size !== null) {
                    $contentLengthValue = (string) $size;
                }
            } elseif ($size !== null && ($contentLengthHeader === null || $declaredContentLength === $size)) {
                $contentLengthValue = (string) $size;
            }
        }

        foreach ($headerMap as $lower => $header) {
            if (isset(self::FORBIDDEN_RESPONSE_HEADERS[$lower])) {
                continue;
            }

            if ($lower === 'content-length') {
                continue;
            }

            if ($lower === 'date') {
                $hasDate = true;
            }

            foreach ($header['values'] as $value) {
                $block .= $this->encoder->encodeHeader($lower, $value);
            }
        }

        if ($contentLengthValue !== null) {
            $block .= $this->encoder->encodeHeader('content-length', $contentLengthValue);
        }

        if ($this->options->includeDateHeader && !$hasDate) {
            $now = \time();

            if ($now !== self::$dateSecond) {
                self::$dateSecond = $now;
                self::$dateHeader = \gmdate('D, d M Y H:i:s', $now) . ' GMT';
            }

            $block .= $this->encoder->encodeHeader('date', self::$dateHeader);
        }

        return $block;
    }

    /**
     * @return array{0: int, 1: bool, 2: bool}
     */
    private function writePrefetchedLocked(Http2Stream $stream, string $prefetched, ?int $size): array
    {
        $chunkLength = \strlen($prefetched);

        if (
            $chunkLength > $this->writer->getPeerMaxFrameSize()
            || $chunkLength > $this->flow->connectionSendWindow()
            || $chunkLength > $stream->sendWindow
        ) {
            return [0, true, false];
        }

        $isLast = $chunkLength >= (int) $size;
        $this->flow->consumeSend($stream, $chunkLength);
        $this->writer->writeDataFrameLocked(
            $stream->id,
            $isLast ? Flags::END_STREAM : 0,
            $prefetched,
        );

        return [$chunkLength, false, $isLast];
    }

    private function sendBody(
        Http2Stream $stream,
        StreamInterface $body,
        string $prefetched,
        bool $hasPrefetched,
        ?int $size,
        int $sent,
    ): void {
        try {
            while (true) {
                if (!$this->streamWritable($stream)) {
                    return;
                }

                if ($hasPrefetched) {
                    $chunk = $prefetched;
                    $hasPrefetched = false;
                } else {
                    $chunk = $body->read(self::BODY_CHUNK_SIZE);
                }

                if ($chunk === '') {
                    $this->sendDataPayload($stream, '', true);

                    return;
                }

                $sent += \strlen($chunk);
                $isLast = $size !== null && $sent >= $size;

                if (!$this->sendDataPayload($stream, $chunk, $isLast)) {
                    return;
                }

                if ($isLast) {
                    return;
                }
            }
        } catch (Throwable) {
            ($this->resetStream)($stream, ErrorCode::INTERNAL_ERROR);
        }
    }

    private function sendDataPayload(Http2Stream $stream, string $data, bool $last): bool
    {
        $offset = 0;
        $length = \strlen($data);

        while ($offset < $length) {
            if (!$this->streamWritable($stream)) {
                return false;
            }

            if ($this->flow->connectionSendWindow() <= 0 || $stream->sendWindow <= 0) {
                $this->waitForSendWindow($stream);

                if (!$this->streamWritable($stream)) {
                    return false;
                }
            }

            if ($this->flow->connectionSendWindow() <= 0 || $stream->sendWindow <= 0) {
                continue;
            }

            $this->writer->lockHeaders();

            try {
                while ($offset < $length) {
                    if (!$this->streamWritable($stream)) {
                        return false;
                    }

                    $window = \min($this->flow->connectionSendWindow(), $stream->sendWindow);

                    if ($window <= 0) {
                        break;
                    }

                    $remaining = $length - $offset;
                    $size = \min($remaining, $this->writer->getPeerMaxFrameSize(), $window);
                    $chunk = ($offset === 0 && $size === $length) ? $data : \substr($data, $offset, $size);
                    $offset += $size;
                    $this->flow->consumeSend($stream, $size);
                    $flags = ($last && $offset >= $length) ? Flags::END_STREAM : 0;
                    $this->writer->writeDataFrameLocked($stream->id, $flags, $chunk);
                }
            } finally {
                $this->writer->unlockHeaders();
            }
        }

        if ($length === 0 && $last) {
            $this->writer->writeDataFrame($stream->id, Flags::END_STREAM, '');
        }

        return true;
    }

    private function waitForSendWindow(Http2Stream $stream): void
    {
        while (
            $this->streamWritable($stream)
            && ($this->flow->connectionSendWindow() <= 0 || $stream->sendWindow <= 0)
        ) {
            $deferred = new Deferred();
            $stream->windowWaiter = $deferred;

            try {
                await($deferred->getFuture());
            } finally {
                if ($stream->windowWaiter === $deferred) {
                    $stream->windowWaiter = null;
                }
            }
        }
    }

    /**
     * @phpstan-impure
     */
    private function streamWritable(Http2Stream $stream): bool
    {
        return ($this->isWritable)($stream);
    }
}
