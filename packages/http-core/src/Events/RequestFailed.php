<?php

declare(strict_types=1);

namespace Renesans\Http\Events;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

final class RequestFailed extends RequestEvent
{
    public const string NAME = 'http.request_failed';

    public function __construct(
        ServerRequestInterface $request,
        private readonly Throwable $error,
        private readonly ?ResponseInterface $response = null,
    ) {
        parent::__construct($request);
    }

    public function getError(): Throwable
    {
        return $this->error;
    }

    public function getResponse(): ?ResponseInterface
    {
        return $this->response;
    }

    public function name(): string
    {
        return self::NAME;
    }
}
