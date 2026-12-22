<?php

declare(strict_types=1);

namespace Renesans\Http\Internal\Server;

use Renesans\Http\Internal\RequestContext;
use Throwable;

/**
 * Remembers the error recorded for a request context so lifecycle events can
 * report it after the response has been produced.
 *
 * @internal
 */
final class RequestErrorTracker
{
    /** @var \WeakMap<RequestContext, Throwable>|null */
    private ?\WeakMap $errors = null;

    public function record(RequestContext $context, Throwable $error): void
    {
        $this->errors ??= new \WeakMap();
        $this->errors[$context] = $error;
    }

    public function take(RequestContext $context): ?Throwable
    {
        if ($this->errors === null || !isset($this->errors[$context])) {
            return null;
        }

        $error = $this->errors[$context];
        unset($this->errors[$context]);

        return $error;
    }
}
