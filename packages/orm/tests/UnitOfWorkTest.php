<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/Fixtures/RecordingConnection.php';

use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Renesans\Database\ConnectionInterface;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Tests\Fixtures\DeleteNode;
use Renesans\Orm\Tests\Fixtures\FakeConnection;
use Renesans\Orm\Tests\Fixtures\Post;
use Renesans\Orm\Tests\Fixtures\Profile;
use Renesans\Orm\Tests\Fixtures\RecordingConnection;
use Renesans\Orm\Tests\Fixtures\Tag;
use Renesans\Orm\Tests\Fixtures\User;
use Renesans\Orm\UnitOfWork;
use WeakMap;
use WeakReference;

final class UnitOfWorkTest extends TestCase
{
    #[Test]
    public function itOrdersDependentDeletesBeforeReferencedEntities(): void
    {
        $connection = new RecordingConnection(new FakeConnection());
        $em = new EntityManager($connection);
        $parent = $this->registerNode($em, 10);
        $child = $this->registerNode($em, 20, $parent);
        $independent = $this->registerNode($em, 30);

        $em->remove($parent);
        $em->remove($independent);
        $em->remove($child);
        $em->flush();

        self::assertSame([30, 20, 10], $this->deletedIds($connection));
    }

    #[Test]
    public function itOrdersMassDeletesDeterministicallyWithoutQuadraticWork(): void
    {
        $connection = new RecordingConnection(new FakeConnection());
        $em = new EntityManager($connection);
        $count = 4000;
        $nodes = [];

        for ($id = 1; $id <= $count; $id++) {
            $nodes[] = $this->registerNode($em, $id);
        }

        foreach ($nodes as $node) {
            $em->remove($node);
        }

        $startedAt = hrtime(true);
        $em->flush();
        $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;

        self::assertLessThan(
            4.0,
            $elapsedSeconds,
            sprintf('Mass delete of %d entities took %.3fs; ordering is likely superlinear.', $count, $elapsedSeconds),
        );
        self::assertSame(range(1, $count), $this->deletedIds($connection));
    }

    #[Test]
    public function itClearsManyToManySnapshotsOnDetachAndGarbageCollection(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([User::class, Post::class, Tag::class, Profile::class]);
            $user = new User('Alice', 30);
            $tag = new Tag('php');
            $user->getTags()->add($tag);
            $em->persist($user);
            $em->flush();

            $uow = $em->getUnitOfWork();
            $state = (new ReflectionProperty(UnitOfWork::class, 'state'))->getValue($uow);
            $property = new ReflectionProperty(\Renesans\Orm\Internal\UnitOfWorkState::class, 'm2mSnapshots');
            $snapshots = $property->getValue($state);
            self::assertInstanceOf(WeakMap::class, $snapshots);
            self::assertTrue(isset($snapshots[$user]));
            self::assertTrue(isset($snapshots[$tag]));

            $em->detach($user);
            $snapshots = $property->getValue($state);
            self::assertInstanceOf(WeakMap::class, $snapshots);
            self::assertFalse(isset($snapshots[$user]));
            self::assertTrue(isset($snapshots[$tag]));

            $collectedUser = new User('Bob', 25);
            $collectedTag = new Tag('gc');
            $collectedUser->getTags()->add($collectedTag);
            $em->persist($collectedUser);
            $em->flush();

            $snapshots = $property->getValue($state);
            self::assertInstanceOf(WeakMap::class, $snapshots);
            self::assertTrue(isset($snapshots[$collectedUser]));
            $collectedId = spl_object_id($collectedUser);
            $weakUser = WeakReference::create($collectedUser);

            $replacement = new User('Carol', 40);
            $em->persist($replacement);
            $em->flush();
            unset($collectedUser, $collectedTag, $replacement);
            gc_collect_cycles();

            self::assertNull($weakUser->get());
            $snapshots = $property->getValue($state);
            self::assertInstanceOf(WeakMap::class, $snapshots);

            foreach ($snapshots as $owner => $_ownerSnapshots) {
                self::assertNotSame($collectedId, spl_object_id($owner));
            }
        });
    }

    #[Test]
    public function itPrunesDeadIdentityMapEntriesAfterGarbageCollection(): void
    {
        $em = new EntityManager(new FakeConnection());
        $metadata = $em->getClassMetadata(DeleteNode::class);
        $uow = $em->getUnitOfWork();
        $state = (new ReflectionProperty(UnitOfWork::class, 'state'))->getValue($uow);
        $property = new ReflectionProperty(\Renesans\Orm\Internal\UnitOfWorkState::class, 'identityMap');

        for ($batch = 0; $batch < 8; $batch++) {
            for ($index = 0; $index < 100; $index++) {
                $id = $batch * 100 + $index + 1;
                $node = new DeleteNode($id);
                $node->setParent($node);
                $uow->registerManagedWithIdentity(
                    $node,
                    $metadata,
                    ['id' => $id, 'label' => '', 'parent' => null],
                    $em->buildIdentityKey($metadata, ['id' => $id]),
                );
            }

            unset($node);
            gc_collect_cycles();
        }

        $identityMap = $property->getValue($state);
        self::assertIsArray($identityMap);
        self::assertLessThanOrEqual(130, count($identityMap));

        for ($id = 10000; $id < 10030; $id++) {
            $probe = new DeleteNode($id);
            $uow->registerManagedWithIdentity(
                $probe,
                $metadata,
                ['id' => $id, 'label' => '', 'parent' => null],
                $em->buildIdentityKey($metadata, ['id' => $id]),
            );
        }

        $live = new DeleteNode(20000);
        $liveKey = $em->buildIdentityKey($metadata, ['id' => 20000]);
        $uow->registerManagedWithIdentity($live, $metadata, ['id' => 20000, 'label' => '', 'parent' => null], $liveKey);

        $identityMap = $property->getValue($state);
        self::assertIsArray($identityMap);
        self::assertLessThanOrEqual(64, count($identityMap));
        self::assertSame($live, $uow->findByIdentityKey($liveKey));
        self::assertNull($uow->findByIdentityKey($em->buildIdentityKey($metadata, ['id' => 1])));
    }

    private function registerNode(EntityManager $em, int $id, ?DeleteNode $parent = null): DeleteNode
    {
        $metadata = $em->getClassMetadata(DeleteNode::class);
        $node = new DeleteNode($id);
        $node->setParent($parent);
        $em->getUnitOfWork()->registerManagedWithIdentity(
            $node,
            $metadata,
            ['id' => $id, 'label' => '', 'parent' => null],
            $em->buildIdentityKey($metadata, ['id' => $id]),
        );

        return $node;
    }

    /**
     * @return list<int>
     */
    private function deletedIds(ConnectionInterface $connection): array
    {
        self::assertInstanceOf(RecordingConnection::class, $connection);
        $ids = [];

        foreach ($connection->executed as $statement) {
            if (!str_starts_with($statement['sql'], 'DELETE FROM')) {
                continue;
            }

            $ids[] = (int) ($statement['params'][0] ?? 0);
        }

        return $ids;
    }
}
