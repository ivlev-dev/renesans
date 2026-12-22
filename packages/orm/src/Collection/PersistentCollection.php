<?php

declare(strict_types=1);

namespace Renesans\Orm\Collection;

use ArrayIterator;
use Renesans\Orm\Collection\Internal\ElementIndex;
use Closure;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Internal\ReflectionHelper;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\ClassMetadata;

final class PersistentCollection implements Collection
{
    /** @var list<mixed> */
    private array $elements = [];

    private bool $initialized;

    /** @var list<object> */
    private array $pendingAdded = [];

    /** @var list<object> */
    private array $pendingRemoved = [];

    private readonly ElementIndex $index;

    private readonly ?Closure $loader;

    public function __construct(
        private readonly ?EntityManager $entityManager = null,
        private readonly ?object $owner = null,
        private readonly ?AssociationMetadata $association = null,
        ?Closure $loader = null,
    ) {
        $this->loader = $loader;
        $this->index = new ElementIndex();
        $this->initialized = $loader === null;
    }

    /**
     * @param list<mixed> $elements
     */
    public function initializeWith(array $elements): void
    {
        $this->elements = $elements;
        $this->index->rebuild($elements);
        $this->initialized = true;
    }

    public function initialize(): void
    {
        if ($this->initialized) {
            return;
        }

        $this->initialized = true;

        if ($this->loader !== null) {
            $loaded = ($this->loader)();
            $this->elements = is_array($loaded) ? array_values($loaded) : [];
            $this->index->rebuild($this->elements);
        }
    }

    public function isInitialized(): bool
    {
        return $this->initialized;
    }

    public function add(mixed $element): bool
    {
        $this->initialize();

        if ($this->contains($element)) {
            return false;
        }

        $this->elements[] = $element;
        $this->index->add($element);
        $this->handleAdd($element);

        return true;
    }

    public function remove(mixed $element): mixed
    {
        $this->initialize();

        foreach ($this->elements as $index => $candidate) {
            if ($candidate === $element) {
                $elements = $this->elements;
                unset($elements[$index]);
                $this->elements = array_values($elements);
                $this->index->remove($candidate);
                $this->handleRemove($element);

                return $element;
            }
        }

        return null;
    }

    public function contains(mixed $element): bool
    {
        $this->initialize();

        return $this->index->contains($element, $this->elements);
    }

    public function clear(): void
    {
        $this->initialize();
        $elements = $this->elements;
        $this->elements = [];
        $this->index->clear();

        foreach ($elements as $element) {
            $this->handleRemove($element);
        }
    }

    /**
     * @return list<mixed>
     */
    public function toArray(): array
    {
        $this->initialize();

        return $this->elements;
    }

    public function count(): int
    {
        $this->initialize();

        return count($this->elements);
    }

    public function isEmpty(): bool
    {
        $this->initialize();

        return $this->elements === [];
    }

    /**
     * @return ArrayIterator<int, mixed>
     */
    public function getIterator(): ArrayIterator
    {
        $this->initialize();

        return new ArrayIterator($this->elements);
    }

    public function first(): mixed
    {
        $this->initialize();

        return $this->elements[0] ?? null;
    }

    /**
     * @return list<mixed>
     */
    public function map(callable $callback): array
    {
        $this->initialize();

        return array_map($callback, $this->elements);
    }

    public function filter(callable $callback): Collection
    {
        $this->initialize();

        return new ArrayCollection(array_values(array_filter($this->elements, $callback)));
    }

    /**
     * @param mixed $offset
     */
    public function offsetExists(mixed $offset): bool
    {
        $this->initialize();

        return is_int($offset) && isset($this->elements[$offset]);
    }

    /**
     * @param mixed $offset
     */
    public function offsetGet(mixed $offset): mixed
    {
        $this->initialize();

        return is_int($offset) ? ($this->elements[$offset] ?? null) : null;
    }

    /**
     * @param mixed $offset
     * @param mixed $value
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->initialize();

        if ($offset === null) {
            if (!$this->contains($value)) {
                $this->elements[] = $value;
                $this->index->add($value);
                $this->handleAdd($value);
            }

            return;
        }

        if (is_int($offset)) {
            $hasReplaced = array_key_exists($offset, $this->elements);
            $replaced = $hasReplaced ? $this->elements[$offset] : null;

            if ($hasReplaced && $replaced !== $value) {
                $this->handleRemove($replaced);
            }

            $elements = $this->elements;
            $elements[$offset] = $value;
            ksort($elements);
            $this->elements = array_values($elements);

            if ($hasReplaced) {
                $this->index->remove($replaced);
            }

            $this->index->add($value);
            $this->handleAdd($value);
        }
    }

    /**
     * @param mixed $offset
     */
    public function offsetUnset(mixed $offset): void
    {
        $this->initialize();

        if (is_int($offset) && isset($this->elements[$offset])) {
            $element = $this->elements[$offset];
            $elements = $this->elements;
            unset($elements[$offset]);
            $this->elements = array_values($elements);
            $this->index->remove($element);
            $this->handleRemove($element);
        }
    }

