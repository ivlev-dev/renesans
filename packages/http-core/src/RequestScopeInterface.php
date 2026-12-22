<?php

declare(strict_types=1);

namespace Renesans\Http;

/**
 * Runs a single HTTP request inside an isolated request scope.
 *
 * The HTTP layer invokes run() once for every HTTP/1.1 request (including each
 * request on a keep-alive connection), for every HTTP/2 stream, for every
 * pushed stream and for upgrade handlers. Implementations must release all
 * request-scoped resources before run() returns or throws, including when the
 * callback fails.
 */
interface RequestScopeInterface
{
    /**
     * @param callable(): mixed $callback
     */
    public function run(callable $callback): mixed;
}
