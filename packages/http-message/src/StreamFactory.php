<?php

declare(strict_types=1);

namespace Renesans\Http\Message;

use InvalidArgumentException;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class StreamFactory implements StreamFactoryInterface
{
    public function createStream(string $content = ''): StreamInterface
    {
        return new Stream($content);
    }

    public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
    {
        if ($filename === '') {
            throw new InvalidArgumentException('Filename must not be empty');
        }
        if ($mode === '') {
            throw new InvalidArgumentException('Mode must not be empty');
        }
        if (!is_file($filename) || !is_readable($filename)) {
            throw new RuntimeException('File does not exist or is not readable: ' . $filename);
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $resource = @fopen($filename, $mode);
        if ($resource === false) {
            throw new RuntimeException('Unable to open file: ' . $filename);
        }

        return new Stream($resource);
    }

    public function createStreamFromResource($resource): StreamInterface
    {
        if (!is_resource($resource) || get_resource_type($resource) !== 'stream') {
            throw new InvalidArgumentException('Resource must be a valid stream resource');
        }

        return new Stream($resource);
    }
}