    /**
     * @return list<object>
     */
    public function getPendingAdded(): array
    {
        return $this->pendingAdded;
    }

    /**
     * @return list<object>
     */
    public function getPendingRemoved(): array
    {
        return $this->pendingRemoved;
    }

    public function hasPendingChanges(): bool
    {
        return $this->pendingAdded !== [] || $this->pendingRemoved !== [];
    }

    public function clearPendingChanges(): void
    {
        $this->pendingAdded = [];
        $this->pendingRemoved = [];
    }

    public function getOwner(): ?object
    {
        return $this->owner;
    }

    public function getAssociation(): ?AssociationMetadata
    {
        return $this->association;
    }

    public function getEntityManager(): ?EntityManager
    {
        return $this->entityManager;
    }

    private function handleAdd(mixed $element): void
    {
        if (!is_object($element) || $this->association === null || $this->owner === null) {
            return;
        }

        $association = $this->association;

        if ($association->type === AssociationMetadata::ONE_TO_MANY) {
            $mappedBy = $association->mappedBy;

            if ($mappedBy !== null && ReflectionHelper::getProperty($element::class, $mappedBy) !== null) {
                ReflectionHelper::write($element, $mappedBy, $this->owner);
            }

            if ($this->entityManager !== null) {
                $this->entityManager->getUnitOfWork()->onCollectionItemAdded($this->owner, $element, $association);
            }

            return;
        }

        if ($association->type === AssociationMetadata::MANY_TO_MANY) {
            $this->removeFromPending($this->pendingRemoved, $element);

            if (!in_array($element, $this->pendingAdded, true)) {
                $this->pendingAdded[] = $element;
            }

            if ($this->entityManager !== null && $association->hasCascade('persist')) {
                $uow = $this->entityManager->getUnitOfWork();

                if (!$this->entityManager->contains($element) && !$uow->isScheduledInsert($element)) {
                    $targetMetadata = $this->entityManager->getClassMetadata($association->targetEntity);
                    $ids = $this->entityManager->getIdentifierValues($targetMetadata, $element);

                    if ($ids !== [] && in_array(null, $ids, true)) {
                        $this->entityManager->persist($element);
                    }
                }
            }

            if (!$association->owning && $this->entityManager !== null) {
                $owningMetadata = $this->entityManager->getClassMetadata($association->targetEntity);
                $owningAssociation = $association->mappedBy !== null
                    ? $owningMetadata->getAssociation($association->mappedBy)
                    : null;

                if ($owningAssociation !== null) {
                    $collection = ReflectionHelper::read($element, $owningAssociation->propertyName);

                    if ($collection instanceof Collection) {
                        $collection->add($this->owner);
                    }
                }
            }
        }
    }

    private function handleRemove(mixed $element): void
    {
        if (!is_object($element) || $this->association === null || $this->owner === null) {
            return;
        }

        $association = $this->association;

        if ($association->type === AssociationMetadata::ONE_TO_MANY) {
            if ($this->entityManager !== null) {
                $this->entityManager->getUnitOfWork()->onCollectionItemRemoved($this->owner, $element, $association);
            } else {
                $mappedBy = $association->mappedBy;

                if ($mappedBy !== null && ReflectionHelper::getProperty($element::class, $mappedBy) !== null) {
                    ReflectionHelper::write($element, $mappedBy, null);
                }
            }

            return;
        }

        if ($association->type === AssociationMetadata::MANY_TO_MANY) {
            $index = array_search($element, $this->pendingAdded, true);

            if ($index !== false) {
                $pending = $this->pendingAdded;
                unset($pending[$index]);
                $this->pendingAdded = array_values($pending);

                return;
            }

            if (!in_array($element, $this->pendingRemoved, true)) {
                $this->pendingRemoved[] = $element;
            }

            if (!$association->owning && $this->entityManager !== null) {
                $owningMetadata = $this->entityManager->getClassMetadata($association->targetEntity);
                $owningAssociation = $association->mappedBy !== null
                    ? $owningMetadata->getAssociation($association->mappedBy)
                    : null;

                if ($owningAssociation !== null) {
                    $collection = ReflectionHelper::read($element, $owningAssociation->propertyName);

                    if ($collection instanceof Collection) {
                        $collection->remove($this->owner);
                    }
                }
            }
        }
    }

    /**
     * @param list<object> $list
     */
    private function removeFromPending(array &$list, object $element): void
    {
        $remaining = [];
        foreach ($list as $candidate) {
            if ($candidate !== $element) {
                $remaining[] = $candidate;
            }
        }

        $list = $remaining;
    }
}
