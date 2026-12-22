<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Exception\EntityNotFoundException;
use Renesans\Orm\Exception\OptimisticLockException;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Tests\Fixtures\CompositeKey;
use Renesans\Orm\Tests\Fixtures\CountingConnection;
use Renesans\Orm\Tests\Fixtures\Post;
use Renesans\Orm\Tests\Fixtures\Profile;
use Renesans\Orm\Tests\Fixtures\User;

final class EntityManagerCrudTest extends TestCase
{
    #[Test]
    public function itPersistsFindsAndHydratesEntityWithIdentityMap(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([User::class, Profile::class]);

            $user = new User('Alice', 30);
            $user->setEmail('alice@example.com');
            $user->setMeta(['role' => 'admin', 'flags' => [1, 2]]);
            $user->setCreatedAt(new DateTimeImmutable('2024-05-06 07:08:09'));

            $em->persist($user);
            self::assertTrue($em->contains($user));
            $em->flush();

            self::assertSame(1, $user->getId());
            self::assertTrue($em->contains($user));
            self::assertSame($user, $em->find(User::class, 1));
            self::assertSame($user, $em->find(User::class, '1'));
            self::assertNull($em->find(User::class, 999));

            $em->clear();
            self::assertFalse($em->contains($user));

            $loaded = $em->find(User::class, 1);
            self::assertInstanceOf(User::class, $loaded);
            self::assertNotSame($user, $loaded);
            self::assertSame($loaded, $em->find(User::class, 1));
            self::assertSame('Alice', $loaded->getName());
            self::assertSame('alice@example.com', $loaded->getEmail());
            self::assertSame(30, $loaded->getAge());
            self::assertTrue($loaded->isActive());
            self::assertSame(['role' => 'admin', 'flags' => [1, 2]], $loaded->getMeta());
            $createdAt = $loaded->getCreatedAt();
            self::assertInstanceOf(DateTimeImmutable::class, $createdAt);
            self::assertSame('2024-05-06 07:08:09', $createdAt->format('Y-m-d H:i:s'));

            $posts = $em->findAll(User::class);
            self::assertCount(1, $posts);
            self::assertSame($loaded, $posts[0]);

            $byName = $em->findBy(User::class, ['name' => 'Alice']);
            self::assertCount(1, $byName);
            self::assertSame($loaded, $byName[0]);
            self::assertSame($loaded, $em->findOneBy(User::class, ['name' => 'Alice']));
            self::assertNull($em->findOneBy(User::class, ['name' => 'Nobody']));
            self::assertSame([], $em->findBy(User::class, ['age' => [10, 20]]));
            self::assertCount(1, $em->findBy(User::class, ['age' => [30, 40]]));
        });
    }

    #[Test]
    public function itUpdatesOnlyChangedFieldsAndSkipsNoOpFlush(): void
    {
        $this->runCoroutine(function (): void {
            $inner = $this->sqliteConnection();
            $counting = new CountingConnection($inner);
            $em = $this->createManager([User::class, Profile::class], $counting);

            $user = new User('Alice', 30);
            $user->setEmail('alice@example.com');
            $em->persist($user);
            $em->flush();
            $id = $user->getId();
            self::assertNotNull($id);

            $counting->reset();
            $em->flush();
            self::assertSame(0, $counting->queryCount);
            self::assertSame(0, $counting->executeCount);

            $counting->reset();
            $user->setName('Alicia');
            $em->flush();
            self::assertSame(1, $counting->executeCount);
            self::assertSame(0, $counting->queryCount);
            $sql = $counting->statements[0];
            self::assertStringStartsWith('UPDATE', $sql);
            self::assertStringContainsString('"name" = ?', $sql);
            self::assertStringNotContainsString('"age" = ?', $sql);
            self::assertStringNotContainsString('"email" = ?', $sql);

            $counting->reset();
            $em->flush();
            self::assertSame(0, $counting->executeCount);
            self::assertSame(0, $counting->queryCount);

            $em->clear();
            $loaded = $em->find(User::class, $id);
            self::assertInstanceOf(User::class, $loaded);
            self::assertSame('Alicia', $loaded->getName());
            self::assertSame('alice@example.com', $loaded->getEmail());
            self::assertSame(30, $loaded->getAge());
        });
    }

    #[Test]
    public function itRemovesEntityAndDetachesRefreshesAndClears(): void
    {
        $this->runCoroutine(function (): void {
            $conn = $this->sqliteConnection();
            $em = $this->createManager([User::class, Profile::class], $conn);

            $user = new User('Alice', 30);
            $em->persist($user);
            $em->flush();
            $id = $user->getId();
            self::assertNotNull($id);

            $em->detach($user);
            self::assertFalse($em->contains($user));
            $loaded = $em->find(User::class, $id);
            self::assertInstanceOf(User::class, $loaded);
            self::assertNotSame($user, $loaded);

            $conn->execute('UPDATE users SET name = ?, age = ? WHERE id = ?', ['Raw', 44, $id]);
            $em->refresh($loaded);
            self::assertSame('Raw', $loaded->getName());
            self::assertSame(44, $loaded->getAge());

            $em->clear();
            self::assertFalse($em->contains($loaded));
            self::assertNotSame($loaded, $em->find(User::class, $id));

            $fresh = $em->find(User::class, $id);
            self::assertInstanceOf(User::class, $fresh);
            $em->remove($fresh);
            $em->flush();
            self::assertFalse($em->contains($fresh));
            self::assertNull($em->find(User::class, $id));

            $missing = new User('Ghost', 1);
            try {
                $em->refresh($missing);
                self::fail('Expected OrmException');
            } catch (OrmException) {
            }

            try {
                $em->refresh($this->makeDetachedUserWithoutId($em));
                self::fail('Expected OrmException');
            } catch (OrmException) {
            }
        });
    }

    #[Test]
    public function itHandlesCompositePrimaryKeys(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([CompositeKey::class]);

            $key = new CompositeKey('tenant-a', 7, 'initial');
            $em->persist($key);
            $em->flush();
            self::assertTrue($em->contains($key));

            self::assertSame($key, $em->find(CompositeKey::class, ['tenant' => 'tenant-a', 'code' => 7]));
            self::assertSame($key, $em->find(CompositeKey::class, ['tenant-a', 7]));
            self::assertNull($em->find(CompositeKey::class, ['tenant-a', 8]));

            $key->setValue('updated');
            $em->flush();
            $em->clear();

            $loaded = $em->find(CompositeKey::class, ['tenant' => 'tenant-a', 'code' => 7]);
            self::assertInstanceOf(CompositeKey::class, $loaded);
            self::assertSame('updated', $loaded->getValue());
            self::assertSame('tenant-a', $loaded->getTenant());
            self::assertSame(7, $loaded->getCode());

            $loaded->setValue('removed');
            $em->remove($loaded);
            $em->flush();
            self::assertNull($em->find(CompositeKey::class, ['tenant-a', 7]));

            try {
                $em->find(CompositeKey::class, 42);
                self::fail('Expected OrmException for scalar composite id');
            } catch (OrmException) {
            }

            try {
                $em->find(CompositeKey::class, ['only-one']);
                self::fail('Expected OrmException for invalid composite id');
            } catch (OrmException) {
            }
        });
    }

    #[Test]
    public function itEnforcesOptimisticLockingWithVersionField(): void
    {
        $this->runCoroutine(function (): void {
            $conn = $this->sqliteConnection();
            $em1 = $this->createManager([Post::class], $conn);
            $em2 = new EntityManager($conn);

            $post = new Post('Initial');
            $em1->persist($post);
            $em1->flush();
            $id = $post->getId();
            self::assertNotNull($id);
            self::assertSame(0, $post->getVersion());

            $em1->clear();
            $em2->clear();

            $a = $em1->find(Post::class, $id);
            $b = $em2->find(Post::class, $id);
            self::assertInstanceOf(Post::class, $a);
            self::assertInstanceOf(Post::class, $b);
            self::assertNotSame($a, $b);

            $a->setTitle('Updated A');
            $em1->flush();
            self::assertSame(1, $a->getVersion());

            $b->setTitle('Updated B');
            $thrown = false;

            try {
                $em2->flush();
            } catch (OptimisticLockException) {
                $thrown = true;
            }

            self::assertTrue($thrown);
            self::assertSame(0, $b->getVersion());

            $a->setBody('Body changed');
            $em1->flush();
            self::assertSame(2, $a->getVersion());

            $em2->clear();
            $fresh = $em2->find(Post::class, $id);
            self::assertInstanceOf(Post::class, $fresh);
            self::assertSame('Updated A', $fresh->getTitle());
            self::assertSame('Body changed', $fresh->getBody());
            self::assertSame(2, $fresh->getVersion());
        });
    }

    #[Test]
    public function itProvidesTransactionsAndMetadataAccessors(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([User::class, Profile::class]);

            self::assertSame('users', $em->getClassMetadata(User::class)->tableName);
            self::assertSame($em->getMetadataFactory(), $em->getMetadataFactory());
            self::assertSame($em->getEventManager(), $em->getEventManager());
            self::assertSame($em->getUnitOfWork(), $em->getUnitOfWork());
            self::assertSame($em, $em->getRepository(User::class)->getEntityManager());
            self::assertSame(User::class, $em->getRepository(User::class)->getClassName());
            self::assertSame($em->getRepository(User::class), $em->getRepository(User::class));

            $result = $em->transaction(function (EntityManager $manager) use ($em): string {
                self::assertSame($em, $manager);
                $user = new User('TxUser', 22);
                $manager->persist($user);
                $manager->flush();

                return 'committed';
            });

            self::assertSame('committed', $result);
            self::assertNotNull($em->findOneBy(User::class, ['name' => 'TxUser']));

            $wrapped = $em->wrapInTransaction(function (EntityManager $manager): int {
                $user = $manager->findOneBy(User::class, ['name' => 'TxUser']);
                self::assertInstanceOf(User::class, $user);
                $user->setAge(23);
                $manager->flush();

                return 123;
            });

            self::assertSame(123, $wrapped);
            $em->clear();
            $txUser = $em->findOneBy(User::class, ['name' => 'TxUser']);
            self::assertInstanceOf(User::class, $txUser);
            self::assertSame(23, $txUser->getAge());
        });
    }

    private function makeDetachedUserWithoutId(EntityManager $em): User
    {
        return new User('NoId', 5);
    }
}
