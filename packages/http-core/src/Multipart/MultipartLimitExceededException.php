<?php

declare(strict_types=1);

namespace Renesans\Http\Multipart;

use Renesans\Http\Exception\HttpException;

final class MultipartLimitExceededException extends HttpException
{
    public function __construct(string $message = 'Multipart payload limit exceeded')
    {
        parent::__construct(413, $message);
    }
}
