<?php

declare(strict_types=1);

namespace Renesans\Http\Message;

use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;

final class UploadedFileFactory implements UploadedFileFactoryInterface
{
    public function createUploadedFile(
        StreamInterface $stream,
        ?int $size = null,
        int $error = UPLOAD_ERR_OK,
        ?string $clientFilename = null,
        ?string $clientMediaType = null,
    ): UploadedFileInterface {
        $resolvedSize = $size ?? $stream->getSize() ?? 0;
        return new UploadedFile($stream, $resolvedSize, $error, $clientFilename, $clientMediaType);
    }
}
