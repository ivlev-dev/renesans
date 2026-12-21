<?php

declare(strict_types=1);

namespace Renesans\Session;

use InvalidArgumentException;

final class SessionCodec
{
    public const int ENVELOPE_HEADER_LENGTH = 46;

    private const int MAX_DEPTH = 64;

    private const string ENVELOPE_PREFIX = 'v2:';

    public static function assertSerializable(mixed $value, int $depth = 0): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException('Session data exceeds maximum nesting depth');
        }

        if ($value === null || is_bool($value) || is_int($value) || is_string($value)) {
            return;
        }

        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new InvalidArgumentException('Session data floats must be finite');
            }

            return;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                self::assertSerializable($item, $depth + 1);
            }

            return;
        }

        throw new InvalidArgumentException(sprintf(
            'Session data must contain only scalars and arrays, %s given',
            get_debug_type($value),
        ));
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function encode(array $data): string
    {
        $normalized = self::normalize($data, 0);

        try {
            $json = json_encode(
                $normalized,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (\JsonException $error) {
            throw new InvalidArgumentException('Unable to encode session data', 0, $error);
        }

        return base64_encode($json);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function decode(string $encoded): ?array
    {
        if ($encoded === '') {
            return null;
        }

        $json = base64_decode($encoded, true);

        if ($json === false || $json === '') {
            return null;
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

            if (!is_array($decoded)) {
                return null;
            }

            $value = self::denormalize($decoded, 0);

            if (!is_array($value)) {
                return null;
            }

            $result = [];

            foreach ($value as $key => $item) {
                if (!is_string($key)) {
                    return null;
                }

                $result[$key] = $item;
            }

            return $result;
        } catch (\JsonException | InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function encodeEnvelope(array $data, int $expiresAt): string
    {
        $activity = $data['lastActivityAt'] ?? null;
        $hasLastActivity = is_int($activity);
        $encoded = self::encode($data);

        return self::buildEnvelopeHeader(
            $expiresAt,
            $hasLastActivity,
            $hasLastActivity ? $activity : 0,
        ) . $encoded;
    }

    public static function buildEnvelopeHeader(int $expiresAt, bool $hasLastActivity, int $lastActivityAt): string
    {
        return self::ENVELOPE_PREFIX
            . sprintf('%020d', $expiresAt)
            . ':'
            . ($hasLastActivity ? '1' : '0')
            . sprintf('%020d', $lastActivityAt)
            . ':';
    }

    /**
     * @return array{expiresAt: int, hasLastActivity: bool, lastActivityAt: int}|null
     */
    public static function parseEnvelopeHeader(string $header): ?array
    {
        if (
            strlen($header) !== self::ENVELOPE_HEADER_LENGTH
            || !str_starts_with($header, self::ENVELOPE_PREFIX)
            || $header[23] !== ':'
            || $header[45] !== ':'
        ) {
            return null;
        }

        $expiresRaw = substr($header, 3, 20);
        $flag = $header[24];
        $activityRaw = substr($header, 25, 20);

        if (
            ($flag !== '0' && $flag !== '1')
            || preg_match('/^\d{20}$/', $expiresRaw) !== 1
            || preg_match('/^\d{20}$/', $activityRaw) !== 1
        ) {
            return null;
        }

        return [
            'expiresAt' => (int) $expiresRaw,
            'hasLastActivity' => $flag === '1',
            'lastActivityAt' => (int) $activityRaw,
        ];
    }

    public static function updateEnvelopeHeader(string $header, int $expiresAt, ?int $lastActivityAt): ?string
    {
        $meta = self::parseEnvelopeHeader($header);

        if ($meta === null) {
            return null;
        }

        $activity = $meta['hasLastActivity']
            ? ($lastActivityAt ?? $meta['lastActivityAt'])
            : $meta['lastActivityAt'];

        return self::buildEnvelopeHeader($expiresAt, $meta['hasLastActivity'], $activity);
    }

    /**
     * @return array{expiresAt: int, data: array<string, mixed>}|null
     */
    public static function decodeEnvelope(string $encoded): ?array
    {
        if ($encoded === '') {
            return null;
        }

        if (str_starts_with($encoded, self::ENVELOPE_PREFIX)) {
            if (strlen($encoded) < self::ENVELOPE_HEADER_LENGTH) {
                return null;
            }

            $meta = self::parseEnvelopeHeader(substr($encoded, 0, self::ENVELOPE_HEADER_LENGTH));

            if ($meta === null) {
                return null;
            }

            $data = self::decode(substr($encoded, self::ENVELOPE_HEADER_LENGTH));

            if ($data === null) {
                return null;
            }

            if ($meta['hasLastActivity']) {
                $data['lastActivityAt'] = $meta['lastActivityAt'];
            }

            return [
                'expiresAt' => $meta['expiresAt'],
                'data' => $data,
            ];
        }

        $encoded = base64_decode($encoded, true);

        if ($encoded === false || $encoded === '') {
            return null;
        }

        try {
            $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);

            if (!is_array($decoded)) {
                return null;
            }

            $payload = self::denormalize($decoded, 0);

            if (!is_array($payload)) {
                return null;
            }

            foreach ($payload as $key => $ignored) {
                if (!is_string($key)) {
                    return null;
                }
            }

            $expiresAt = $payload['expiresAt'] ?? null;
            $rawData = $payload['data'] ?? null;

            if (!is_int($expiresAt) || !is_array($rawData)) {
                return null;
            }

            $data = [];

            foreach ($rawData as $key => $value) {
                if (!is_string($key)) {
                    return null;
                }

                $data[$key] = $value;
            }

            return [
                'expiresAt' => $expiresAt,
                'data' => $data,
            ];
        } catch (\JsonException | InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalize(mixed $value, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException('Session data exceeds maximum nesting depth');
        }

        if ($value === null) {
            return ['t' => 'n'];
        }

        if (is_bool($value)) {
            return ['t' => 'b', 'v' => $value];
        }

        if (is_int($value)) {
            return ['t' => 'i', 'v' => $value];
        }

        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new InvalidArgumentException('Session data floats must be finite');
            }

            return ['t' => 'f', 'v' => base64_encode(pack('E', $value))];
        }

        if (is_string($value)) {
            return ['t' => 's', 'v' => base64_encode($value)];
        }

        if (is_array($value)) {
            $items = [];

            foreach ($value as $key => $item) {
                $encodedKey = is_int($key)
                    ? ['i', $key]
                    : ['s', base64_encode($key)];

                $items[] = [
                    'k' => $encodedKey,
                    'v' => self::normalize($item, $depth + 1),
                ];
            }

            return ['t' => 'a', 'v' => $items];
        }

        throw new InvalidArgumentException(sprintf(
            'Session data must contain only scalars and arrays, %s given',
            get_debug_type($value),
        ));
    }

    private static function denormalize(mixed $node, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException('Session data exceeds maximum nesting depth');
        }

        if (!is_array($node)) {
            throw new InvalidArgumentException('Invalid session data node');
        }

        $type = $node['t'] ?? null;

        if (!is_string($type)) {
            throw new InvalidArgumentException('Invalid session data node type');
        }

        return match ($type) {
            'n' => null,
            'b' => self::denormalizeBool($node),
            'i' => self::denormalizeInt($node),
            'f' => self::denormalizeFloat($node),
            's' => self::denormalizeString($node),
            'a' => self::denormalizeArray($node, $depth),
            default => throw new InvalidArgumentException('Unknown session data node type'),
        };
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private static function denormalizeBool(array $node): bool
    {
        $value = $node['v'] ?? null;

        if (!is_bool($value)) {
            throw new InvalidArgumentException('Invalid boolean session node');
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private static function denormalizeInt(array $node): int
    {
        $value = $node['v'] ?? null;

        if (!is_int($value)) {
            throw new InvalidArgumentException('Invalid integer session node');
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private static function denormalizeFloat(array $node): float
    {
        $value = $node['v'] ?? null;

        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid float session node');
        }

        $bytes = base64_decode($value, true);

        if ($bytes === false || strlen($bytes) !== 8) {
            throw new InvalidArgumentException('Invalid float session node');
        }

        $unpacked = unpack('Evalue', $bytes);

        if ($unpacked === false || !is_float($unpacked['value'] ?? null)) {
            throw new InvalidArgumentException('Invalid float session node');
        }

        return $unpacked['value'];
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private static function denormalizeString(array $node): string
    {
        $value = $node['v'] ?? null;

        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid string session node');
        }

        $decoded = base64_decode($value, true);

        if ($decoded === false) {
            throw new InvalidArgumentException('Invalid string session node');
        }

        return $decoded;
    }

    /**
     * @param array<array-key, mixed> $node
     * @return array<array-key, mixed>
     */
    private static function denormalizeArray(array $node, int $depth): array
    {
        $items = $node['v'] ?? null;

        if (!is_array($items) || !array_is_list($items)) {
            throw new InvalidArgumentException('Invalid array session node');
        }

        $result = [];

        foreach ($items as $item) {
            if (!is_array($item) || !array_key_exists('k', $item) || !array_key_exists('v', $item)) {
                throw new InvalidArgumentException('Invalid array session item');
            }

            $encodedKey = $item['k'];

            if (!is_array($encodedKey) || !array_is_list($encodedKey) || count($encodedKey) !== 2) {
                throw new InvalidArgumentException('Invalid array session key');
            }

            [$keyType, $keyValue] = $encodedKey;

            if ($keyType === 'i' && is_int($keyValue)) {
                $key = $keyValue;
            } elseif ($keyType === 's' && is_string($keyValue)) {
                $decodedKey = base64_decode($keyValue, true);

                if ($decodedKey === false) {
                    throw new InvalidArgumentException('Invalid array session key');
                }

                $key = $decodedKey;
            } else {
                throw new InvalidArgumentException('Invalid array session key');
            }

            $result[$key] = self::denormalize($item['v'], $depth + 1);
        }

        return $result;
    }
}
