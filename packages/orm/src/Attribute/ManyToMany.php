<?php

declare(strict_types=1);

namespace Renesans\Orm\Attribute;

use Attribute;
use Renesans\Orm\Internal\AssociationUtils;
use Renesans\Orm\Exception\MappingException;

#[Attribute(Attribute::TARGET_PROPERTY)]
final class ManyToMany
{
    /**
     * @param list<string> $joinColumns
     * @param list<string> $inverseJoinColumns
     * @param list<string> $cascade
     * @param array<array-key, mixed> $orderBy
     */
    public function __construct(
        public readonly string $targetEntity,
        public readonly ?string $mappedBy = null,
        public readonly ?string $inversedBy = null,
        public readonly ?string $joinTable = null,
        public readonly array $joinColumns = [],
        public readonly array $inverseJoinColumns = [],
        public readonly array $cascade = [],
        public readonly string $fetch = 'lazy',
        public readonly array $orderBy = [],
    ) {
        if (trim($targetEntity) === '') {
            throw new MappingException('ManyToMany targetEntity must not be empty');
        }

        AssociationUtils::validateCascade($cascade);
        AssociationUtils::validateFetch($fetch);

        if ($mappedBy !== null && $mappedBy !== '' && $inversedBy !== null && $inversedBy !== '') {
            throw new MappingException('ManyToMany cannot define both mappedBy and inversedBy');
        }

        if ($joinTable !== null && trim($joinTable) === '') {
            throw new MappingException('ManyToMany joinTable must not be empty');
        }
    }
}
