<?php

declare(strict_types=1);

namespace Renesans\Serializer;

use JsonException;
use Renesans\Serializer\Exception\MappingException;

final class JsonEncoder
{
    public function encodeArray(mixed $data): string
    {
        try {
            return json_encode(
                $data,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException $exception) {
            throw new MappingException('Unable to encode JSON: ' . $exception->getMessage(), 0, $exception);
        }
    }
}
