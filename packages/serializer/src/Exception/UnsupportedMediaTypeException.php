<?php

declare(strict_types=1);

namespace Renesans\Serializer\Exception;

use RuntimeException;

final class UnsupportedMediaTypeException extends RuntimeException
{
    public function __construct(
        private readonly string $contentType,
        string $message = '',
    ) {
        parent::__construct($message !== '' ? $message : sprintf('Unsupported media type: %s', $contentType));
    }

    public function getContentType(): string
    {
        return $this->contentType;
    }
}
