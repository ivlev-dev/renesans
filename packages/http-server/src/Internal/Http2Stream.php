<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Deferred;
use Renesans\Http2\Connection\Stream;
use Renesans\Http2\Server\RequestHead;

final class Http2Stream extends Stream
{
    public bool $rejecting = false;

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

    public float $requestTime = 0.0;

    public ?CancellationSource $deadlineSource = null;

    /** @var list<array{0: string, 1: string}> */
    public array $trailers = [];

    public function __construct(
        int $id,
        int $sendWindow,
        int $receiveWindow = 65535,
        bool $localInitiated = false,
    ) {
        parent::__construct($id, $localInitiated, $sendWindow, $receiveWindow);
    }

    public function cancelDeadline(): void
    {
        if ($this->deadlineSource !== null) {
            $this->deadlineSource->cancel();
            $this->deadlineSource = null;
        }
    }
}
