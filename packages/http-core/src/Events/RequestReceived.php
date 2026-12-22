<?php

declare(strict_types=1);

namespace Renesans\Http\Events;

use Psr\Http\Message\ServerRequestInterface;

final class RequestReceived extends RequestEvent
{
    public const string NAME = 'http.request_received';

    public function __construct(ServerRequestInterface $request)
    {
        parent::__construct($request);
    }

    public function name(): string
    {
        return self::NAME;
    }
}
