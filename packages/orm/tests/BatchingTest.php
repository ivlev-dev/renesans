<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/Fixtures/RecordingConnection.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Orm\Collection\PersistentCollection;
use Renesans\Orm\EntityManager;
use Renesans\Orm\EventManager;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\SchemaTool;
use Renesans\Orm\Tests\Fixtures\Comment;
use Renesans\Orm\Tests\Fixtures\DeleteNode;
use Renesans\Orm\Tests\Fixtures\EagerArticle;
use Renesans\Orm\Tests\Fixtures\EagerComment;
use Renesans\Orm\Tests\Fixtures\EagerPost;
use Renesans\Orm\Tests\Fixtures\FinalEntity;
use Renesans\Orm\Tests\Fixtures\Post;
use Renesans\Orm\Tests\Fixtures\Profile;
use Renesans\Orm\Tests\Fixtures\RecordingConnection;
use Renesans\Orm\Tests\Fixtures\Tag;
use Renesans\Orm\Tests\Fixtures\User;

final class BatchingTest extends TestCase
{
    #[Test]
    public function itBatchesLazyOneToManyCollectionsForHydratedOwners(): void
    {
        $this->runCoroutine(function (): void {
            $connection = new RecordingConnection($this->sqliteConnection());
            $em = $this->createManager([User::class, Post::class, Comment::class, Profile::class, Tag::class], $connection);
            $this->seedUsersWithPosts($em);
            $em->clear();
            $connection->reset();

            $users = $em->findBy(User::class, [], ['id' => 'ASC']);
            self::assertCount(5, $users);
            self::assertCount(2, $connection->queried);
            self::assertInstanceOf(User::class, $users[0]);

            $posts = $users[0]->getPosts();
            self::assertSame(2, $posts->count());
            self::assertCount(3, $connection->queried);

            foreach ($users as $index => $user) {
                self::assertInstanceOf(User::class, $user);
                $userPosts = $user->getPosts();
                self::assertInstanceOf(PersistentCollection::class, $userPosts);
                self::assertTrue($userPosts->isInitialized());
                self::assertSame(2, $userPosts->count());
                $titles = $userPosts->map(static fn (Post $post): string => $post->getTitle());
                sort($titles);
                $expected = ['U' . ($index + 1) . 'P1', 'U' . ($index + 1) . 'P2'];
                sort($expected);
                self::assertSame($expected, $titles);

                foreach ($userPosts as $post) {
                    self::assertInstanceOf(Post::class, $post);
                    self::assertSame($user, $post->getAuthor());
                }
            }

            self::assertCount(3, $connection->queried);
        });
    }

    #[Test]
    public function itBatchesLazyManyToManyCollectionsForHydratedOwners(): void
    {
        $this->runCoroutine(function (): void {
            $connection = new RecordingConnection($this->sqliteConnection());
            $em = $this->createManager([User::class, Post::class, Comment::class, Profile::class, Tag::class], $connection);
            $this->seedUsersWithPosts($em);
            $em->clear();
            $connection->reset();

            $users = $em->findBy(User::class, [], ['id' => 'ASC']);
            self::assertCount(5, $users);
            self::assertCount(2, $connection->queried);
            self::assertInstanceOf(User::class, $users[0]);

            self::assertSame(1, $users[0]->getTags()->count());
            self::assertCount(3, $connection->queried);

            foreach ($users as $index => $user) {
                self::assertInstanceOf(User::class, $user);
                $tags = $user->getTags();
                self::assertInstanceOf(PersistentCollection::class, $tags);
                self::assertTrue($tags->isInitialized());
                $labels = $tags->map(static fn (Tag $tag): string => $tag->getLabel());
                self::assertSame(['tag' . ($index + 1)], $labels);
            }

            self::assertCount(3, $connection->queried);
        });
    }

