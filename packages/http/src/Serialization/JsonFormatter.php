<?php

declare(strict_types=1);

namespace Renesans\Http\Serialization;

use JsonException;

final class JsonFormatter implements PayloadFormatterInterface
{
    public function mediaType(): string
    {
        return 'application/json';
    }

    public function format(mixed $value, callable $normalize): string
    {
        $normalized = $normalize($value, false);

        try {
            return \json_encode(
                $normalized,
                \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException $error) {
            throw new SerializationException('Unable to encode JSON response: ' . $error->getMessage(), 0, $error);
        }
    }
}
