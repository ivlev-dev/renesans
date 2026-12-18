<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Store\Redis;

use JsonException;
use Renesans\OAuth2\Server\Store\StoreException;

final class Payload
{
    /**
     * @param array<string, mixed> $data
     */
    public static function encode(array $data): string
    {
        try {
            return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $error) {
            throw new StoreException('Unable to encode OAuth2 store payload', 0, $error);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function decode(string $raw): ?array
    {
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        foreach ($decoded as $key => $_) {
            if (!is_string($key)) {
                return null;
            }
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        if (!is_string($value)) {
            throw new StoreException(sprintf('OAuth2 store payload field "%s" must be a string', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function nullableString(array $data, string $key): ?string
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }

        $value = $data[$key];

        if (!is_string($value)) {
            throw new StoreException(sprintf('OAuth2 store payload field "%s" must be a string or null', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function int(array $data, string $key): int
    {
        $value = $data[$key] ?? null;

        if (!is_int($value)) {
            throw new StoreException(sprintf('OAuth2 store payload field "%s" must be an integer', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function nullableInt(array $data, string $key): ?int
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }

        $value = $data[$key];

        if (!is_int($value)) {
            throw new StoreException(sprintf('OAuth2 store payload field "%s" must be an integer or null', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function bool(array $data, string $key): bool
    {
        $value = $data[$key] ?? null;

        if (!is_bool($value)) {
            throw new StoreException(sprintf('OAuth2 store payload field "%s" must be a boolean', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    public static function stringList(array $data, string $key): array
    {
        $value = $data[$key] ?? null;

        if (!is_array($value) || !array_is_list($value)) {
            throw new StoreException(sprintf('OAuth2 store payload field "%s" must be a list of strings', $key));
        }

        $list = [];

        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new StoreException(sprintf('OAuth2 store payload field "%s" must be a list of strings', $key));
            }

            $list[] = $item;
        }

        return $list;
    }
}
