<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\PushRequest;
use Renesans\Http2\Hpack\HpackEncoder;
use Renesans\Http2\Server\RequestHead;
use Throwable;

final class Http2PushManager
{
    private const array FORBIDDEN_PUSH_HEADERS = [
        'connection' => true,
        'keep-alive' => true,
        'proxy-connection' => true,
        'transfer-encoding' => true,
        'upgrade' => true,
    ];

    private bool $peerEnablePush = true;

    /**
     * @param (callable(ServerRequestInterface): iterable<mixed>)|null $pushHandler
     * @param callable(Http2Stream): bool $isWritable
     * @param callable(): bool $acceptsPushes
     * @param callable(callable(): void): void $spawn
     * @param callable(Http2Stream, RequestHead): void $runPushedRequest
     * @param callable(): int $peerInitialWindowSize
     */
    public function __construct(
        private readonly HttpServerOptions $options,
        private readonly Http2StreamRegistry $streams,
        private readonly Http2FrameWriter $writer,
        private readonly HpackEncoder $encoder,
        private readonly mixed $pushHandler,
        private readonly mixed $isWritable,
        private readonly mixed $acceptsPushes,
        private readonly mixed $spawn,
        private readonly mixed $runPushedRequest,
        private readonly mixed $peerInitialWindowSize,
    ) {
    }

    public function setPeerEnablePush(bool $enable): void
    {
        $this->peerEnablePush = $enable;
    }

    public function maybeStartPushes(Http2Stream $parent, ServerRequestInterface $request): void
    {
        if (
            $this->pushHandler === null
            || !$this->peerEnablePush
            || !$this->streamWritable($parent)
            || $parent->errorStatus !== null
            || !$this->connectionAcceptsPushes()
        ) {
            return;
        }

        $uri = $request->getUri();
        $scheme = \strtolower($uri->getScheme());
        $authority = $uri->getAuthority();

        if ($authority === '') {
            $authority = $request->getHeaderLine('Host');
        }

        if (($scheme !== 'http' && $scheme !== 'https') || $authority === '') {
            return;
        }

        foreach ($this->resolvePushes($request) as $push) {
            if (!$this->canInitiatePush($parent)) {
                return;
            }

            $this->initiatePush($parent, $push, $scheme, $authority);
        }
    }

    /**
     * @return list<PushRequest>
     */
    private function resolvePushes(ServerRequestInterface $request): array
    {
        $handler = $this->pushHandler;

        if ($handler === null) {
            return [];
        }

        try {
            /** @var callable(ServerRequestInterface): mixed $handler */
            $result = $handler($request);

            if (!\is_iterable($result)) {
                return [];
            }

            $pushes = [];

            foreach ($result as $push) {
                if (!$push instanceof PushRequest) {
                    return [];
                }

                $pushes[] = $push;
            }

            return $pushes;
        } catch (Throwable) {
            return [];
        }
    }

    private function canInitiatePush(Http2Stream $parent): bool
    {
        if (
            !$this->peerEnablePush
            || !$this->connectionAcceptsPushes()
            || !$this->streamWritable($parent)
        ) {
            return false;
        }

        if ($this->streams->count() >= $this->options->http2MaxConcurrentStreams) {
            return false;
        }

        return $this->streams->nextServerStreamId() !== null;
    }

    private function initiatePush(Http2Stream $parent, PushRequest $push, string $scheme, string $authority): void
    {
        $promisedId = $this->streams->nextServerStreamId();

        if ($promisedId === null) {
            return;
        }

        $headers = $this->filterPushHeaders($push->headers);
        $pairs = [
            [':method', $push->method],
            [':scheme', $scheme],
            [':authority', $authority],
            [':path', $push->path],
        ];

        foreach ($headers as [$name, $value]) {
            $pairs[] = [$name, $value];
        }

        $stream = new Http2Stream(
            $promisedId,
            ($this->peerInitialWindowSize)(),
            $this->options->http2InitialWindowSize,
            true,
        );
        $stream->markHeadersReceived();
        $stream->markRemoteEnd();
        $stream->pushed = true;
        $stream->requestTime = \microtime(true);
        $this->streams->add($stream);
        $this->streams->setLastServerStreamId($promisedId);

        try {
            $sent = $this->sendPushPromise($parent, $promisedId, $pairs);
        } catch (Throwable) {
            $this->streams->removeId($promisedId);

            return;
        }

        if (!$sent) {
            $this->streams->removeId($promisedId);

            return;
        }

        $head = new RequestHead($push->method, $scheme, $authority, $push->path, $headers);
        ($this->spawn)(function () use ($stream, $head): void {
            ($this->runPushedRequest)($stream, $head);
        });
    }

    /**
     * @param array<string, list<string>> $headers
     * @return list<array{0: string, 1: string}>
     */
    private function filterPushHeaders(array $headers): array
    {
        $filtered = [];

        foreach ($headers as $name => $values) {
            $lower = \strtolower($name);

            if (
                $lower === 'host'
                || \str_starts_with($lower, ':')
                || isset(self::FORBIDDEN_PUSH_HEADERS[$lower])
            ) {
                continue;
            }

            foreach ($values as $value) {
                if ($lower === 'te' && \strtolower(\trim($value)) !== 'trailers') {
                    continue;
                }

                $filtered[] = [$lower, $value];
            }
        }

        return $filtered;
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     */
    private function sendPushPromise(Http2Stream $parent, int $promisedId, array $pairs): bool
    {
        $this->writer->lockHeaders();

        try {
            if (!$this->streamWritable($parent)) {
                return false;
            }

            $block = $this->encoder->encode($pairs);
            $this->writer->writePushPromiseLocked($parent->id, $promisedId, $block);

            return true;
        } finally {
            $this->writer->unlockHeaders();
        }
    }

    private function streamWritable(Http2Stream $stream): bool
    {
        return ($this->isWritable)($stream);
    }

    private function connectionAcceptsPushes(): bool
    {
        return ($this->acceptsPushes)();
    }
}
