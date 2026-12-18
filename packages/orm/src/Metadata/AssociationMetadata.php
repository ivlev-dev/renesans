<?php

declare(strict_types=1);

namespace Renesans\Orm\Metadata;

final class AssociationMetadata
{
    public const ONE_TO_ONE = 'one_to_one';

    public const MANY_TO_ONE = 'many_to_one';

    public const ONE_TO_MANY = 'one_to_many';

    public const MANY_TO_MANY = 'many_to_many';

    /**
     * @param list<string> $cascade
     * @param list<string> $joinColumns
     * @param list<string> $inverseJoinColumns
     * @param array<string, string> $orderBy
     */
    public function __construct(
        public readonly string $propertyName,
        public readonly string $type,
        public readonly string $targetEntity,
        public readonly ?string $mappedBy = null,
        public readonly ?string $inversedBy = null,
        public readonly array $cascade = [],
        public readonly bool $orphanRemoval = false,
        public readonly string $fetch = 'lazy',
        public readonly ?string $joinTable = null,
        public readonly array $joinColumns = [],
        public readonly array $inverseJoinColumns = [],
        public readonly array $orderBy = [],
        public readonly bool $nullable = false,
        public readonly ?string $columnName = null,
        public readonly bool $owning = false,
    ) {
    }

    public function isOwning(): bool
    {
        return $this->owning;
    }

    public function isToMany(): bool
    {
        return $this->type === self::ONE_TO_MANY || $this->type === self::MANY_TO_MANY;
    }

    public function isToOne(): bool
    {
        return $this->type === self::ONE_TO_ONE || $this->type === self::MANY_TO_ONE;
    }

    public function hasCascade(string $operation): bool
    {
        return in_array('all', $this->cascade, true) || in_array($operation, $this->cascade, true);
    }

    public function isEager(): bool
    {
        return $this->fetch === 'eager';
    }

    public function getJoinColumn(): string
    {
        return $this->joinColumns[0] ?? '';
    }

    public function getInverseJoinColumn(): string
    {
        return $this->inverseJoinColumns[0] ?? '';
    }
}
