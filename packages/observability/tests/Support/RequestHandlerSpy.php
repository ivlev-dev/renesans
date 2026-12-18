<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Support;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

final class RequestHandlerSpy implements RequestHandlerInterface
{
    public int $calls = 0;

    public ?ServerRequestInterface $lastRequest = null;

    public function __construct(
        private readonly ?ResponseInterface $response = null,
        private readonly ?Throwable $exception = null,
        private readonly ?\Closure $onHandle = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->calls++;
        $this->lastRequest = $request;

        if ($this->onHandle !== null) {
            ($this->onHandle)($request);
        }

        if ($this->exception !== null) {
            throw $this->exception;
        }

        return $this->response ?? new \Renesans\Http\Message\Response(200);
    }
}
