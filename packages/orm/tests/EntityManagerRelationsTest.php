<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Orm\Collection\Collection;
use Renesans\Orm\Collection\PersistentCollection;
use Renesans\Orm\Exception\EntityNotFoundException;
use Renesans\Orm\Tests\Fixtures\Comment;
use Renesans\Orm\Tests\Fixtures\CountingConnection;
use Renesans\Orm\Tests\Fixtures\EagerComment;
use Renesans\Orm\Tests\Fixtures\EagerPost;
use Renesans\Orm\Tests\Fixtures\FinalEntity;
use Renesans\Orm\Tests\Fixtures\Post;
use Renesans\Orm\Tests\Fixtures\Profile;
use Renesans\Orm\Tests\Fixtures\Tag;
use Renesans\Orm\Tests\Fixtures\User;

final class EntityManagerRelationsTest extends TestCase
{
    #[Test]
    public function itLoadsLazyManyToOneProxyWithoutQueryingUntilUsed(): void
    {
        $this->runCoroutine(function (): void {
            $inner = $this->sqliteConnection();
            $counting = new CountingConnection($inner);
            $em = $this->createManager([User::class, Post::class, Comment::class, Profile::class, Tag::class], $counting);

            $user = new User('Alice', 30);
            $post = new Post('Post');
            $post->setAuthor($user);
            $em->persist($user);
            $em->persist($post);
            $em->flush();
            $userId = $user->getId();
            $postId = $post->getId();

            $em->clear();
            $counting->reset();
            $loaded = $em->find(Post::class, $postId);
            self::assertInstanceOf(Post::class, $loaded);
            self::assertSame(1, $counting->queryCount);

            $author = $loaded->getAuthor();
            self::assertInstanceOf(User::class, $author);
            self::assertSame($userId, $author->getId());
            self::assertSame(1, $counting->queryCount);

            self::assertSame('Alice', $author->getName());
            self::assertSame(2, $counting->queryCount);
            self::assertSame('Alice', $author->getName());
            self::assertSame(2, $counting->queryCount);

            $em->clear();
            $counting->reset();
            $reference = $em->getReference(User::class, $userId);
            self::assertInstanceOf(User::class, $reference);
            self::assertSame(0, $counting->queryCount);
            self::assertSame($userId, $reference->getId());
            self::assertSame(0, $counting->queryCount);
            self::assertSame('Alice', $reference->getName());
            self::assertSame(1, $counting->queryCount);
            self::assertSame($reference, $em->getReference(User::class, $userId));
            self::assertSame(1, $counting->queryCount);
        });
    }

    #[Test]
    public function itLoadsLazyOneToManyCollectionOnFirstAccessAndSyncsOwningSide(): void
    {
        $this->runCoroutine(function (): void {
            $inner = $this->sqliteConnection();
            $counting = new CountingConnection($inner);
            $em = $this->createManager([User::class, Post::class, Comment::class, Profile::class], $counting);

            $user = new User('Alice', 30);
            $first = new Post('First');
            $second = new Post('Second');
            $user->addPost($first);
            $user->addPost($second);
            $em->persist($user);
            $em->flush();
            $userId = $user->getId();
            $em->clear();

            $counting->reset();
            $loaded = $em->find(User::class, $userId);
            self::assertInstanceOf(User::class, $loaded);
            self::assertSame(1, $counting->queryCount);

            $posts = $loaded->getPosts();
            self::assertInstanceOf(Collection::class, $posts);
            self::assertInstanceOf(PersistentCollection::class, $posts);
            self::assertFalse($posts->isInitialized());
            self::assertSame(1, $counting->queryCount);

            self::assertSame(2, $posts->count());
            self::assertTrue($posts->isInitialized());
            self::assertSame(2, $counting->queryCount);
            self::assertSame(2, $posts->count());
            self::assertSame(2, $counting->queryCount);
            self::assertFalse($posts->isEmpty());
            $firstPost = $posts->first();
            self::assertInstanceOf(Post::class, $firstPost);
            self::assertSame($loaded, $firstPost->getAuthor());
            self::assertTrue($posts->contains($posts->first()));
            self::assertSame(['First', 'Second'], $posts->map(static fn (Post $post): string => $post->getTitle()));
            self::assertSame(['Second'], $posts->filter(static fn (Post $post): bool => $post->getTitle() === 'Second')->map(static fn (Post $post): string => $post->getTitle()));
            self::assertCount(2, $posts->toArray());
            self::assertCount(2, iterator_to_array($posts));
            self::assertTrue(isset($posts[0]));
            self::assertInstanceOf(Post::class, $posts[0]);
            self::assertSame($posts, $loaded->getPosts());

            $third = new Post('Third');
            $posts->add($third);
            self::assertSame($loaded, $third->getAuthor());
            self::assertSame(3, $posts->count());
            $em->flush();
            self::assertNotNull($third->getId());

            $em->clear();
            $reloaded = $em->find(User::class, $userId);
            self::assertInstanceOf(User::class, $reloaded);
            self::assertSame(3, $reloaded->getPosts()->count());
            self::assertSame(['First', 'Second', 'Third'], $reloaded->getPosts()->map(static fn (Post $post): string => $post->getTitle()));

            $removedPost = $reloaded->getPosts()->first();
            self::assertNotNull($removedPost);
            $reloaded->getPosts()->remove($removedPost);
            $em->flush();
            self::assertSame(2, $reloaded->getPosts()->count());
        });
    }

