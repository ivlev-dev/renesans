<?php

declare(strict_types=1);

namespace Renesans\Orm\Attribute;

use Attribute;
use Renesans\Orm\Internal\AssociationUtils;

#[Attribute(Attribute::TARGET_PROPERTY)]
final class ManyToOne
{
    /**
     * @param list<string> $cascade
     */
    public function __construct(
        public readonly string $targetEntity,
        public readonly ?string $inversedBy = null,
        public readonly bool $nullable = false,
        public readonly array $cascade = [],
        public readonly string $fetch = 'lazy',
    ) {
        if (trim($targetEntity) === '') {
            throw new \Renesans\Orm\Exception\MappingException('ManyToOne targetEntity must not be empty');
        }

        AssociationUtils::validateCascade($cascade);
        AssociationUtils::validateFetch($fetch);
    }
}
