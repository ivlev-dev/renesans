<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Attribute\Entity;
use Renesans\Orm\Attribute\SoftDelete;
use Renesans\Orm\EntityManager;
use Renesans\Orm\QueryBuilder;
use Renesans\Orm\SoftDeletableInterface;
use Renesans\Orm\Tests\Fixtures\FakeConnection;

#[Entity(table: 'soft_delete_columns')]
class SoftDeleteColumnEntity implements SoftDeletableInterface
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $name = '';

    #[Column(type: 'datetime', nullable: true, name: 'order')]
    #[SoftDelete]
    private ?DateTimeImmutable $removedAt = null;

    public function __construct(string $name = '')
    {
        $this->name = $name;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getDeletedAt(): ?DateTimeImmutable
    {
        return $this->removedAt;
    }

    public function setDeletedAt(?DateTimeImmutable $deletedAt): void
    {
        $this->removedAt = $deletedAt;
    }

    public function isDeleted(): bool
    {
        return $this->removedAt !== null;
    }
}

final class SoftDeleteQueryBuilderTest extends TestCase
{
    #[Test]
    public function itQuotesAndMapsSoftDeleteColumnAcrossDrivers(): void
    {
        $this->runCoroutine(function (): void {
            foreach (['sqlite' => '"order"', 'pgsql' => '"order"', 'mysql' => '`order`'] as $driver => $quoted) {
                $em = new EntityManager(new FakeConnection($driver));
                $sql = (new QueryBuilder($em, SoftDeleteColumnEntity::class, 'item'))->getSQL();
                self::assertStringContainsString('item.' . $quoted . ' IS NULL', $sql);
                self::assertStringNotContainsString('removedAt', $sql);

                $onlyDeleted = (new QueryBuilder($em, SoftDeleteColumnEntity::class, 'item'))
                    ->onlyDeleted()
                    ->getSQL();
                self::assertStringContainsString('item.' . $quoted . ' IS NOT NULL', $onlyDeleted);

                $withDeleted = (new QueryBuilder($em, SoftDeleteColumnEntity::class, 'item'))
                    ->withDeleted()
                    ->getSQL();
                self::assertStringNotContainsString($quoted . ' IS NULL', $withDeleted);
            }
        });
    }

    #[Test]
    public function itFiltersSoftDeletedRowsByMappedColumnInQueryBuilderAndBulkDml(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([SoftDeleteColumnEntity::class]);
            $first = new SoftDeleteColumnEntity('first');
            $second = new SoftDeleteColumnEntity('second');
            $em->persist($first);
            $em->persist($second);
            $em->flush();
            $firstId = $first->getId();
            $secondId = $second->getId();
            self::assertNotNull($firstId);
            self::assertNotNull($secondId);

            $em->remove($first);
            $em->flush();
            $em->clear();

            $alive = (new QueryBuilder($em, SoftDeleteColumnEntity::class, 'item'))
                ->orderBy('item.id', 'ASC')
                ->getResult();
            self::assertCount(1, $alive);
            self::assertInstanceOf(SoftDeleteColumnEntity::class, $alive[0]);
            self::assertSame('second', $alive[0]->getName());

            $all = (new QueryBuilder($em, SoftDeleteColumnEntity::class, 'item'))
                ->withDeleted()
                ->orderBy('item.id', 'ASC')
                ->getResult();
            self::assertCount(2, $all);

            $deleted = (new QueryBuilder($em, SoftDeleteColumnEntity::class, 'item'))
                ->onlyDeleted()
                ->getResult();
            self::assertCount(1, $deleted);
            self::assertInstanceOf(SoftDeleteColumnEntity::class, $deleted[0]);
            self::assertSame($firstId, $deleted[0]->getId());

            $updated = (new QueryBuilder($em, SoftDeleteColumnEntity::class, 'item'))
                ->set('name', 'updated')
                ->update();
            self::assertSame(1, $updated);
            $em->clear();

            $deletedEntity = $em->find(SoftDeleteColumnEntity::class, $firstId, ['withDeleted' => true]);
            self::assertInstanceOf(SoftDeleteColumnEntity::class, $deletedEntity);
            self::assertSame('first', $deletedEntity->getName());

            $updatedEntity = $em->find(SoftDeleteColumnEntity::class, $secondId);
            self::assertInstanceOf(SoftDeleteColumnEntity::class, $updatedEntity);
            self::assertSame('updated', $updatedEntity->getName());

            $deletedRows = (new QueryBuilder($em, SoftDeleteColumnEntity::class, 'item'))->delete();
            self::assertSame(1, $deletedRows);
            self::assertSame(
                1,
                $em->count(SoftDeleteColumnEntity::class, [], ['withDeleted' => true]),
            );
        });
    }
}
