<?php

declare(strict_types=1);

namespace Renesans\WebDav;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class DavResource
{
    public function __construct(
        public string $path,
        public ResourceType $type,
        public ?int $contentLength = null,
        public ?string $contentType = null,
        public ?string $etag = null,
        public ?DateTimeImmutable $lastModified = null,
        public ?string $displayName = null,
    ) {
        if ($path === '' || $path[0] !== '/') {
            throw new InvalidArgumentException('Resource path must be absolute');
        }

        if ($contentLength !== null && $contentLength < 0) {
            throw new InvalidArgumentException('Content length must not be negative');
        }
    }

    public function isCollection(): bool
    {
        return $this->type === ResourceType::Collection;
    }

    public function getQuotedEtag(): ?string
    {
        $etag = $this->etag;

        if ($etag === null || $etag === '') {
            return null;
        }

        if (\strpbrk($etag, "\r\n") !== false) {
            $etag = \str_replace(["\r", "\n"], '', $etag);
        }

        $length = \strlen($etag);

        if (\str_starts_with($etag, 'W/"') && $etag[$length - 1] === '"') {
            return $etag;
        }

        if ($length >= 2 && $etag[0] === '"' && $etag[$length - 1] === '"') {
            return $etag;
        }

        if (\str_contains($etag, '"')) {
            $etag = \str_replace('"', '', $etag);
        }

        return '"' . $etag . '"';
    }

    public function getName(): string
    {
        if ($this->displayName !== null && $this->displayName !== '') {
            return $this->displayName;
        }

        if ($this->path === '/') {
            return '';
        }

        $position = \strrpos($this->path, '/');

        return $position === false ? $this->path : \substr($this->path, $position + 1);
    }

    public function withPath(string $path): self
    {
        return new self(
            $path,
            $this->type,
            $this->contentLength,
            $this->contentType,
            $this->etag,
            $this->lastModified,
            $this->displayName,
        );
    }
}
