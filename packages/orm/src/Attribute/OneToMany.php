<?php

declare(strict_types=1);

namespace Renesans\Orm\Attribute;

use Attribute;
use Renesans\Orm\Internal\AssociationUtils;

#[Attribute(Attribute::TARGET_PROPERTY)]
final class OneToMany
{
    /**
     * @param list<string> $cascade
     * @param array<array-key, mixed> $orderBy
     */
    public function __construct(
        public readonly string $targetEntity,
        public readonly string $mappedBy,
        public readonly array $cascade = [],
        public readonly bool $orphanRemoval = false,
        public readonly array $orderBy = [],
        public readonly string $fetch = 'lazy',
    ) {
        if (trim($targetEntity) === '') {
            throw new \Renesans\Orm\Exception\MappingException('OneToMany targetEntity must not be empty');
        }

        if (trim($mappedBy) === '') {
            throw new \Renesans\Orm\Exception\MappingException('OneToMany mappedBy must not be empty');
        }

        AssociationUtils::validateCascade($cascade);
        AssociationUtils::validateFetch($fetch);
    }
}
