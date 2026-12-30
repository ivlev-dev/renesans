<?php

declare(strict_types=1);

namespace Renesans\Http\Message;

use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

final class UploadedFile implements UploadedFileInterface
{
    private const VALID_ERRORS = [
        UPLOAD_ERR_OK,
        UPLOAD_ERR_INI_SIZE,
        UPLOAD_ERR_FORM_SIZE,
        UPLOAD_ERR_PARTIAL,
        UPLOAD_ERR_NO_FILE,
        UPLOAD_ERR_NO_TMP_DIR,
        UPLOAD_ERR_CANT_WRITE,
        UPLOAD_ERR_EXTENSION,
    ];

    private StreamInterface|string $source;

    private ?StreamInterface $stream = null;

    private int $size;

    private int $error;

    private ?string $clientFilename;

    private ?string $clientMediaType;

    private bool $moved = false;

    public function __construct(
        StreamInterface|string $file,
        int $size,
        int $error,
        ?string $clientFilename = null,
        ?string $clientMediaType = null,
    ) {
        if (!in_array($error, self::VALID_ERRORS, true)) {
            throw new InvalidArgumentException('Invalid upload error code: ' . $error);
        }
        if ($size < 0) {
            throw new InvalidArgumentException('File size must be non-negative');
        }

        $this->source = $file;
        $this->size = $size;
        $this->error = $error;
        $this->clientFilename = $clientFilename;
        $this->clientMediaType = $clientMediaType;
    }

    public function getStream(): StreamInterface
    {
        if ($this->error !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Cannot retrieve stream due to upload error');
        }
        if ($this->moved) {
            throw new RuntimeException('Cannot retrieve stream after file has been moved');
        }

        if ($this->stream !== null) {
            return $this->stream;
        }

        if (is_string($this->source)) {
            if (!is_file($this->source) || !is_readable($this->source)) {
                throw new RuntimeException('Uploaded file does not exist or is not readable: ' . $this->source);
            }
            $this->stream = (new StreamFactory())->createStreamFromFile($this->source, 'r');
            return $this->stream;
        }

        $this->stream = $this->source;
        return $this->stream;
    }

    public function moveTo(string $targetPath): void
    {
        if ($this->error !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Cannot move file due to upload error');
        }
        if ($this->moved) {
            throw new RuntimeException('File has already been moved');
        }
        if ($targetPath === '') {
            throw new InvalidArgumentException('Target path must not be empty');
        }

        if (is_string($this->source)) {
            if (!is_file($this->source) || !is_readable($this->source)) {
                throw new RuntimeException('Uploaded file does not exist or is not readable: ' . $this->source);
            }

            if (is_uploaded_file($this->source)) {
                // Best-effort filesystem access: path/permission race is expected; result checked by caller.
                if (!@move_uploaded_file($this->source, $targetPath)) {
                    throw new RuntimeException('Unable to move uploaded file to ' . $targetPath);
                }
            } else {
                // Best-effort filesystem access: path/permission race is expected; result checked by caller.
                $moved = @rename($this->source, $targetPath);
                if (!$moved) {
                    // Best-effort filesystem access: path/permission race is expected; result checked by caller.
                    if (!@copy($this->source, $targetPath)) {
                        throw new RuntimeException('Unable to move uploaded file to ' . $targetPath);
                        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
                    }
                    @unlink($this->source);
                }
            }

            $this->moved = true;
            if ($this->stream !== null) {
                $this->stream->close();
            }
            return;
        }

        $stream = $this->source;
        if (!$stream->isReadable()) {
            throw new RuntimeException('Uploaded file stream is not readable');
        }
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $target = @fopen($targetPath, 'wb');
        if ($target === false) {
            throw new RuntimeException('Unable to open target path for writing: ' . $targetPath);
        }

        try {
            while (!$stream->eof()) {
                $chunk = $stream->read(8192);

                if ($chunk === '') {
                    break;
                }

                $length = \strlen($chunk);
                $offset = 0;

                while ($offset < $length) {
                    $written = self::quietIntOrFalse(fn (): int|false => \fwrite($target, $offset === 0 ? $chunk : \substr($chunk, $offset)));

                    if ($written === false || $written === 0) {
                        throw new RuntimeException('Unable to write uploaded file to ' . $targetPath);
                    }

                    $offset += $written;
                }
            }
        } finally {
            \fclose($target);
        }

        $this->moved = true;
        $stream->close();
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function getError(): int
    {
        return $this->error;
    }

    public function getClientFilename(): ?string
    {
        return $this->clientFilename;
    }

    public function getClientMediaType(): ?string
    {
        return $this->clientMediaType;
    }

    public function __toString(): string
    {
        return '';
    }

    private static function quietIntOrFalse(callable $operation): int|false
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return is_int($result) ? $result : false;
        } finally {
            restore_error_handler();
        }
    }
}