    #[Test]
    public function itBatchesToManyToOneProxiesByForeignKeys(): void
    {
        $this->runCoroutine(function (): void {
            $connection = new RecordingConnection($this->sqliteConnection());
            $em = $this->createManager([User::class, Post::class, Comment::class, Profile::class, Tag::class], $connection);
            $this->seedUsersWithPosts($em);
            $expectedAuthors = [];

            foreach ($em->findBy(Post::class, []) as $post) {
                self::assertInstanceOf(Post::class, $post);
                self::assertNotNull($post->getId());
                self::assertNotNull($post->getAuthor());
                $expectedAuthors[$post->getId()] = $post->getAuthor()->getName();
            }

            $em->clear();
            $connection->reset();
            $posts = $em->findBy(Post::class, [], ['id' => 'ASC']);
            self::assertCount(10, $posts);
            self::assertCount(1, $connection->queried);
            self::assertInstanceOf(Post::class, $posts[0]);

            $firstAuthor = $posts[0]->getAuthor();
            self::assertNotNull($firstAuthor);
            self::assertCount(1, $connection->queried);
            self::assertContains($firstAuthor->getName(), $expectedAuthors);
            self::assertCount(2, $connection->queried);

            foreach ($posts as $post) {
                self::assertInstanceOf(Post::class, $post);
                $author = $post->getAuthor();
                self::assertNotNull($author);
                $postId = $post->getId();
                self::assertNotNull($postId);
                self::assertSame($expectedAuthors[$postId], $author->getName());
            }

            self::assertCount(2, $connection->queried);
        });
    }

    #[Test]
    public function itBatchesEagerCollectionsAcrossFindByRows(): void
    {
        $this->runCoroutine(function (): void {
            $connection = new RecordingConnection($this->sqliteConnection());
            $em = $this->createManager([EagerPost::class, EagerComment::class], $connection);

            for ($index = 1; $index <= 4; $index++) {
                $post = new EagerPost('Post ' . $index);
                $post->getComments()->add(new EagerComment('Comment ' . $index . 'A'));
                $post->getComments()->add(new EagerComment('Comment ' . $index . 'B'));
                $em->persist($post);
            }

            $em->flush();
            $em->clear();
            $connection->reset();

            $posts = $em->findBy(EagerPost::class, [], ['id' => 'ASC']);
            self::assertCount(4, $posts);
            self::assertCount(2, $connection->queried);

            foreach ($posts as $index => $post) {
                self::assertInstanceOf(EagerPost::class, $post);
                $comments = $post->getComments();
                self::assertInstanceOf(PersistentCollection::class, $comments);
                self::assertTrue($comments->isInitialized());
                $bodies = $comments->map(static fn (EagerComment $comment): string => $comment->getBody());
                sort($bodies);
                $expected = ['Comment ' . ($index + 1) . 'A', 'Comment ' . ($index + 1) . 'B'];
                sort($expected);
                self::assertSame($expected, $bodies);
            }

            self::assertCount(2, $connection->queried);
        });
    }

