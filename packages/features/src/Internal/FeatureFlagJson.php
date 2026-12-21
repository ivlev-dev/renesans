<?php

declare(strict_types=1);

namespace Renesans\Features\Internal;

use JsonException;
use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureStoreException;
use Renesans\Features\InvalidFeatureFlagException;

final class FeatureFlagJson
{
    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private function __construct()
    {
    }

    public static function encode(FeatureFlag $flag): string
    {
        return self::encodeData($flag->toArray(), 'feature flag');
    }

    public static function decode(string $json, ?string $expectedName = null): FeatureFlag
    {
        $data = self::decodeData($json, 'feature flag');

        try {
            $flag = FeatureFlag::fromArray($data);
        } catch (InvalidFeatureFlagException $error) {
            throw new FeatureStoreException(
                'Invalid feature flag in store: ' . $error->getMessage(),
                0,
                $error,
            );
        }

        if ($expectedName !== null && $flag->name !== $expectedName) {
            throw new FeatureStoreException(sprintf(
                'Feature flag key mismatch: expected "%s", got "%s"',
                $expectedName,
                $flag->name,
            ));
        }

        return $flag;
    }

    public static function encodeConfig(FeatureFlag $flag): string
    {
        $data = $flag->toArray();
        unset($data['name'], $data['enabled']);

        return self::encodeData($data, 'feature flag config');
    }

    public static function decodeConfig(string $name, bool $enabled, string $config): FeatureFlag
    {
        $data = self::decodeData($config, 'feature flag config');
        $data['name'] = $name;
        $data['enabled'] = $enabled;

        try {
            return FeatureFlag::fromArray($data);
        } catch (InvalidFeatureFlagException $error) {
            throw new FeatureStoreException(
                'Invalid feature flag config in store: ' . $error->getMessage(),
                0,
                $error,
            );
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function encodeData(array $data, string $label): string
    {
        try {
            return json_encode($data, self::JSON_FLAGS);
        } catch (JsonException $error) {
            throw new FeatureStoreException(
                'Unable to encode ' . $label . ': ' . $error->getMessage(),
                0,
                $error,
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeData(string $json, string $label): array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new FeatureStoreException(
                'Invalid JSON in ' . $label . ' store: ' . $error->getMessage(),
                0,
                $error,
            );
        }

        if (!is_array($decoded)) {
            throw new FeatureStoreException('Stored ' . $label . ' must be a JSON object');
        }

        $data = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key) || $key === '') {
                throw new FeatureStoreException(
                    'Stored ' . $label . ' must be a JSON object with non-empty string keys',
                );
            }
            $data[$key] = $value;
        }

        return $data;
    }
}
