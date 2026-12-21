<?php

declare(strict_types=1);

namespace Renesans\Validation\Internal;

use Closure;
use InvalidArgumentException;
use Renesans\Validation\MessageTranslatorInterface;

final readonly class CallableMessageTranslator implements MessageTranslatorInterface
{
    /** @var Closure(string, array<string, mixed>): mixed */
    private Closure $callback;

    public function __construct(callable $callback)
    {
        $this->callback = Closure::fromCallable($callback);
    }

    public function translate(string $key, array $replace = []): ?string
    {
        $result = ($this->callback)($key, $replace);

        if ($result === null || $result === false) {
            return null;
        }

        if (!is_string($result)) {
            throw new InvalidArgumentException('Message translator callable must return a string or null');
        }

        return $result === $key ? null : $result;
    }
}