    #[Test]
    public function itBatchesEagerToOneAssociationsAcrossFindByRows(): void
    {
        $this->runCoroutine(function (): void {
            $connection = new RecordingConnection($this->sqliteConnection());
            $em = $this->createManager([User::class, Profile::class, FinalEntity::class, EagerArticle::class], $connection);
            $users = [];
            $reviewer = new FinalEntity('Reviewer');
            $em->persist($reviewer);

            for ($index = 1; $index <= 5; $index++) {
                $user = new User('Author ' . $index, 20 + $index);
                $em->persist($user);
                $users[$index] = $user;
            }

            for ($index = 1; $index <= 20; $index++) {
                $article = new EagerArticle('Article ' . $index);
                $article->setAuthor($users[(($index - 1) % 5) + 1]);
                $article->setReviewer($reviewer);
                $em->persist($article);
            }

            $em->flush();
            $em->clear();
            $connection->reset();

            $articles = $em->findBy(EagerArticle::class, [], ['id' => 'ASC']);
            self::assertCount(20, $articles);
            self::assertCount(3, $connection->queried);
            $authorsByIndex = [];
            $loadedReviewer = null;

            foreach ($articles as $index => $article) {
                self::assertInstanceOf(EagerArticle::class, $article);
                $author = $article->getAuthor();
                self::assertInstanceOf(User::class, $author);
                $authorIndex = ($index % 5) + 1;
                self::assertSame('Author ' . $authorIndex, $author->getName());

                if (isset($authorsByIndex[$authorIndex])) {
                    self::assertSame($authorsByIndex[$authorIndex], $author);
                } else {
                    $authorsByIndex[$authorIndex] = $author;
                }

                $reviewer = $article->getReviewer();
                self::assertInstanceOf(FinalEntity::class, $reviewer);

                if ($loadedReviewer !== null) {
                    self::assertSame($loadedReviewer, $reviewer);
                } else {
                    $loadedReviewer = $reviewer;
                }
            }

            self::assertCount(5, $authorsByIndex);
            self::assertCount(3, $connection->queried);
            $firstAuthor = $authorsByIndex[1] ?? null;
            self::assertInstanceOf(User::class, $firstAuthor);
            self::assertSame(
                $firstAuthor,
                $em->find(User::class, (int) $firstAuthor->getId()),
            );
            self::assertCount(3, $connection->queried);
        });
    }

    #[Test]
    public function itDispatchesPostLoadAfterBatchedEagerToOneAssociationsAreHydrated(): void
    {
        $this->runCoroutine(function (): void {
            $connection = new RecordingConnection($this->sqliteConnection());
            $events = new EventManager();
            $em = $this->createManager(
                [User::class, Profile::class, FinalEntity::class, EagerArticle::class],
                $connection,
                $events,
            );
            $reviewer = new FinalEntity('Reviewer');
            $em->persist($reviewer);
            $authors = [];

            for ($index = 1; $index <= 3; $index++) {
                $author = new User('Author ' . $index, 20 + $index);
                $em->persist($author);
                $authors[$index] = $author;
            }

            for ($index = 1; $index <= 6; $index++) {
                $article = new EagerArticle('Article ' . $index);
                $article->setAuthor($authors[(($index - 1) % 3) + 1]);
                $article->setReviewer($reviewer);
                $em->persist($article);
            }

            $em->flush();
            $em->clear();
            $connection->reset();
            $seen = [];
            $order = [];
            $events->addEventListener(EventManager::POST_LOAD, static function (object $entity) use (&$seen, &$order): void {
                if ($entity instanceof EagerArticle) {
                    $order[] = 'article:' . $entity->getTitle();
                    $seen[$entity->getTitle()] = [
                        'author' => $entity->getAuthor()?->getName(),
                        'reviewer' => $entity->getReviewer()?->getName(),
                    ];

                    return;
                }

                if ($entity instanceof User) {
                    $order[] = 'user:' . $entity->getName();

                    return;
                }

                if ($entity instanceof FinalEntity) {
                    $order[] = 'reviewer:' . $entity->getName();
                }
            });

            $articles = $em->findBy(EagerArticle::class, [], ['id' => 'ASC']);
            self::assertCount(6, $articles);
            self::assertCount(3, $connection->queried);
            self::assertCount(6, $seen);

            for ($index = 1; $index <= 6; $index++) {
                $authorIndex = (($index - 1) % 3) + 1;
                self::assertSame([
                    'author' => 'Author ' . $authorIndex,
                    'reviewer' => 'Reviewer',
                ], $seen['Article ' . $index] ?? null);
            }

            for ($index = 0; $index < 6; $index++) {
                self::assertStringStartsWith('article:', $order[$index] ?? '');
            }

            self::assertCount(3, $connection->queried);
        });
    }

