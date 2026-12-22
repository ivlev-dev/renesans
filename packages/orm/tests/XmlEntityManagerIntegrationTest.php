<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/Fixtures/XmlEntities.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\ConnectionInterface;
use Renesans\Orm\Collection\PersistentCollection;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Exception\OptimisticLockException;
use Renesans\Orm\Metadata\MetadataFactory;
use Renesans\Orm\Metadata\Xml\XmlMappingLoader;
use Renesans\Orm\QueryBuilder;
use Renesans\Orm\SchemaTool;
use Renesans\Orm\Tests\Fixtures\XmlComment;
use Renesans\Orm\Tests\Fixtures\XmlPost;
use Renesans\Orm\Tests\Fixtures\XmlProfile;
use Renesans\Orm\Tests\Fixtures\XmlTag;
use Renesans\Orm\Tests\Fixtures\XmlUser;

final class XmlEntityManagerIntegrationTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function xmlClasses(): array
    {
        return [
            XmlUser::class,
            XmlProfile::class,
            XmlPost::class,
            XmlComment::class,
            XmlTag::class,
        ];
    }

    private function xmlLoader(): XmlMappingLoader
    {
        return new XmlMappingLoader([__DIR__ . '/Fixtures/xml/entities.xml']);
    }

    private function xmlManager(ConnectionInterface $connection, bool $createSchema = true): EntityManager
    {
        $manager = new EntityManager($connection, new MetadataFactory(null, $this->xmlLoader()));

        if ($createSchema) {
            (new SchemaTool($manager, $this->xmlClasses()))->createSchema();
        }

        return $manager;
    }

    #[Test]
    public function itRunsCrudRelationsVersionAndQueriesWithXmlMapping(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $em = $this->xmlManager($connection);

            $user = new XmlUser('Alice');
            $user->setBio('Hello');
            $profile = new XmlProfile('Bio');
            $profile->setUser($user);
            $tag = new XmlTag('php');
            $user->addTag($tag);
            $post = new XmlPost('First');
            $post->setBody('Body');
            $post->setViews(10);
            $user->addPost($post);
            $comment = new XmlComment('Nice');
            $post->addComment($comment);

            $em->persist($user);
            $em->persist($profile);
            $em->flush();

            self::assertSame(1, $user->getId());
            self::assertSame(1, $profile->getId());
            self::assertSame(1, $post->getId());
            self::assertSame(1, $comment->getId());
            self::assertSame(1, $tag->getId());
            self::assertSame(1, (int) $connection->query('SELECT COUNT(*) FROM xml_user_tags')->scalar());

            $em->clear();
            $loaded = $em->find(XmlUser::class, 1);
            self::assertInstanceOf(XmlUser::class, $loaded);
            self::assertSame('Alice', $loaded->getName());
            self::assertSame('Hello', $loaded->getBio());
            self::assertSame(0, $loaded->getVersion());
            $profile = $loaded->getProfile();
            self::assertNotNull($profile);
            self::assertSame('Bio', $profile->getBio());
            self::assertSame($loaded, $profile->getUser());

            $posts = $loaded->getPosts();
            self::assertInstanceOf(PersistentCollection::class, $posts);
            self::assertFalse($posts->isInitialized());
            self::assertSame(1, $posts->count());
            self::assertTrue($posts->isInitialized());
            self::assertSame('First', $posts->first()?->getTitle());

            $tags = $loaded->getTags();
            self::assertInstanceOf(PersistentCollection::class, $tags);
            self::assertSame(1, $tags->count());
            self::assertSame('php', $tags->first()?->getLabel());

            $em->clear();
            $loadedPost = $em->find(XmlPost::class, 1);
            self::assertInstanceOf(XmlPost::class, $loadedPost);
            self::assertSame(10, $loadedPost->getViews());
            self::assertSame('First', $loadedPost->getTitle());
            $author = $loadedPost->getAuthor();
            self::assertInstanceOf(XmlUser::class, $author);
            self::assertSame('Alice', $author->getName());
            $comments = $loadedPost->getComments();
            self::assertInstanceOf(PersistentCollection::class, $comments);
            self::assertTrue($comments->isInitialized());
            self::assertSame(1, $comments->count());
            self::assertSame('Nice', $comments->first()?->getBody());

            $em->clear();
            $loadedUser = $em->find(XmlUser::class, 1);
            self::assertInstanceOf(XmlUser::class, $loadedUser);
            $loadedUser->setName('Alicia');
            $em->flush();
            self::assertSame(1, $loadedUser->getVersion());

            $em->clear();
            $loadedAlicia = $em->find(XmlUser::class, 1);
            self::assertInstanceOf(XmlUser::class, $loadedAlicia);
            self::assertSame('Alicia', $loadedAlicia->getName());

            $query = (new QueryBuilder($em, XmlPost::class, 'p'))
                ->innerJoin('p.author', 'a')
                ->where('a.name = ?', 'Alicia')
                ->getResult();
            self::assertCount(1, $query);
            self::assertInstanceOf(XmlPost::class, $query[0]);
            self::assertSame('First', $query[0]->getTitle());

            $byName = (new QueryBuilder($em, XmlUser::class, 'u'))
                ->where('u.name = :name')
                ->setParameter('name', 'Alicia')
                ->getOneOrNullResult();
            self::assertInstanceOf(XmlUser::class, $byName);

            $em->clear();
            $postToRemove = $em->find(XmlPost::class, 1);
            self::assertInstanceOf(XmlPost::class, $postToRemove);
            $commentToRemove = $postToRemove->getComments()->first();
            self::assertNotNull($commentToRemove);
            $postToRemove->getComments()->remove($commentToRemove);
            $em->flush();
            self::assertNull($em->find(XmlComment::class, 1));

            $em->clear();
            $userToRemove = $em->find(XmlUser::class, 1);
            self::assertInstanceOf(XmlUser::class, $userToRemove);
            $em->remove($userToRemove);
            $em->flush();
            self::assertNull($em->find(XmlUser::class, 1));
            self::assertNull($em->find(XmlPost::class, 1));
            self::assertNull($em->find(XmlTag::class, 1));
        });
    }

    #[Test]
    public function itEnforcesOptimisticLockingOnXmlEntities(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $em1 = $this->xmlManager($connection);
            $em2 = $this->xmlManager($connection, false);

            $user = new XmlUser('Alice');
            $em1->persist($user);
            $em1->flush();
            $id = $user->getId();
            self::assertNotNull($id);
            $em1->clear();
            $em2->clear();

            $a = $em1->find(XmlUser::class, $id);
            $b = $em2->find(XmlUser::class, $id);
            self::assertInstanceOf(XmlUser::class, $a);
            self::assertInstanceOf(XmlUser::class, $b);
            self::assertNotSame($a, $b);

            $a->setName('Updated A');
            $em1->flush();
            self::assertSame(1, $a->getVersion());

            $b->setName('Updated B');
            $thrown = false;

            try {
                $em2->flush();
            } catch (OptimisticLockException) {
                $thrown = true;
            }

            self::assertTrue($thrown);
            self::assertSame(0, $b->getVersion());

            $em2->clear();
            $fresh = $em2->find(XmlUser::class, $id);
            self::assertInstanceOf(XmlUser::class, $fresh);
            self::assertSame('Updated A', $fresh->getName());
            self::assertSame(1, $fresh->getVersion());
        });
    }
}
