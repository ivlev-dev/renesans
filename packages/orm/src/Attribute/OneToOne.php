<?php

declare(strict_types=1);

namespace Renesans\Orm\Attribute;

use Attribute;
use Renesans\Orm\Internal\AssociationUtils;

#[Attribute(Attribute::TARGET_PROPERTY)]
final class OneToOne
{
    /**
     * @param list<string> $cascade
     */
    public function __construct(
        public readonly string $targetEntity,
        public readonly ?string $mappedBy = null,
        public readonly ?string $inversedBy = null,
        public readonly array $cascade = [],
        public readonly bool $orphanRemoval = false,
        public readonly string $fetch = 'lazy',
    ) {
        if (trim($targetEntity) === '') {
            throw new \Renesans\Orm\Exception\MappingException('OneToOne targetEntity must not be empty');
        }

        AssociationUtils::validateCascade($cascade);
        AssociationUtils::validateFetch($fetch);

        if ($mappedBy !== null && $mappedBy !== '' && $inversedBy !== null && $inversedBy !== '') {
            throw new \Renesans\Orm\Exception\MappingException('OneToOne cannot define both mappedBy and inversedBy');
        }
    }
}
