<?php

declare(strict_types=1);

namespace Renesans\Mailer;

use Psr\Http\Message\StreamInterface;
use Renesans\Mailer\Exception\InvalidMessageException;
use Renesans\Mailer\Exception\MailerException;
use Throwable;

final readonly class Attachment
{
    public string $filename;

    public string $contentType;

    public string|StreamInterface $data;

    public string $disposition;

    public ?string $contentId;

    public function __construct(
        string $filename,
        string $contentType,
        string|StreamInterface $data,
        string $disposition = 'attachment',
        ?string $contentId = null,
    ) {
        $filename = trim($filename);

        if ($filename === '' || $filename === '.' || $filename === '..') {
            throw new InvalidMessageException('Attachment filename must not be empty');
        }

        if (preg_match('/[\x00-\x1F\x7F\/\\\\]/', $filename) === 1) {
            throw new InvalidMessageException('Attachment filename contains forbidden characters');
        }

        if (strlen($filename) > 255) {
            throw new InvalidMessageException('Attachment filename is too long');
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $contentType) === 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9!#$%&\'*+\-.^_`|~]*\/[A-Za-z0-9][A-Za-z0-9!#$%&\'*+\-.^_`|~]*(?:\s*;.*)?$/D', trim($contentType)) !== 1
        ) {
            throw new InvalidMessageException('Invalid attachment content type');
        }

        if ($disposition !== 'attachment' && $disposition !== 'inline') {
            throw new InvalidMessageException('Attachment disposition must be "attachment" or "inline"');
        }

        if ($contentId !== null) {
            $contentId = trim($contentId);

            if ($contentId !== '' && str_starts_with($contentId, '<') && str_ends_with($contentId, '>')) {
                $contentId = substr($contentId, 1, -1);
            }

            if ($contentId === '' || preg_match('/[\x00-\x20\x7F<>]/', $contentId) === 1) {
                throw new InvalidMessageException('Invalid attachment content id');
            }
        }

        $this->filename = $filename;
        $this->contentType = trim($contentType);
        $this->data = $data;
        $this->disposition = $disposition;
        $this->contentId = $contentId;
    }

    public static function fromString(
        string $data,
        string $filename,
        ?string $contentType = null,
        string $disposition = 'attachment',
        ?string $contentId = null,
    ): self {
        return new self(
            $filename,
            $contentType ?? 'application/octet-stream',
            $data,
            $disposition,
            $contentId,
        );
    }

    public static function fromStream(
        StreamInterface $stream,
        string $filename,
        ?string $contentType = null,
        string $disposition = 'attachment',
        ?string $contentId = null,
    ): self {
        return new self(
            $filename,
            $contentType ?? 'application/octet-stream',
            $stream,
            $disposition,
            $contentId,
        );
    }

    public static function fromFile(
        string $path,
        ?string $filename = null,
        ?string $contentType = null,
        string $disposition = 'attachment',
        ?string $contentId = null,
    ): self {
        if (!is_file($path) || !is_readable($path)) {
            throw new MailerException('Attachment file is not readable: ' . $path);
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new MailerException('Unable to read attachment file: ' . $path);
        }

        $resolvedName = $filename ?? basename($path);

        return new self(
            $resolvedName,
            $contentType ?? self::guessContentType($resolvedName),
            $contents,
            $disposition,
            $contentId,
        );
    }

    public function content(): string
    {
        if (is_string($this->data)) {
            return $this->data;
        }

        try {
            if ($this->data->isSeekable()) {
                $this->data->rewind();

                if ($this->data->getSize() === 0) {
                    return '';
                }

                return $this->data->getContents();
            }

            $contents = '';

            while (!$this->data->eof()) {
                $chunk = $this->data->read(8192);

                if ($chunk === '') {
                    break;
                }

                $contents .= $chunk;
            }

            return $contents;
        } catch (Throwable $error) {
            throw new MailerException('Unable to read attachment stream: ' . $error->getMessage(), 0, $error);
        }
    }

    public function size(): int
    {
        if (is_string($this->data)) {
            return strlen($this->data);
        }

        try {
            if ($this->data->isSeekable()) {
                $size = $this->data->getSize();

                if ($size !== null) {
                    return $size;
                }
            }
        } catch (Throwable) {
            // Fallback to content length when stream metadata cannot provide the size.
        }

        return strlen($this->content());
    }

    private static function guessContentType(string $filename): string
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return match ($extension) {
            'txt' => 'text/plain; charset=UTF-8',
            'html', 'htm' => 'text/html; charset=UTF-8',
            'csv' => 'text/csv; charset=UTF-8',
            'json' => 'application/json',
            'pdf' => 'application/pdf',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'zip' => 'application/zip',
            'gz' => 'application/gzip',
            default => 'application/octet-stream',
        };
    }
}
