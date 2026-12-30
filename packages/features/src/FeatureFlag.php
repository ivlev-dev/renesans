<?php

declare(strict_types=1);

namespace Renesans\Features;

final readonly class FeatureFlag
{
    /**
     * @param array<string, int> $variants
     * @param list<string> $allowList
     * @param list<string> $denyList
     */
    public function __construct(
        public string $name,
        public bool $enabled = true,
        public ?string $description = null,
        public int $rolloutPercentage = 100,
        public array $variants = [],
        public array $allowList = [],
        public array $denyList = [],
    ) {
        if ($name === '' || strspn($name, " \t\n\r\f\v") === strlen($name)) {
            throw new InvalidFeatureFlagException('Feature flag name must not be empty');
        }
        if ($rolloutPercentage < 0 || $rolloutPercentage > 100) {
            throw new InvalidFeatureFlagException('Rollout percentage must be between 0 and 100');
        }

        $total = 0;
        foreach ($variants as $variant => $weight) {
            if (!self::isString($variant) || $variant === '') {
                throw new InvalidFeatureFlagException('Variant names must be non-empty strings');
            }
            if (!self::isInt($weight) || $weight < 0) {
                throw new InvalidFeatureFlagException('Variant weights must be non-negative integers');
            }
            $total += $weight;
        }
        if ($variants !== [] && $total !== 100) {
            throw new InvalidFeatureFlagException('Variant weights must sum to 100');
        }

        self::validateList($allowList, 'allowList');
        self::validateList($denyList, 'denyList');
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $name = $data['name'] ?? null;
        if (!is_string($name)) {
            throw new InvalidFeatureFlagException('Feature flag "name" must be a string');
        }

        $enabled = $data['enabled'] ?? true;
        if (!is_bool($enabled)) {
            throw new InvalidFeatureFlagException('Feature flag "enabled" must be a boolean');
        }

        $description = $data['description'] ?? null;
        if ($description !== null && !is_string($description)) {
            throw new InvalidFeatureFlagException('Feature flag "description" must be a string or null');
        }

        $rollout = $data['rolloutPercentage'] ?? 100;
        if (!is_int($rollout)) {
            throw new InvalidFeatureFlagException('Feature flag "rolloutPercentage" must be an integer');
        }

        $variants = $data['variants'] ?? [];
        if (!is_array($variants)) {
            throw new InvalidFeatureFlagException('Feature flag "variants" must be an object');
        }
        $normalizedVariants = [];
        foreach ($variants as $variant => $weight) {
            if (!is_string($variant) || !is_int($weight)) {
                throw new InvalidFeatureFlagException('Feature flag variants must map string names to integer weights');
            }
            $normalizedVariants[$variant] = $weight;
        }

        return new self(
            $name,
            $enabled,
            $description,
            $rollout,
            $normalizedVariants,
            self::stringList($data['allowList'] ?? [], 'allowList'),
            self::stringList($data['denyList'] ?? [], 'denyList'),
        );
    }

    /**
     * @return array{
     *     name: string,
     *     enabled: bool,
     *     description: string|null,
     *     rolloutPercentage: int,
     *     variants: array<string, int>,
     *     allowList: list<string>,
     *     denyList: list<string>
     * }
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'enabled' => $this->enabled,
            'description' => $this->description,
            'rolloutPercentage' => $this->rolloutPercentage,
            'variants' => $this->variants,
            'allowList' => $this->allowList,
            'denyList' => $this->denyList,
        ];
    }

    /**
     * @param list<string> $list
     */
    private static function validateList(array $list, string $field): void
    {
        foreach ($list as $item) {
            if (!self::isString($item) || $item === '') {
                throw new InvalidFeatureFlagException('Feature flag "' . $field . '" must contain non-empty strings');
            }
        }
    }

    private static function isString(mixed $value): bool
    {
        return is_string($value);
    }

    private static function isInt(mixed $value): bool
    {
        return is_int($value);
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value, string $field): array
    {
        if (!is_array($value)) {
            throw new InvalidFeatureFlagException('Feature flag "' . $field . '" must be a list of strings');
        }

        $result = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new InvalidFeatureFlagException('Feature flag "' . $field . '" must be a list of strings');
            }
            $result[] = $item;
        }

        return $result;
    }
}
