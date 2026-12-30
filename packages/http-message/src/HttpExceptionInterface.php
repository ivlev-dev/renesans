<?php

declare(strict_types=1);

namespace Renesans\Http\Message;

use Throwable;

interface HttpExceptionInterface extends Throwable
{
    public function getStatusCode(): int;

    /**
     * @return array<string, string|list<string>>
     */
    public function getHeaders(): array;
}
