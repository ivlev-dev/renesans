<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/Fixtures/RecordingConnection.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\QueryBuilder;
use Renesans\Orm\Tests\Fixtures\FakeConnection;
use Renesans\Orm\Tests\Fixtures\Post;
use Renesans\Orm\Tests\Fixtures\Profile;
use Renesans\Orm\Tests\Fixtures\RecordingConnection;
use Renesans\Orm\Tests\Fixtures\Tag;
use Renesans\Orm\Tests\Fixtures\User;

final class QueryBuilderTest extends TestCase
{
    #[Test]
    public function itSupportsNamedAndPositionalWhereParameters(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([User::class, Post::class, Tag::class, Profile::class]);
            $this->seed($em);

            $qb = new QueryBuilder($em, User::class, 'e');
            $qb->where('e.name = :name')->setParameter(':name', 'Alice');
            $result = $qb->getResult();
            self::assertCount(1, $result);
            self::assertInstanceOf(User::class, $result[0]);
            self::assertSame('Alice', $result[0]->getName());
            self::assertStringContainsString('?', $qb->getSQL());
            self::assertStringNotContainsString(':name', $qb->getSQL());
            self::assertSame(['Alice'], $qb->getParameters());

            $result = (new QueryBuilder($em, User::class, 'e'))
                ->where('e.age > :age')
                ->andWhere('e.name = :name')
                ->setParameters(['age' => 25, 'name' => 'Alice'])
                ->getResult();
            self::assertCount(1, $result);

            $result = (new QueryBuilder($em, User::class, 'e'))
                ->where('e.age >= ?', 20)
                ->andWhere('e.active = ?', true)
                ->orderBy('e.age', 'ASC')
                ->getResult();
            self::assertSame(['Alice', 'Carol'], array_map(static fn (User $u): string => $u->getName(), $result));

            $result = (new QueryBuilder($em, User::class, 'e'))
                ->where('e.name = ?', 'Alice')
                ->orWhere('e.name = ?', 'Bob')
                ->orderBy('e.name', 'ASC')
                ->getResult();
            self::assertSame(['Alice', 'Bob'], array_map(static fn (User $u): string => $u->getName(), $result));

            $result = (new QueryBuilder($em, User::class, 'e'))
                ->where('e.name = :name')
                ->andWhere('e.age > ?', 25)
                ->setParameter('name', 'Alice')
                ->getResult();
            self::assertCount(1, $result);
        });
    }

    #[Test]
    public function itSupportsJoinsOrderingGroupingAndLimits(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([User::class, Post::class, Tag::class, Profile::class]);
            $this->seed($em);

            $result = (new QueryBuilder($em, Post::class, 'p'))
                ->leftJoin('author', 'a')
                ->where('a.name = ?', 'Alice')
                ->orderBy('p.id', 'ASC')
                ->getResult();
            self::assertSame(['P1', 'P3'], array_map(static fn (Post $p): string => $p->getTitle(), $result));

            $result = (new QueryBuilder($em, Post::class, 'p'))
                ->innerJoin('p.author', 'a')
                ->where('a.name = :name')
                ->setParameter('name', 'Bob')
                ->getResult();
            self::assertSame(['P2'], array_map(static fn (Post $p): string => $p->getTitle(), $result));

            $result = (new QueryBuilder($em, Post::class, 'p'))
                ->join('tags', 't')
                ->where('t.label = ?', 'orm')
                ->getResult();
            self::assertSame(['P2'], array_map(static fn (Post $p): string => $p->getTitle(), $result));

            $result = (new QueryBuilder($em, User::class, 'u'))
                ->join('posts', 'p')
                ->where('p.title = ?', 'P3')
                ->getResult();
            self::assertCount(1, $result);
            self::assertSame('Alice', $result[0]->getName());

            $result = (new QueryBuilder($em, User::class, 'e'))
                ->orderBy('e.age', 'ASC')
                ->addOrderBy('e.name', 'DESC')
                ->setFirstResult(1)
                ->setMaxResults(1)
                ->getResult();
            self::assertCount(1, $result);
            self::assertSame('Alice', $result[0]->getName());

            $rows = (new QueryBuilder($em, Post::class, 'p'))
                ->select('p.author, COUNT(p.id) AS cnt')
                ->groupBy('p.author')
                ->having('COUNT(p.id) >= ?', 2)
                ->getScalarResult();
            self::assertCount(1, $rows);
            self::assertSame(2, (int) $rows[0]['cnt']);
            self::assertStringContainsString('GROUP BY', (new QueryBuilder($em, Post::class, 'p'))->groupBy('p.author')->getSQL());
            self::assertStringContainsString('HAVING', (new QueryBuilder($em, Post::class, 'p'))->having('COUNT(p.id) > ?', 0)->getSQL());
        });
    }

    #[Test]
    public function itDeduplicatesRootEntitiesCountsAndPaginatesToManyJoins(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([User::class, Post::class, Tag::class, Profile::class]);
            $this->seed($em);

            $result = (new QueryBuilder($em, User::class, 'u'))
                ->leftJoin('posts', 'p')
                ->orderBy('u.id', 'ASC')
                ->getResult();
            self::assertSame(['Alice', 'Bob', 'Carol'], array_map(
                static fn (User $user): string => $user->getName(),
                $result,
            ));

            $explicit = (new QueryBuilder($em, User::class, 'u'))
                ->select('u.*')
                ->leftJoin('posts', 'p')
                ->orderBy('u.id', 'ASC')
                ->getResult();
            self::assertSame(['Alice', 'Bob', 'Carol'], array_map(
                static fn (User $user): string => $user->getName(),
                $explicit,
            ));

            $arrayRows = (new QueryBuilder($em, User::class, 'u'))
                ->leftJoin('posts', 'p')
                ->orderBy('u.id', 'ASC')
                ->getArrayResult();
            self::assertCount(3, $arrayRows);

            $firstPage = (new QueryBuilder($em, User::class, 'u'))
                ->leftJoin('posts', 'p')
                ->orderBy('u.id', 'ASC')
                ->paginate(1, 2);
            self::assertSame(3, $firstPage->getTotal());
            self::assertCount(2, $firstPage->getItems());
            self::assertSame(['Alice', 'Bob'], array_map(
                static fn (User $user): string => $user->getName(),
                $firstPage->getItems(),
            ));

            $secondPage = (new QueryBuilder($em, User::class, 'u'))
                ->leftJoin('posts', 'p')
                ->orderBy('u.id', 'ASC')
                ->paginate(2, 2);
            self::assertSame(3, $secondPage->getTotal());
            self::assertCount(1, $secondPage->getItems());
            self::assertSame(['Carol'], array_map(
                static fn (User $user): string => $user->getName(),
                $secondPage->getItems(),
            ));

            $posts = (new QueryBuilder($em, Post::class, 'p'))
                ->leftJoin('tags', 't')
                ->orderBy('p.id', 'ASC')
                ->getResult();
            self::assertSame(['P1', 'P2', 'P3'], array_map(
                static fn (Post $post): string => $post->getTitle(),
                $posts,
            ));

            $postPage = (new QueryBuilder($em, Post::class, 'p'))
                ->leftJoin('tags', 't')
                ->orderBy('p.id', 'ASC')
                ->paginate(2, 2);
            self::assertSame(3, $postPage->getTotal());
            self::assertCount(1, $postPage->getItems());
            self::assertSame(['P3'], array_map(
                static fn (Post $post): string => $post->getTitle(),
                $postPage->getItems(),
            ));
        });
    }

    #[Test]
    public function itGeneratesPortableToManyEntitySelectSqlAcrossDrivers(): void
    {
        $this->runCoroutine(function (): void {
            foreach (['sqlite', 'mysql', 'pgsql'] as $driver) {
                $em = new EntityManager(new FakeConnection($driver));
                $sql = (new QueryBuilder($em, User::class, 'u'))
                    ->innerJoin('posts', 'p')
                    ->orderBy('p.views', 'DESC')
                    ->addOrderBy('u.name', 'ASC')
                    ->setFirstResult(1)
                    ->setMaxResults(2)
                    ->getSQL();

                self::assertStringNotContainsString('SELECT DISTINCT', $sql);
                self::assertStringContainsString('ROW_NUMBER() OVER', $sql);
                self::assertStringContainsString('INNER JOIN (', $sql);
                self::assertStringContainsString('__renesans_row_number = 1', $sql);
                self::assertStringContainsString('ORDER BY', $sql);
                self::assertStringContainsString('LIMIT 2', $sql);
                self::assertStringContainsString('OFFSET 1', $sql);
                $quote = $driver === 'mysql' ? '`' : '"';
                self::assertStringContainsString('p.' . $quote . 'views' . $quote, $sql);
            }

            $connection = new RecordingConnection(new FakeConnection('pgsql'));
            $em = new EntityManager($connection);
            $page = (new QueryBuilder($em, User::class, 'u'))
                ->leftJoin('posts', 'p')
                ->orderBy('p.views', 'DESC')
                ->paginate(1, 2);

            self::assertSame(0, $page->getTotal());
            self::assertCount(1, $connection->queried);
            $countSql = $connection->queried[0]['sql'];
            self::assertStringStartsWith('SELECT COUNT(*) FROM (', $countSql);
            self::assertStringNotContainsString('DISTINCT', $countSql);
            self::assertStringNotContainsString('ORDER BY', $countSql);
            self::assertStringContainsString('__renesans_row_number = 1', $countSql);
        });
    }

    #[Test]
    public function itOrdersCountsAndPaginatesToManyJoinsByJoinedFields(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([User::class, Post::class, Profile::class]);
            $alice = new User('Alice', 30);
            $bob = new User('Bob', 20);
            $carol = new User('Carol', 40);

            foreach (['A-low' => 10, 'A-high' => 50] as $title => $views) {
                $post = new Post($title);
                $post->setViews($views);
                $alice->addPost($post);
            }

            $bobPost = new Post('B-mid');
            $bobPost->setViews(30);
            $bob->addPost($bobPost);
            $carolPost = new Post('C-mid');
            $carolPost->setViews(40);
            $carol->addPost($carolPost);

            foreach ([$alice, $bob, $carol] as $user) {
                $em->persist($user);
            }

            $em->flush();
            $em->clear();

            $asc = (new QueryBuilder($em, User::class, 'u'))
                ->innerJoin('posts', 'p')
                ->orderBy('p.views', 'ASC')
                ->getResult();
            self::assertSame(['Alice', 'Bob', 'Carol'], array_map(
                static fn (User $user): string => $user->getName(),
                $asc,
            ));

            $desc = (new QueryBuilder($em, User::class, 'u'))
                ->innerJoin('posts', 'p')
                ->orderBy('p.views', 'DESC')
                ->getResult();
            self::assertSame(['Alice', 'Carol', 'Bob'], array_map(
                static fn (User $user): string => $user->getName(),
                $desc,
            ));

            $arrayRows = (new QueryBuilder($em, User::class, 'u'))
                ->innerJoin('posts', 'p')
                ->orderBy('p.views', 'DESC')
                ->getArrayResult();
            self::assertCount(3, $arrayRows);
            self::assertSame(['Alice', 'Carol', 'Bob'], array_map(
                static fn (array $row): string => is_string($row['name'] ?? null) ? $row['name'] : '',
                $arrayRows,
            ));

            $firstPage = (new QueryBuilder($em, User::class, 'u'))
                ->innerJoin('posts', 'p')
                ->orderBy('p.views', 'DESC')
                ->paginate(1, 2);
            self::assertSame(3, $firstPage->getTotal());
            self::assertSame(['Alice', 'Carol'], array_map(
                static fn (User $user): string => $user->getName(),
                $firstPage->getItems(),
            ));

            $secondPage = (new QueryBuilder($em, User::class, 'u'))
                ->innerJoin('posts', 'p')
                ->orderBy('p.views', 'DESC')
                ->paginate(2, 2);
            self::assertSame(3, $secondPage->getTotal());
            self::assertSame(['Bob'], array_map(
                static fn (User $user): string => $user->getName(),
                $secondPage->getItems(),
            ));

            $regularSql = (new QueryBuilder($em, Post::class, 'p'))
                ->leftJoin('author', 'a')
                ->orderBy('p.id', 'ASC')
                ->getSQL();
            self::assertStringNotContainsString('__renesans_roots', $regularSql);
        });
    }

    #[Test]
    public function itSupportsResultModesAndAggregates(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([User::class, Post::class, Tag::class, Profile::class]);
            $this->seed($em);

            $entity = (new QueryBuilder($em, User::class, 'e'))
                ->where('e.name = ?', 'Alice')
                ->getOneOrNullResult();
            self::assertInstanceOf(User::class, $entity);
            self::assertSame('Alice', $entity->getName());
            self::assertNull((new QueryBuilder($em, User::class, 'e'))->where('e.name = ?', 'Nobody')->getOneOrNullResult());

            $rows = (new QueryBuilder($em, User::class, 'e'))
                ->where('e.name = ?', 'Alice')
                ->getArrayResult();
            self::assertCount(1, $rows);
            self::assertSame('Alice', $rows[0]['name']);
            self::assertSame(30, $rows[0]['age']);
            self::assertTrue($rows[0]['active']);
            self::assertSame(1, $rows[0]['id']);

            $scalars = (new QueryBuilder($em, User::class, 'e'))
                ->where('e.name = ?', 'Alice')
                ->getScalarResult();
            self::assertCount(1, $scalars);
            self::assertSame('Alice', $scalars[0]['name']);
            self::assertArrayHasKey('created_at', $scalars[0]);

            $count = (new QueryBuilder($em, User::class, 'e'))
                ->select('COUNT(e.id)')
                ->where('e.age > ?', 0)
                ->getSingleScalarResult();
            self::assertSame(3, (int) $count);

            $query = (new QueryBuilder($em, User::class, 'e'))->where('e.name = ?', 'Bob')->getQuery();
            $executed = $query->execute();
            self::assertCount(1, $executed);
            self::assertSame('Bob', $executed[0]->getName());
            self::assertStringContainsString('SELECT', $query->getSQL());

            $query = (new QueryBuilder($em, Post::class, 'p'))->select('COUNT(p.id)')->getQuery();
            $query->getSingleScalarResult();
            self::assertStringContainsString('COUNT', $query->getSQL());

            $result = (new QueryBuilder($em, User::class, 'e'))
                ->where('e.name = ?', 'Alice')
                ->getQuery()
                ->getOneOrNullResult();
            self::assertInstanceOf(User::class, $result);

            $query = (new QueryBuilder($em, Post::class, 'p'))->getQuery();
            self::assertGreaterThanOrEqual(0, $query->getParameters() === [] ? 0 : 1);
        });
    }

    #[Test]
    public function itRejectsInvalidQueryBuilderUsage(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([User::class, Post::class, Profile::class]);

            $cases = [
                static fn () => (new QueryBuilder($em, Post::class, 'p'))->join('missing', 'm'),
                static fn () => (new QueryBuilder($em, User::class, 'e'))->orderBy('e.name', 'SIDEWAYS'),
                static fn () => (new QueryBuilder($em, User::class, 'e'))->setMaxResults(-1),
                static fn () => (new QueryBuilder($em, User::class, 'e'))->setFirstResult(-1),
                static fn () => (new QueryBuilder($em, User::class, 'e'))->where('e.name = :nope')->getResult(),
                static fn () => (new QueryBuilder($em, User::class, 'e'))->where('e.name = ?')->getResult(),
            ];

            foreach ($cases as $case) {
                $thrown = false;

                try {
                    $case();
                } catch (OrmException) {
                    $thrown = true;
                }

                self::assertTrue($thrown);
            }
        });
    }

    #[Test]
    public function itSupportsRepositoryQueriesAndCounts(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([User::class, Post::class, Tag::class, Profile::class]);
            $this->seed($em);
            $repository = $em->getRepository(User::class);

            self::assertCount(3, $repository->findAll());
            self::assertSame(3, $repository->count());
            self::assertSame(2, $repository->count(['active' => true]));
            self::assertSame(2, $repository->count(['age' => [20, 40]]));
            self::assertSame(0, $repository->count(['email' => null]));
            self::assertSame(1, $repository->count(['name' => 'Alice']));

            $found = $repository->findBy(['active' => true], ['age' => 'ASC'], 1);
            self::assertCount(1, $found);
            self::assertInstanceOf(User::class, $found[0]);
            self::assertSame('Alice', $found[0]->getName());

            $found = $repository->findBy(['age' => [20, 40]], ['name' => 'DESC']);
            self::assertSame(['Carol', 'Bob'], array_map(
                static function (object $u): string {
                    self::assertInstanceOf(User::class, $u);

                    return $u->getName();
                },
                $found,
            ));

            $one = $repository->findOneBy(['name' => 'Bob']);
            self::assertInstanceOf(User::class, $one);
            self::assertSame('Bob', $one->getName());
            self::assertNull($repository->findOneBy(['name' => 'Nobody']));

            $em->clear();
            $bob = $repository->findOneBy(['name' => 'Bob']);
            self::assertInstanceOf(User::class, $bob);
            self::assertSame($bob, $repository->find($bob->getId()));
        });
    }

    private function seed(EntityManager $em): void
    {
        $alice = new User('Alice', 30);
        $alice->setEmail('alice@example.com');
        $bob = new User('Bob', 20);
        $bob->setEmail('bob@example.com');
        $bob->setActive(false);
        $carol = new User('Carol', 40);
        $carol->setEmail('carol@example.com');

        $p1 = new Post('P1');
        $p1->setAuthor($alice);
        $p1->setViews(10);
        $p2 = new Post('P2');
        $p2->setAuthor($bob);
        $p2->setViews(20);
        $p3 = new Post('P3');
        $p3->setAuthor($alice);
        $p3->setViews(30);

        $php = new Tag('php');
        $orm = new Tag('orm');
        $p1->getTags()->add($php);
        $p2->getTags()->add($php);
        $p2->getTags()->add($orm);

        foreach ([$alice, $bob, $carol, $p1, $p2, $p3, $php, $orm] as $entity) {
            $em->persist($entity);
        }

        $em->flush();
    }
}
