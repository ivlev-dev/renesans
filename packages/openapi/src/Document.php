<?php

declare(strict_types=1);

namespace Renesans\OpenApi;

use JsonSerializable;

final class Document implements JsonSerializable
{
    /** @var array<int, string> */
    private array $jsonCache = [];

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        private readonly array $data,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->data;
    }

    public function toJson(int $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE): string
    {
        if (isset($this->jsonCache[$flags])) {
            return $this->jsonCache[$flags];
        }

        $json = (string) json_encode($this->data, $flags | JSON_THROW_ON_ERROR);
        $this->jsonCache[$flags] = $json;

        return $json;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->data;
    }

    public function getOpenApiVersion(): string
    {
        $version = $this->data['openapi'] ?? '';

        return is_string($version) ? $version : '';
    }
}
