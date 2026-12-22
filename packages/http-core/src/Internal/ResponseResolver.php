<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Psr\Http\Message\ResponseInterface;
use Renesans\Coroutine\Future;
use UnexpectedValueException;

use function Renesans\Coroutine\await;

final class ResponseResolver
{
    public static function resolve(mixed $result): ResponseInterface
    {
        if ($result instanceof ResponseInterface) {
            return $result;
        }

        while ($result instanceof Future) {
            $result = await($result);

            if ($result instanceof ResponseInterface) {
                return $result;
            }
        }

        throw new UnexpectedValueException('Handler must return a ResponseInterface');
    }
}