    #[Test]
    public function itDispatchesPostLoadAfterBatchedEagerCollectionsAreInitialized(): void
    {
        $this->runCoroutine(function (): void {
            $connection = new RecordingConnection($this->sqliteConnection());
            $events = new EventManager();
            $em = $this->createManager([EagerPost::class, EagerComment::class], $connection, $events);

            for ($index = 1; $index <= 4; $index++) {
                $post = new EagerPost('Post ' . $index);
                $post->getComments()->add(new EagerComment('Comment ' . $index . 'A'));
                $post->getComments()->add(new EagerComment('Comment ' . $index . 'B'));
                $em->persist($post);
            }

            $em->flush();
            $em->clear();
            $connection->reset();
            $initialized = [];
            $counts = [];
            $events->addEventListener(EventManager::POST_LOAD, static function (object $entity) use (&$initialized, &$counts): void {
                if (!$entity instanceof EagerPost) {
                    return;
                }

                $comments = $entity->getComments();
                $initialized[$entity->getTitle()] = $comments instanceof PersistentCollection && $comments->isInitialized();
                $counts[$entity->getTitle()] = $comments->count();
            });

            $posts = $em->findBy(EagerPost::class, [], ['id' => 'ASC']);
            self::assertCount(4, $posts);
            self::assertCount(2, $connection->queried);
            self::assertSame([true, true, true, true], array_values($initialized));
            self::assertSame([2, 2, 2, 2], array_values($counts));
            self::assertCount(2, $connection->queried);
        });
    }

    #[Test]
    public function itDispatchesPostLoadForEmptyAndMissingEagerToOneAssociations(): void
    {
        $this->runCoroutine(function (): void {
            $events = new EventManager();
            $em = $this->createManager(
                [User::class, Profile::class, FinalEntity::class, EagerArticle::class],
                null,
                $events,
            );
            $missingAuthor = new User('Missing', 25);
            $em->persist($missingAuthor);
            $em->flush();
            $missingAuthorId = $missingAuthor->getId();

            $empty = new EagerArticle('Empty');
            $missing = new EagerArticle('Missing');
            $missing->setAuthor($missingAuthor);
            $em->persist($empty);
            $em->persist($missing);
            $em->flush();
            $em->clear();
            self::assertNotNull($missingAuthorId);
            $em->getConnection()->execute('DELETE FROM users WHERE id = ?', [$missingAuthorId]);
            $seen = [];
            $events->addEventListener(EventManager::POST_LOAD, static function (object $entity) use (&$seen): void {
                if ($entity instanceof EagerArticle) {
                    $seen[$entity->getTitle()] = [
                        $entity->getAuthor(),
                        $entity->getReviewer(),
                    ];
                }
            });

            $articles = $em->findBy(EagerArticle::class, [], ['id' => 'ASC']);
            self::assertCount(2, $articles);
            self::assertSame([null, null], $seen['Empty'] ?? null);
            self::assertSame([null, null], $seen['Missing'] ?? null);
        });
    }

    #[Test]
    public function itDropsDeferredPostLoadEventsWhenListenerThrows(): void
    {
        $this->runCoroutine(function (): void {
            $connection = new RecordingConnection($this->sqliteConnection());
            $events = new EventManager();
            $em = $this->createManager(
                [User::class, Profile::class, FinalEntity::class, EagerArticle::class],
                $connection,
                $events,
            );
            $author = new User('Alice', 30);
            $em->persist($author);
            $em->persist(new EagerArticle('First'));
            $em->persist(new EagerArticle('Second'));
            $em->flush();
            $em->clear();
            $connection->reset();
            $calls = 0;
            $failing = static function (object $entity) use (&$calls): void {
                if (!$entity instanceof EagerArticle) {
                    return;
                }

                $calls++;

                if ($calls === 1) {
                    throw new OrmException('post load failure');
                }
            };
            $events->addEventListener(EventManager::POST_LOAD, $failing);
            $thrown = false;

            try {
                $em->findBy(EagerArticle::class, []);
            } catch (OrmException) {
                $thrown = true;
            }

            self::assertTrue($thrown);
            self::assertSame(1, $calls);
            $events->removeEventListener(EventManager::POST_LOAD, $failing);
            $em->clear();
            $connection->reset();
            $after = 0;
            $events->addEventListener(EventManager::POST_LOAD, static function (object $entity) use (&$after): void {
                if ($entity instanceof EagerArticle) {
                    $after++;
                }
            });
            $loaded = $em->findBy(EagerArticle::class, []);
            self::assertCount(2, $loaded);
            self::assertSame(2, $after);
            self::assertCount(1, $connection->queried);
        });
    }

