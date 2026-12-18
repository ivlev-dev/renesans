<?php

declare(strict_types=1);

namespace Renesans\Filesystem\Upload;

use Renesans\Filesystem\Exception\InvalidConfigurationException;
use Renesans\Filesystem\Visibility;

final class UploadOptions
{
    private const ALLOWED_KEYS = [
        'maxSize',
        'allowedExtensions',
        'deniedExtensions',
        'allowedMimeTypes',
        'deniedMimeTypes',
        'randomName',
        'preserveOriginalName',
        'visibility',
        'putOptions',
    ];

    /**
     * @param list<string> $allowedExtensions
     * @param list<string> $deniedExtensions
     * @param list<string> $allowedMimeTypes
     * @param list<string> $deniedMimeTypes
     * @param array<string, mixed> $putOptions
     */
    public function __construct(
        public readonly int $maxSize = 10485760,
        public readonly array $allowedExtensions = [],
        public readonly array $deniedExtensions = [],
        public readonly array $allowedMimeTypes = [],
        public readonly array $deniedMimeTypes = [],
        public readonly bool $randomName = true,
        public readonly bool $preserveOriginalName = false,
        public readonly ?Visibility $visibility = null,
        public readonly array $putOptions = [],
    ) {
        if ($maxSize < 0) {
            throw new InvalidConfigurationException('Maximum upload size must not be negative');
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function fromArray(array $options): self
    {
        foreach (array_keys($options) as $key) {
            if (!in_array($key, self::ALLOWED_KEYS, true)) {
                throw new InvalidConfigurationException('Unknown upload option: ' . $key);
            }
        }

        $maxSize = $options['maxSize'] ?? 10485760;
        if (!is_int($maxSize)) {
            throw new InvalidConfigurationException('maxSize option must be an integer');
        }

        $allowedExtensions = self::stringList($options['allowedExtensions'] ?? [], 'allowedExtensions');
        $deniedExtensions = self::stringList($options['deniedExtensions'] ?? [], 'deniedExtensions');
        $allowedMimeTypes = self::stringList($options['allowedMimeTypes'] ?? [], 'allowedMimeTypes');
        $deniedMimeTypes = self::stringList($options['deniedMimeTypes'] ?? [], 'deniedMimeTypes');

        $randomName = $options['randomName'] ?? true;
        if (!is_bool($randomName)) {
            throw new InvalidConfigurationException('randomName option must be a boolean');
        }

        $preserveOriginalName = $options['preserveOriginalName'] ?? false;
        if (!is_bool($preserveOriginalName)) {
            throw new InvalidConfigurationException('preserveOriginalName option must be a boolean');
        }

        $visibility = $options['visibility'] ?? null;
        if (is_string($visibility)) {
            $parsed = Visibility::tryFrom($visibility);
            if ($parsed === null) {
                throw new InvalidConfigurationException('Invalid visibility option');
            }
            $visibility = $parsed;
        }
        if ($visibility !== null && !$visibility instanceof Visibility) {
            throw new InvalidConfigurationException('Invalid visibility option');
        }

        $putOptions = $options['putOptions'] ?? [];
        if (!is_array($putOptions)) {
            throw new InvalidConfigurationException('putOptions option must be an array');
        }

        /** @var array<string, mixed> $putOptions */
        return new self(
            $maxSize,
            $allowedExtensions,
            $deniedExtensions,
            $allowedMimeTypes,
            $deniedMimeTypes,
            $randomName,
            $preserveOriginalName,
            $visibility,
            $putOptions,
        );
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value, string $name): array
    {
        if (!is_array($value)) {
            throw new InvalidConfigurationException($name . ' option must be an array of strings');
        }

        $result = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new InvalidConfigurationException($name . ' option must be an array of strings');
            }
            $result[] = $item;
        }

        return $result;
    }
}