    #[Test]
    public function itLoadsEagerOneToManyCollectionDuringHydration(): void
    {
        $this->runCoroutine(function (): void {
            $inner = $this->sqliteConnection();
            $counting = new CountingConnection($inner);
            $em = $this->createManager([EagerPost::class, EagerComment::class], $counting);

            $post = new EagerPost('Eager');
            $comment = new EagerComment('One');
            $post->getComments()->add($comment);
            $em->persist($post);
            $em->flush();
            $postId = $post->getId();
            $em->clear();

            $counting->reset();
            $loaded = $em->find(EagerPost::class, $postId);
            self::assertInstanceOf(EagerPost::class, $loaded);
            $comments = $loaded->getComments();
            self::assertInstanceOf(PersistentCollection::class, $comments);
            self::assertTrue($comments->isInitialized());
            self::assertSame(1, $comments->count());
            $firstComment = $comments->first();
            self::assertInstanceOf(EagerComment::class, $firstComment);
            self::assertSame('One', $firstComment->getBody());
            self::assertSame(2, $counting->queryCount);
            self::assertSame($loaded, $firstComment->getPost());
        });
    }

    #[Test]
    public function itCascadesPersistAndRemovesOrphans(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([User::class, Post::class, Comment::class, Profile::class]);

            $user = new User('Alice', 30);
            $post = new Post('Cascade');
            $user->addPost($post);
            $comment = new Comment('Orphan');
            $post->addComment($comment);
            $em->persist($user);
            $em->flush();

            self::assertNotNull($user->getId());
            self::assertNotNull($post->getId());
            self::assertNotNull($comment->getId());
            self::assertSame($user, $post->getAuthor());
            self::assertSame($post, $comment->getPost());

            $postId = $post->getId();
            $commentId = $comment->getId();
            $em->clear();
            $loaded = $em->find(Post::class, $postId);
            self::assertInstanceOf(Post::class, $loaded);
            self::assertSame(1, $loaded->getComments()->count());
            $orphan = $loaded->getComments()->first();
            self::assertNotNull($orphan);
            self::assertSame($loaded, $orphan->getPost());
            $loaded->getComments()->remove($orphan);
            $em->flush();
            self::assertSame(0, $loaded->getComments()->count());
            self::assertNull($em->find(Comment::class, $commentId));

            $loaded->setTitle('New title');
            $em->remove($loaded);
            $em->flush();
            self::assertNull($em->find(Post::class, $postId));
        });
    }

    #[Test]
    public function itHandlesOneToOneOwningAndInverseSides(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([User::class, Profile::class, Post::class]);

            $user = new User('Alice', 30);
            $profile = new Profile('Original bio');
            $profile->setUser($user);
            $em->persist($user);
            $em->persist($profile);
            $em->flush();
            $userId = $user->getId();
            $profileId = $profile->getId();
            $em->clear();

            $loadedUser = $em->find(User::class, $userId);
            self::assertInstanceOf(User::class, $loadedUser);
            $loadedProfile = $loadedUser->getProfile();
            self::assertInstanceOf(Profile::class, $loadedProfile);
            self::assertSame('Original bio', $loadedProfile->getBio());
            self::assertSame($profileId, $loadedProfile->getId());

            $em->clear();
            $loadedProfile = $em->find(Profile::class, $profileId);
            self::assertInstanceOf(Profile::class, $loadedProfile);
            $loadedUser = $loadedProfile->getUser();
            self::assertInstanceOf(User::class, $loadedUser);
            self::assertSame($userId, $loadedUser->getId());
            self::assertSame('Alice', $loadedUser->getName());
        });
    }

    #[Test]
    public function itPersistsAndDiffsManyToManyJoinTableRows(): void
    {
        $this->runCoroutine(function (): void {
            $conn = $this->sqliteConnection();
            $em = $this->createManager([User::class, Post::class, Tag::class, Profile::class], $conn);

            $user = new User('Alice', 30);
            $post = new Post('Tagged');
            $post->setAuthor($user);
            $php = new Tag('php');
            $orm = new Tag('orm');
            $em->persist($user);
            $em->persist($post);
            $em->persist($php);
            $em->persist($orm);
            $em->flush();
            $postId = $post->getId();
            $phpId = $php->getId();
            $ormId = $orm->getId();

            $post->getTags()->add($php);
            $post->getTags()->add($orm);
            $em->flush();
            self::assertSame(2, (int) $conn->query('SELECT COUNT(*) FROM posts_tags')->scalar());

            $em->clear();
            $loaded = $em->find(Post::class, $postId);
            self::assertInstanceOf(Post::class, $loaded);
            $tags = $loaded->getTags();
            self::assertInstanceOf(PersistentCollection::class, $tags);
            self::assertFalse($tags->isInitialized());
            self::assertSame(2, $tags->count());
            $labels = $tags->map(static fn (Tag $tag): string => $tag->getLabel());
            sort($labels);
            self::assertSame(['orm', 'php'], $labels);

            $toRemove = $tags->filter(static fn (Tag $tag): bool => $tag->getLabel() === 'php')->first();
            self::assertInstanceOf(Tag::class, $toRemove);
            $tags->remove($toRemove);
            $em->flush();
            self::assertSame(1, (int) $conn->query('SELECT COUNT(*) FROM posts_tags')->scalar());

            $em->clear();
            $tag = $em->find(Tag::class, $ormId);
            self::assertInstanceOf(Tag::class, $tag);
            self::assertSame(1, $tag->getPosts()->count());
            self::assertSame($postId, $tag->getPosts()->first()?->getId());

            $tagPhp = $em->find(Tag::class, $phpId);
            self::assertInstanceOf(Tag::class, $tagPhp);
            self::assertSame(0, $tagPhp->getPosts()->count());
        });
    }

    #[Test]
    public function itCascadesPersistForManyToManyAndCleansJoinRowsOnDelete(): void
    {
        $this->runCoroutine(function (): void {
            $conn = $this->sqliteConnection();
            $em = $this->createManager([User::class, Post::class, Tag::class, Profile::class], $conn);

            $user = new User('Alice', 30);
            $tag = new Tag('cascade');
            $user->getTags()->add($tag);
            $em->persist($user);
            $em->flush();
            self::assertNotNull($tag->getId());
            self::assertSame(1, (int) $conn->query('SELECT COUNT(*) FROM users_tags')->scalar());

            $em->clear();
            $loadedUser = $em->find(User::class, $user->getId());
            self::assertInstanceOf(User::class, $loadedUser);
            self::assertSame(1, $loadedUser->getTags()->count());
            $em->remove($loadedUser);
            $em->flush();
            self::assertSame(0, (int) $conn->query('SELECT COUNT(*) FROM users_tags')->scalar());
        });
    }

    #[Test]
    public function itFallsBackToEagerLoadingForFinalEntities(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([FinalEntity::class]);

            $entity = new FinalEntity('Final');
            $em->persist($entity);
            $em->flush();
            $id = $entity->getId();
            self::assertNotNull($id);
            $em->clear();

            $reference = $em->getReference(FinalEntity::class, $id);
            self::assertInstanceOf(FinalEntity::class, $reference);
            self::assertSame('Final', $reference->getName());

            $thrown = false;

            try {
                $em->getReference(FinalEntity::class, 999);
            } catch (EntityNotFoundException) {
                $thrown = true;
            }

            self::assertTrue($thrown);
        });
    }

    #[Test]
    public function itThrowsEntityNotFoundExceptionWhenLazyProxyTargetIsMissing(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([User::class, Post::class, Profile::class]);

            $user = new User('Alice', 30);
            $post = new Post('Dangling');
            $post->setAuthor($user);
            $em->persist($user);
            $em->persist($post);
            $em->flush();
            $postId = $post->getId();
            $em->getConnection()->execute('DELETE FROM users WHERE id = ?', [$user->getId()]);
            $em->clear();

            $loaded = $em->find(Post::class, $postId);
            self::assertInstanceOf(Post::class, $loaded);
            $author = $loaded->getAuthor();
            self::assertInstanceOf(User::class, $author);
            $thrown = false;

            try {
                $author->getName();
            } catch (EntityNotFoundException) {
                $thrown = true;
            }

            self::assertTrue($thrown);
        });
    }
}
