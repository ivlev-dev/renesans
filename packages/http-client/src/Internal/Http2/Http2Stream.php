<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal\Http2;

use Psr\Http\Message\RequestInterface;
use Renesans\Coroutine\Deferred;
use Renesans\Http2\Connection\Stream;

final class Http2Stream extends Stream
{
    public bool $isPush = false;

    public bool $dataCreditedOnReceive = false;

    public ?RequestInterface $pushRequest = null;

    public bool $headersResolved = false;

    public int $status = 0;

    /** @var array<string, list<string>> */
    public array $headers = [];

    public ?int $expectedContentLength = null;

    public bool $noBody = false;

    public int $bodyReceived = 0;

    public ?\Throwable $error = null;

    public string $bodyBuffer = '';

    public int $bodyOffset = 0;

    /** @var Deferred<mixed>|null */
    public ?Deferred $bodyWaiter = null;

    /** @var Deferred<mixed>|null */
    public ?Deferred $windowWaiter = null;

    public bool $creditOnRead = true;

    /**
     * @param Deferred<mixed> $headersDeferred
     */
    public function __construct(
        int $id,
        public readonly string $method,
        public readonly Deferred $headersDeferred,
        bool $localInitiated = true,
        int $sendWindow = 65535,
        int $receiveWindow = 65535,
    ) {
        parent::__construct($id, $localInitiated, $sendWindow, $receiveWindow);
    }

    public function availableBodyBytes(): int
    {
        return \strlen($this->bodyBuffer) - $this->bodyOffset;
    }

    public function takeBody(int $maxBytes): string
    {
        $buffer = $this->bodyBuffer;
        $offset = $this->bodyOffset;
        $available = \strlen($buffer) - $offset;

        if ($available <= 0) {
            return '';
        }

        if ($maxBytes >= $available) {
            if ($offset === 0) {
                $this->bodyBuffer = '';

                return $buffer;
            }

            $data = \substr($buffer, $offset);
            $this->bodyBuffer = '';
            $this->bodyOffset = 0;

            return $data;
        }

        $data = \substr($buffer, $offset, $maxBytes);
        $this->bodyOffset = $offset + $maxBytes;

        return $data;
    }
}
