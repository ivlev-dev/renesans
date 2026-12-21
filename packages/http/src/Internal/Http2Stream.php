<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Renesans\Coroutine\Deferred;
use Renesans\Http2\Server\RequestHead;

final class Http2Stream
{
    public bool $endStreamReceived = false;

    public bool $headersReceived = false;

    public bool $rejecting = false;

    public bool $reset = false;

    public bool $responseDone = false;

    public bool $pushed = false;

    public ?int $errorStatus = null;

    /** @var Deferred<mixed>|null */
    public ?Deferred $windowWaiter = null;

    public ?Http2BodyStream $bodyStream = null;

    public string $body = '';

    public ?RequestHead $head = null;

    public ?int $contentLength = null;

    public int $receivedBodyBytes = 0;

    public int $pendingReceiveCredit = 0;

    public float $requestTime = 0.0;

    public function __construct(
        public readonly int $id,
        public int $sendWindow,
        public int $receiveWindow = 65535,
    ) {
    }
}
