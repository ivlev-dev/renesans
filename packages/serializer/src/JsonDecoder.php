<?php

declare(strict_types=1);

namespace Renesans\Serializer;

use JsonException;
use Renesans\Serializer\Exception\MalformedPayloadException;

final class JsonDecoder
{
    /**
     * @return array<string, mixed>|list<mixed>
     */
    public function decodeArray(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new MalformedPayloadException('Malformed JSON payload: ' . $exception->getMessage(), 0, $exception);
        }

        if (!is_array($decoded)) {
            throw new MalformedPayloadException('JSON payload must decode to an object or array');
        }

        return $decoded;
    }
}
