<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal;

use InvalidArgumentException;

final readonly class IfCondition
{
    public function __construct(
        public ?string $token,
        public ?string $etag,
        public bool $not = false,
    ) {
        if (($token === null) === ($etag === null)) {
            throw new InvalidArgumentException('Condition must have exactly one of token or etag');
        }
    }

    public function isToken(): bool
    {
        return $this->token !== null;
    }
}
