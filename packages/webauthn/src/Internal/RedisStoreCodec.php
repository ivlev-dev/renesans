<?php

declare(strict_types=1);

namespace Renesans\WebAuthn\Internal;

use InvalidArgumentException;
use JsonException;
use Renesans\WebAuthn\ChallengeData;
use Renesans\WebAuthn\Credential;
use WeakMap;

final class RedisStoreCodec
{
    private const int MAX_DEPTH = 64;

    /**
     * @var WeakMap<ChallengeData, array<string, mixed>>|null
     */
    private static ?WeakMap $metadataCache = null;

    /**
     * @var WeakMap<Credential, array{key: string, payload: string}>|null
     */
    private static ?WeakMap $credentialCache = null;

    public static function encodeChallenge(ChallengeData $data): string
    {
        return self::buildChallengePayload($data, $data->challenge, $data->createdAt, $data->expiresAt);
    }

    public static function encodeChallengeForStore(
        ChallengeData $data,
        string $challenge,
        int $createdAt,
        int $expiresAt,
    ): string {
        return self::buildChallengePayload($data, $challenge, $createdAt, $expiresAt);
    }

    public static function decodeChallenge(string $json): ChallengeData
    {
        $decoded = self::decodeJson($json);
        $userIdRaw = $decoded['userId'] ?? null;

        if ($userIdRaw !== null && !is_string($userIdRaw)) {
            throw new InvalidArgumentException('Stored challenge userId is invalid.');
        }

        $userId = $userIdRaw === null ? null : self::decodeString($userIdRaw, 'userId');
        $allowRaw = $decoded['allowCredentials'] ?? null;
        $allowCredentials = null;

        if ($allowRaw !== null) {
            if (!is_array($allowRaw) || !array_is_list($allowRaw)) {
                throw new InvalidArgumentException('Stored challenge allowCredentials is invalid.');
            }

            $allowCredentials = [];

            foreach ($allowRaw as $item) {
                if (!is_string($item)) {
                    throw new InvalidArgumentException('Stored challenge allowCredentials is invalid.');
                }

                $allowCredentials[] = self::decodeString($item, 'allowCredentials');
            }
        }

        $metadata = self::denormalize($decoded['metadata'] ?? null, 0);

        if (!is_array($metadata)) {
            throw new InvalidArgumentException('Stored challenge metadata is invalid.');
        }

        foreach ($metadata as $key => $_) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('Stored challenge metadata keys must be strings.');
            }
        }

        /** @var array<string, mixed> $metadata */
        return new ChallengeData(
            challenge: self::decodeString($decoded['challenge'] ?? null, 'challenge'),
            type: self::requireString($decoded, 'type'),
            rpId: self::decodeString($decoded['rpId'] ?? null, 'rpId'),
            userId: $userId,
            allowCredentials: $allowCredentials,
            createdAt: self::requireInt($decoded, 'createdAt'),
            expiresAt: self::requireInt($decoded, 'expiresAt'),
            metadata: $metadata,
        );
    }

    public static function encodeCredential(Credential $credential, string $userIndexKey): string
    {
        self::$credentialCache ??= new WeakMap();
        $cached = self::$credentialCache[$credential] ?? null;

        if ($cached !== null && $cached['key'] === $userIndexKey) {
            return $cached['payload'];
        }

        $transports = [];

        foreach ($credential->transports as $transport) {
            $transports[] = base64_encode($transport);
        }

        $payload = self::encodeJson([
            'credentialId' => base64_encode($credential->credentialId),
            'userId' => base64_encode($credential->userId),
            'publicKeyCose' => base64_encode($credential->publicKeyCose),
            'userName' => base64_encode($credential->userName),
            'displayName' => base64_encode($credential->displayName),
            'signCount' => $credential->signCount,
            'aaguid' => base64_encode($credential->aaguid),
            'transports' => $transports,
            'createdAt' => $credential->createdAt,
            'updatedAt' => $credential->updatedAt,
            'backupEligible' => $credential->backupEligible,
            'backupState' => $credential->backupState,
            'userIndex' => $userIndexKey,
        ]);

        self::$credentialCache[$credential] = ['key' => $userIndexKey, 'payload' => $payload];

        return $payload;
    }

    public static function decodeCredential(string $json): Credential
    {
        $decoded = self::decodeJson($json);
        $transportsRaw = $decoded['transports'] ?? null;

        if (!is_array($transportsRaw) || !array_is_list($transportsRaw)) {
            throw new InvalidArgumentException('Stored credential transports are invalid.');
        }

        $transports = [];

        foreach ($transportsRaw as $transport) {
            if (!is_string($transport)) {
                throw new InvalidArgumentException('Stored credential transports are invalid.');
            }

            $transports[] = self::decodeString($transport, 'transports');
        }

        return new Credential(
            credentialId: self::decodeString($decoded['credentialId'] ?? null, 'credentialId'),
            userId: self::decodeString($decoded['userId'] ?? null, 'userId'),
            publicKeyCose: self::decodeString($decoded['publicKeyCose'] ?? null, 'publicKeyCose'),
            userName: self::decodeString($decoded['userName'] ?? null, 'userName'),
            displayName: self::decodeString($decoded['displayName'] ?? null, 'displayName'),
            signCount: self::requireInt($decoded, 'signCount'),
            aaguid: self::decodeString($decoded['aaguid'] ?? null, 'aaguid'),
            transports: $transports,
            createdAt: self::requireInt($decoded, 'createdAt'),
            updatedAt: self::requireInt($decoded, 'updatedAt'),
            backupEligible: self::requireBool($decoded, 'backupEligible'),
            backupState: self::requireBool($decoded, 'backupState'),
        );
    }

    private static function buildChallengePayload(
        ChallengeData $data,
        string $challenge,
        int $createdAt,
        int $expiresAt,
    ): string {
        $allowCredentials = null;

        if ($data->allowCredentials !== null) {
            $allowCredentials = [];

            foreach ($data->allowCredentials as $credentialId) {
                $allowCredentials[] = base64_encode($credentialId);
            }
        }

        return self::encodeJson([
            'challenge' => base64_encode($challenge),
            'type' => $data->type,
            'userId' => $data->userId === null ? null : base64_encode($data->userId),
            'allowCredentials' => $allowCredentials,
            'rpId' => base64_encode($data->rpId),
            'createdAt' => $createdAt,
            'expiresAt' => $expiresAt,
            'metadata' => self::normalizedMetadata($data),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalizedMetadata(ChallengeData $data): array
    {
        self::$metadataCache ??= new WeakMap();
        $cached = self::$metadataCache[$data] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        $normalized = self::normalize($data->metadata, 0);
        self::$metadataCache[$data] = $normalized;

        return $normalized;
    }

    private static function decodeString(mixed $value, string $field): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('Stored WebAuthn field ' . $field . ' is invalid.');
        }

        $decoded = base64_decode($value, true);

        if ($decoded === false) {
            throw new InvalidArgumentException('Stored WebAuthn field ' . $field . ' is not valid base64.');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function requireString(array $data, string $field): string
    {
        $value = $data[$field] ?? null;

        if (!is_string($value)) {
            throw new InvalidArgumentException('Stored WebAuthn field ' . $field . ' is invalid.');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function requireInt(array $data, string $field): int
    {
        $value = $data[$field] ?? null;

        if (!is_int($value)) {
            throw new InvalidArgumentException('Stored WebAuthn field ' . $field . ' is invalid.');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function requireBool(array $data, string $field): bool
    {
        $value = $data[$field] ?? null;

        if (!is_bool($value)) {
            throw new InvalidArgumentException('Stored WebAuthn field ' . $field . ' is invalid.');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function encodeJson(array $payload): string
    {
        try {
            return json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Unable to encode WebAuthn Redis payload.', 0, $exception);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeJson(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Stored WebAuthn Redis payload is not valid JSON.', 0, $exception);
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException('Stored WebAuthn Redis payload must be a JSON object.');
        }

        foreach ($decoded as $key => $_) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('Stored WebAuthn Redis payload keys must be strings.');
            }
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalize(mixed $value, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException('WebAuthn Redis data exceeds maximum nesting depth.');
        }

        if ($value === null) {
            return ['t' => 'null'];
        }

        if (is_bool($value)) {
            return ['t' => 'bool', 'v' => $value];
        }

        if (is_int($value)) {
            return ['t' => 'int', 'v' => $value];
        }

        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new InvalidArgumentException('WebAuthn Redis data floats must be finite.');
            }

            return ['t' => 'float', 'v' => base64_encode(pack('E', $value))];
        }

        if (is_string($value)) {
            return ['t' => 'string', 'v' => base64_encode($value)];
        }

        if (is_array($value)) {
            $items = [];

            foreach ($value as $key => $item) {
                $encodedKey = is_int($key)
                    ? ['t' => 'int', 'v' => $key]
                    : ['t' => 'string', 'v' => base64_encode($key)];

                $items[] = [
                    'k' => $encodedKey,
                    'v' => self::normalize($item, $depth + 1),
                ];
            }

            return ['t' => 'array', 'v' => $items];
        }

        throw new InvalidArgumentException(sprintf(
            'WebAuthn Redis data must contain only scalars and arrays, %s given.',
            get_debug_type($value),
        ));
    }

    private static function denormalize(mixed $node, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH || !is_array($node)) {
            throw new InvalidArgumentException('Invalid WebAuthn Redis data node.');
        }

        $type = $node['t'] ?? null;

        if (!is_string($type)) {
            throw new InvalidArgumentException('Invalid WebAuthn Redis data node type.');
        }

        return match ($type) {
            'null' => null,
            'bool' => self::denormalizeBool($node),
            'int' => self::denormalizeInt($node),
            'float' => self::denormalizeFloat($node),
            'string' => self::denormalizeString($node),
            'array' => self::denormalizeArray($node, $depth),
            default => throw new InvalidArgumentException('Unknown WebAuthn Redis data node type.'),
        };
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private static function denormalizeBool(array $node): bool
    {
        $value = $node['v'] ?? null;

        if (!is_bool($value)) {
            throw new InvalidArgumentException('Invalid boolean WebAuthn Redis data node.');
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
            throw new InvalidArgumentException('Invalid integer WebAuthn Redis data node.');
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
            throw new InvalidArgumentException('Invalid float WebAuthn Redis data node.');
        }

        $bytes = base64_decode($value, true);

        if ($bytes === false || strlen($bytes) !== 8) {
            throw new InvalidArgumentException('Invalid float WebAuthn Redis data node.');
        }

        $unpacked = unpack('Evalue', $bytes);

        if ($unpacked === false || !is_float($unpacked['value'] ?? null)) {
            throw new InvalidArgumentException('Invalid float WebAuthn Redis data node.');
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
            throw new InvalidArgumentException('Invalid string WebAuthn Redis data node.');
        }

        $decoded = base64_decode($value, true);

        if ($decoded === false) {
            throw new InvalidArgumentException('Invalid string WebAuthn Redis data node.');
        }

        return $decoded;
    }

    /**
     * @param array<array-key, mixed> $node
     * @return array<int|string, mixed>
     */
    private static function denormalizeArray(array $node, int $depth): array
    {
        $items = $node['v'] ?? null;

        if (!is_array($items) || !array_is_list($items)) {
            throw new InvalidArgumentException('Invalid array WebAuthn Redis data node.');
        }

        $result = [];

        foreach ($items as $item) {
            if (!is_array($item) || !array_key_exists('k', $item) || !array_key_exists('v', $item)) {
                throw new InvalidArgumentException('Invalid array WebAuthn Redis data item.');
            }

            $key = self::denormalizeKey($item['k']);
            $result[$key] = self::denormalize($item['v'], $depth + 1);
        }

        return $result;
    }

    private static function denormalizeKey(mixed $node): int|string
    {
        if (!is_array($node)) {
            throw new InvalidArgumentException('Invalid WebAuthn Redis data key.');
        }

        $type = $node['t'] ?? null;

        if ($type === 'int') {
            return self::denormalizeInt($node);
        }

        if ($type === 'string') {
            return self::denormalizeString($node);
        }

        throw new InvalidArgumentException('Invalid WebAuthn Redis data key.');
    }
}
