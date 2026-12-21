<?php

declare(strict_types=1);

namespace Renesans\Http\Multipart;

final class MultipartResult
{
    /**
     * @param array<array-key, mixed> $fields
     * @param array<array-key, mixed> $files
     */
    public function __construct(
        private readonly array $fields,
        private readonly array $files,
    ) {
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getFiles(): array
    {
        return $this->files;
    }
}