    #[Test]
    public function itInsertsExplicitIdentifierEntitiesInOneMultiRowStatement(): void
    {
        $this->runCoroutine(function (): void {
            $connection = new RecordingConnection($this->sqliteConnection());
            $em = new EntityManager($connection);
            (new SchemaTool($em, [DeleteNode::class]))->createSchema();
            $connection->reset();

            $em->persist(new DeleteNode(1, 'one'));
            $em->persist(new DeleteNode(2, 'two'));
            $em->persist(new DeleteNode(3, 'three'));
            $em->flush();

            self::assertCount(1, $connection->executed);
            $statement = $connection->executed[0];
            self::assertStringStartsWith('INSERT INTO "delete_nodes"', $statement['sql']);
            self::assertStringContainsString('), (', $statement['sql']);
            self::assertCount(9, $statement['params']);

            $rows = $em->getConnection()->query(
                'SELECT id, label FROM delete_nodes ORDER BY id ASC',
            )->rows();
            self::assertSame([
                ['id' => 1, 'label' => 'one'],
                ['id' => 2, 'label' => 'two'],
                ['id' => 3, 'label' => 'three'],
            ], $rows);
        });
    }

    #[Test]
    public function itFallsBackToSequentialInsertWhenBatchEntitiesDependOnEachOther(): void
    {
        $this->runCoroutine(function (): void {
            $connection = new RecordingConnection($this->sqliteConnection());
            $em = new EntityManager($connection);
            (new SchemaTool($em, [DeleteNode::class]))->createSchema();
            $connection->reset();

            $parent = new DeleteNode(10, 'parent');
            $child = new DeleteNode(20, 'child');
            $child->setParent($parent);
            $em->persist($parent);
            $em->persist($child);
            $em->flush();

            self::assertCount(2, $connection->executed);
            self::assertSame([10, 'parent', null], $connection->executed[0]['params']);
            self::assertSame([20, 'child', 10], $connection->executed[1]['params']);

            $row = $em->getConnection()->query(
                'SELECT id, label, parent_id FROM delete_nodes WHERE id = ?',
                [20],
            )->first();
            self::assertSame(['id' => 20, 'label' => 'child', 'parent_id' => 10], $row);
        });
    }

    #[Test]
    public function itKeepsSequentialInsertsForGeneratedIdentifiers(): void
    {
        $this->runCoroutine(function (): void {
            $connection = new RecordingConnection($this->sqliteConnection());
            $em = $this->createManager([User::class, Post::class, Comment::class, Profile::class, Tag::class], $connection);
            $connection->reset();

            $first = new User('One', 20);
            $second = new User('Two', 21);
            $third = new User('Three', 22);
            $em->persist($first);
            $em->persist($second);
            $em->persist($third);
            $em->flush();

            self::assertCount(3, $connection->executed);
            self::assertSame(1, $first->getId());
            self::assertSame(2, $second->getId());
            self::assertSame(3, $third->getId());
        });
    }

    private function seedUsersWithPosts(EntityManager $em): void
    {
        for ($index = 1; $index <= 5; $index++) {
            $user = new User('User ' . $index, 20 + $index);
            $user->addPost(new Post('U' . $index . 'P1'));
            $user->addPost(new Post('U' . $index . 'P2'));
            $user->getTags()->add(new Tag('tag' . $index));
            $em->persist($user);
        }

        $em->flush();
    }
}
