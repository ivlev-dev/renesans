<?php

declare(strict_types=1);

namespace Renesans\Http\Versioning;

final readonly class ApiVersionResolution
{
    public function __construct(
        public ?ApiVersion $version = null,
        public ?ApiVersionSource $source = null,
        public ?string $raw = null,
        public ?string $error = null,
    ) {
    }

    public static function none(): self
    {
        return new self();
    }

    public static function found(ApiVersion $version, ApiVersionSource $source, ?string $raw = null): self
    {
        return new self($version, $source, $raw ?? (string) $version);
    }

    public static function invalid(ApiVersionSource $source, string $raw, string $error): self
    {
        return new self(null, $source, $raw, $error);
    }

    public function isValid(): bool
    {
        return $this->error === null;
    }

    public function hasVersion(): bool
    {
        return $this->error === null && $this->version !== null;
    }
}
