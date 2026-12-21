<?php

declare(strict_types=1);

namespace Renesans\Orm;

use Renesans\Orm\Metadata\ClassMetadata;

/**
 * Base repository for entity-specific repositories that receive entity metadata
 * from the EntityManager during creation.
 */
abstract class ServiceEntityRepository extends EntityRepository
{
    public function __construct(EntityManager $entityManager, ClassMetadata $metadata)
    {
        parent::__construct($entityManager, $metadata->className);
    }
}
