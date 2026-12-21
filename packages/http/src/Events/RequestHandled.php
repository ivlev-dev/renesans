<?php

declare(strict_types=1);

namespace Renesans\Http\Events;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class RequestHandled extends RequestEvent
{
    public const string NAME = 'http.request_handled';

    public function __construct(
        ServerRequestInterface $request,
        private readonly ResponseInterface $response,
    ) {
        parent::__construct($request);
    }

    public function getResponse(): ResponseInterface
    {
        return $this->response;
    }

    public function name(): string
    {
        return self::NAME;
    }
}
