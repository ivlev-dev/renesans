<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/Fixtures/RecordingConnection.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Orm\Collection\PersistentCollection;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Exception\OptimisticLockException;
use Renesans\Orm\Tests\Fixtures\Comment;
use Renesans\Orm\Tests\Fixtures\DeleteNode;
use Renesans\Orm\Tests\Fixtures\Post;
use Renesans\Orm\Tests\Fixtures\Profile;
use Renesans\Orm\Tests\Fixtures\RecordingConnection;
use Renesans\Orm\Tests\Fixtures\Tag;
use Renesans\Orm\Tests\Fixtures\User;

/**
 * Focused regression coverage for the collaborators extracted from
 * EntityManager and UnitOfWork (hydration, collections, proxies, change
 * sets, batched inserts, joins, cascades and optimistic locking).
 */
final class CollaboratorsBehaviorTest extends TestCase
{
    #[Test]
    public function itComputesOnlyDirtyColumnsAndClearsChangesAfterFlush(): void
    {
        $this->runCoroutine(function (): void {
            $connection = new RecordingConnection($this->sqliteConnection());
            $em = $this->createManager(
                [User::class, Post::class, Comment::class, Profile::class, Tag::class],
                $connection,
            );

            $user = new User('Alice', 30);
            $em->persist($user);
            $em->flush();
            $id = $user->getId();
            self::assertNotNull($id);

            $em->clear();
            $loaded = $em->find(User::class, $id);
            self::assertInstanceOf(User::class, $loaded);
            $uow = $em->getUnitOfWork();

            $uow->computeChangeSets();
            self::assertFalse($uow->hasChanges());
            self::assertSame([], $uow->computeChangeSet($loaded));

            $loaded->setAge(31);
            $uow->computeChangeSets();
            self::assertTrue($uow->hasChanges());
            $record = $uow->computeChangeSet($loaded);

            self::assertSame(['age' => 31], $record);
            self::assertSame('age', array_key_first($record));

            $loaded->setName('Alicia');
            $record = $uow->computeChangeSet($loaded);
            self::assertSame(['name' => 'Alicia', 'age' => 31], $record);

            $connection->reset();
            $em->flush();

            self::assertCount(1, $connection->executed);
            self::assertStringStartsWith('UPDATE ', $connection->executed[0]['sql']);
            self::assertSame(['Alicia', 31], array_slice($connection->executed[0]['params'], 0, 2));
            self::assertFalse($uow->hasChanges());
            self::assertSame([], $uow->computeChangeSet($loaded));

            $loaded->setName('Alicia');
            self::assertSame([], $uow->computeChangeSet($loaded));
        });
    }

    #[Test]
    public function itInsertsIndependentEntitiesWithOneMultiRowStatement(): void
    {
        $this->runCoroutine(function (): void {
            $connection = new RecordingConnection($this->sqliteConnection());
            $em = $this->createManager([DeleteNode::class], $connection);

            $em->persist(new DeleteNode(1, 'First'));
            $em->persist(new DeleteNode(2, 'Second'));
            $connection->reset();
            $em->flush();

            $inserts = array_values(array_filter(
                $connection->executed,
                static fn (array $statement): bool => str_starts_with($statement['sql'], 'INSERT INTO'),
            ));

            self::assertCount(1, $inserts);
            self::assertStringContainsString('), (', $inserts[0]['sql']);
            self::assertSame(2, $em->count(DeleteNode::class));
        });
    }

    #[Test]
    public function itHydratesEmbeddedCollectionsAndInitializesLazyProxy(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([User::class, Post::class, Comment::class, Profile::class, Tag::class]);

            $user = new User('Bob', 25);
            $post = new Post('Post');
            $user->addPost($post);
            $tag = new Tag('php');
            $user->getTags()->add($tag);
            $em->persist($user);
            $em->flush();
            $userId = $user->getId();
            self::assertNotNull($userId);

            $em->clear();
            $loaded = $em->find(User::class, $userId);
            self::assertInstanceOf(User::class, $loaded);
            self::assertSame('Bob', $loaded->getName());

            $posts = $loaded->getPosts();
            self::assertInstanceOf(PersistentCollection::class, $posts);
            self::assertFalse($posts->isInitialized());
            self::assertCount(1, $posts);
            self::assertTrue($posts->isInitialized());
            self::assertSame($loaded, $posts->first()?->getAuthor());

            $tags = $loaded->getTags();
            self::assertInstanceOf(PersistentCollection::class, $tags);
            self::assertSame(['php'], $tags->map(static fn (Tag $item): string => $item->getLabel()));

            $em->clear();
            $reference = $em->getReference(User::class, $userId);
            self::assertInstanceOf(User::class, $reference);
            self::assertSame($userId, $reference->getId());
            self::assertSame('Bob', $reference->getName());
        });
    }

    #[Test]
    public function itSynchronizesManyToManyJoinRowsAndCascadesOrphanRemoval(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([User::class, Post::class, Comment::class, Profile::class, Tag::class]);

            $user = new User('Carol', 28);
            $post = new Post('With comments');
            $comment = new Comment('first');
            $post->addComment($comment);
            $user->addPost($post);
            $user->getTags()->add(new Tag('orm'));
            $em->persist($user);
            $em->flush();
            $userId = $user->getId();
            $postId = $post->getId();
            self::assertNotNull($userId);
            self::assertNotNull($postId);
            self::assertSame(1, $em->count(Tag::class));

            $em->clear();
            $loadedUser = $em->find(User::class, $userId);
            $loadedPost = $em->find(Post::class, $postId);
            self::assertInstanceOf(User::class, $loadedUser);
            self::assertInstanceOf(Post::class, $loadedPost);

            $loadedUser->getTags()->clear();
            $loadedPost->getComments()->remove($loadedPost->getComments()->first());
            $em->flush();

            $em->clear();
            $reloaded = $em->find(User::class, $userId);
            self::assertInstanceOf(User::class, $reloaded);
            self::assertCount(0, $reloaded->getTags());
            self::assertSame(0, $em->count(Comment::class));
        });
    }

    #[Test]
    public function itPersistsVersionBumpAndRejectsStaleUpdate(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $em1 = $this->createManager([Post::class], $connection);
            $em2 = new EntityManager($connection);

            $post = new Post('Initial');
            $em1->persist($post);
            $em1->flush();
            $id = $post->getId();
            self::assertNotNull($id);

            $em1->clear();
            $em2->clear();
            $first = $em1->find(Post::class, $id);
            $stale = $em2->find(Post::class, $id);
            self::assertInstanceOf(Post::class, $first);
            self::assertInstanceOf(Post::class, $stale);

            $first->setTitle('Updated');
            $em1->flush();
            self::assertSame(1, $first->getVersion());

            $stale->setTitle('Stale');
            $thrown = false;

            try {
                $em2->flush();
            } catch (OptimisticLockException) {
                $thrown = true;
            }

            self::assertTrue($thrown);
            self::assertSame(0, $stale->getVersion());
        });
    }
}
