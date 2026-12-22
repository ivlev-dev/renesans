<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Attribute\Entity;
use Renesans\Orm\Attribute\SoftDelete;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Paginator;
use Renesans\Orm\QueryBuilder;
use Renesans\Orm\ServiceEntityRepository;
use Renesans\Orm\SoftDeletableInterface;
use Renesans\Orm\SoftDeletableTrait;

#[Entity(table: 'adv_items', repositoryClass: AdvItemRepository::class)]
class AdvItem implements SoftDeletableInterface
{
    use SoftDeletableTrait;

    #[Column(type: 'int', primary: true, generated: true)]
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids via reflection) */
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $name = '';

    #[Column(type: 'int')]
    private int $score = 0;

    #[Column(type: 'bool')]
    private bool $active = true;

    #[Column(type: 'datetime', nullable: true)]
    #[SoftDelete]
    /** @phpstan-ignore property.unusedType (soft-delete timestamp is hydrated via reflection) */
    private ?DateTimeImmutable $deletedAt = null;

    public function __construct(string $name = '', int $score = 0, bool $active = true)
    {
        $this->name = $name;
        $this->score = $score;
        $this->active = $active;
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

    public function getScore(): int
    {
        return $this->score;
    }

    public function setScore(int $score): void
    {
        $this->score = $score;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): void
    {
        $this->active = $active;
    }
}

final class AdvItemRepository extends ServiceEntityRepository
{
    /**
     * @return list<object>
     */
    public function highScores(int $min): array
    {
        return $this->findBy(['score' => ['>=' => $min]], ['score' => 'DESC']);
    }
}

final class AdvancedFeaturesTest extends TestCase
{
    #[Test]
    public function criteriaOperatorsPaginationAndCustomRepositoryWork(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([AdvItem::class]);
            for ($i = 1; $i <= 25; $i++) {
                $em->persist(new AdvItem('item-' . $i, $i * 4, $i % 2 === 0));
            }
            $em->flush();
            $em->clear();

            $matched = $em->findBy(AdvItem::class, [
                'active' => true,
                'score' => ['>=' => 20, '<=' => 80],
            ], ['score' => 'DESC']);
            self::assertCount(8, $matched);
            self::assertInstanceOf(AdvItem::class, $matched[0]);
            self::assertInstanceOf(AdvItem::class, $matched[7]);
            self::assertSame(80, $matched[0]->getScore());
            self::assertSame(24, $matched[7]->getScore());

            $grouped = $em->findBy(AdvItem::class, [
                'OR' => [
                    ['score' => ['>=' => 96]],
                    ['name' => 'item-1'],
                ],
            ], ['score' => 'ASC']);
            self::assertSame(['item-1', 'item-24', 'item-25'], array_map(
                static function (object $item): string {
                    self::assertInstanceOf(AdvItem::class, $item);

                    return $item->getName();
                },
                $grouped,
            ));

            $page = $em->paginate(
                AdvItem::class,
                ['active' => true],
                page: 2,
                perPage: 10,
                orderBy: ['id' => 'ASC'],
                options: ['path' => '/items', 'query' => ['q' => 'test']],
            );
            self::assertInstanceOf(Paginator::class, $page);
            self::assertSame(12, $page->getTotal());
            self::assertSame(2, $page->getPage());
            self::assertSame(10, $page->getPerPage());
            self::assertSame(2, $page->getLastPage());
            self::assertFalse($page->hasNextPage());
            self::assertTrue($page->hasPreviousPage());
            self::assertCount(2, $page->getItems());
            self::assertSame('/items?q=test&page=1', $page->getPageUrl(1));
            self::assertSame(2, $page->count());

            $repo = $em->getRepository(AdvItem::class);
            self::assertInstanceOf(AdvItemRepository::class, $repo);
            self::assertSame(['item-25', 'item-24'], array_map(
                static function (object $item): string {
                    self::assertInstanceOf(AdvItem::class, $item);

                    return $item->getName();
                },
                $repo->highScores(96),
            ));
            self::assertSame(12, $repo->count(['active' => true]));

            $this->expectException(OrmException::class);
            $em->paginate(AdvItem::class, [], page: 0);
        });
    }

    #[Test]
    public function queryBuilderUpdateAndDeleteReturnAffectedRows(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([AdvItem::class]);
            foreach ([1, 2, 3, 4] as $i) {
                $em->persist(new AdvItem('qb-' . $i, $i * 10, $i % 2 === 0));
            }
            $em->flush();
            $em->clear();

            $updated = (new QueryBuilder($em, AdvItem::class, 'a'))
                ->where('a.active = :active')
                ->setParameter('active', true)
                ->set('score', 77)
                ->update();
            self::assertSame(2, $updated);

            $found = $em->findBy(AdvItem::class, ['score' => 77]);
            self::assertCount(2, $found);

            $deleted = (new QueryBuilder($em, AdvItem::class, 'a'))
                ->whereCriteria(['score' => ['<=' => 40]])
                ->delete();
            self::assertSame(2, $deleted);
            self::assertSame(2, $em->count(AdvItem::class));
        });
    }

    #[Test]
    public function softDeleteHidesRestoresAndBulkDmlIsDocumented(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([AdvItem::class]);
            $item = new AdvItem('soft', 10, true);
            $em->persist($item);
            $em->flush();
            $id = $item->getId();
            self::assertNotNull($id);

            $em->remove($item);
            $em->flush();
            $em->clear();

            self::assertNull($em->find(AdvItem::class, $id));
            self::assertSame([], $em->findBy(AdvItem::class, ['name' => 'soft']));
            self::assertSame(1, $em->count(AdvItem::class, ['name' => 'soft'], ['withDeleted' => true]));

            $deletedItem = $em->findBy(AdvItem::class, ['name' => 'soft'], null, null, null, ['withDeleted' => true]);
            self::assertCount(1, $deletedItem);
            self::assertInstanceOf(AdvItem::class, $deletedItem[0]);
            self::assertTrue($deletedItem[0]->isDeleted());
            $em->restore($deletedItem[0]);
            $em->flush();
            self::assertNotNull($em->find(AdvItem::class, $id));
        });
    }
}
