<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use Renesans\MongoDb\Odm\Tests\Fixtures\ChildDocument;
use Renesans\MongoDb\Odm\Tests\Fixtures\EmbeddedDoc;
use Renesans\MongoDb\Odm\Tests\Fixtures\Post;
use Renesans\MongoDb\Odm\Tests\Fixtures\Profile;
use Renesans\MongoDb\Odm\Tests\Fixtures\User;

final class QueryAndReferenceIntegrationTest extends MongoIntegrationTestCase
{
    #[Test]
    public function itQueriesWithCriteriaOperatorsSortLimitOffsetAndRepository(): void
    {
        $this->runInLoop(function (): void {
            $people = [
                ['Alice', 20],
                ['Bob', 25],
                ['Carol', 30],
                ['Dave', 35],
            ];

            foreach ($people as [$name, $age]) {
                $user = new User();
                $user->name = $name;
                $user->age = $age;
                $this->manager->persist($user);
            }
            $this->manager->flush();

            $this->manager->clear();

            $bob = $this->manager->findOneBy(User::class, ['name' => 'Bob']);
            self::assertInstanceOf(User::class, $bob);
            self::assertSame('Bob', $bob->name);

            self::assertNull($this->manager->findOneBy(User::class, ['name' => 'Missing']));

            $older = $this->manager->findBy(User::class, ['age' => ['$gt' => 22]], sort: ['age' => -1]);
            self::assertSame(['Dave', 'Carol', 'Bob'], array_map(
                static function (object $user): string {
                    self::assertInstanceOf(User::class, $user);

                    return $user->name;
                },
                $older,
            ));

            $page = $this->manager->findBy(
                User::class,
                ['age' => ['$gt' => 22]],
                limit: 2,
                offset: 1,
                sort: ['age' => -1],
            );
            self::assertSame(['Carol', 'Bob'], array_map(
                static function (object $user): string {
                    self::assertInstanceOf(User::class, $user);

                    return $user->name;
                },
                $page,
            ));

            $range = $this->manager->findBy(
                User::class,
                ['age' => ['$gte' => 25, '$lt' => 35]],
                sort: ['name' => 1],
            );
            self::assertSame(['Bob', 'Carol'], array_map(
                static function (object $user): string {
                    self::assertInstanceOf(User::class, $user);

                    return $user->name;
                },
                $range,
            ));

            $or = $this->manager->findBy(
                User::class,
                ['$or' => [['name' => 'Alice'], ['name' => 'Dave']]],
                sort: ['age' => 1],
            );
            self::assertSame(['Alice', 'Dave'], array_map(
                static function (object $user): string {
                    self::assertInstanceOf(User::class, $user);

                    return $user->name;
                },
                $or,
            ));

            $repository = $this->manager->getRepository(User::class);
            self::assertSame(4, $repository->count());
            self::assertSame(2, $repository->count(['age' => ['$gte' => 30]]));
            self::assertSame($bob, $repository->findOneBy(['name' => 'Bob']));
            self::assertCount(4, $repository->findAll());
            self::assertSame($bob, $repository->find($bob->id));
            self::assertSame(['Alice', 'Bob', 'Carol', 'Dave'], array_map(
                static function (object $user): string {
                    self::assertInstanceOf(User::class, $user);

                    return $user->name;
                },
                $repository->findBy([], sort: ['name' => 1]),
            ));
            self::assertSame(['Alice'], array_map(
                static function (object $user): string {
                    self::assertInstanceOf(User::class, $user);

                    return $user->name;
                },
                $repository->findBy(['age' => 20]),
            ));

            $byId = $this->manager->findBy(User::class, ['id' => $bob->id]);
            self::assertCount(1, $byId);
            self::assertSame($bob, $byId[0]);
        });
    }

    #[Test]
    public function itPersistsAndEagerLoadsOneAndManyReferencesWithCycles(): void
    {
        $this->runInLoop(function (): void {
            $profile = new Profile();
            $profile->bio = 'Engineer';

            $postOne = new Post();
            $postOne->title = 'First post';
            $postTwo = new Post();
            $postTwo->title = 'Second post';

            $user = new User();
            $user->name = 'Alice';
            $user->age = 30;
            $user->profile = $profile;
            $user->posts = [$postOne, $postTwo];
            $postOne->author = $user;
            $postTwo->author = $user;

            $this->manager->persist($user);
            $this->manager->persist($profile);
            $this->manager->persist($postOne);
            $this->manager->persist($postTwo);
            $this->manager->flush();

            self::assertNotEmpty($profile->id);
            self::assertNotEmpty($postOne->id);
            self::assertNotEmpty($postTwo->id);

            $database = $this->client->selectDatabase($this->databaseName);
            $rawUser = $database->collection('User')->findOne(['_id' => $user->id]);
            self::assertNotNull($rawUser);
            self::assertSame($profile->id, $rawUser['profile']);
            self::assertSame([$postOne->id, $postTwo->id], $rawUser['post_ids']);

            $rawPost = $database->collection('posts')->findOne(['_id' => $postOne->id]);
            self::assertNotNull($rawPost);
            self::assertSame($user->id, $rawPost['author_id']);

            $this->manager->clear();

            $loaded = $this->manager->find(User::class, $user->id);
            self::assertInstanceOf(User::class, $loaded);
            self::assertInstanceOf(Profile::class, $loaded->profile);
            self::assertSame($profile->id, $loaded->profile->id);
            self::assertSame('Engineer', $loaded->profile->bio);
            self::assertCount(2, $loaded->posts);
            self::assertInstanceOf(Post::class, $loaded->posts[0]);
            self::assertInstanceOf(Post::class, $loaded->posts[1]);
            self::assertSame('First post', $loaded->posts[0]->title);
            self::assertSame('Second post', $loaded->posts[1]->title);
            self::assertSame($loaded, $loaded->posts[0]->author);
            self::assertSame($loaded, $loaded->posts[1]->author);

            $loaded->profile = null;
            $loaded->posts = [$loaded->posts[0]];
            $this->manager->flush();

            $rawUser = $database->collection('User')->findOne(['_id' => $user->id]);
            self::assertNotNull($rawUser);
            self::assertNull($rawUser['profile']);
            self::assertSame([$postOne->id], $rawUser['post_ids']);
        });
    }

    #[Test]
    public function itIgnoresMissingReferences(): void
    {
        $this->runInLoop(function (): void {
            $database = $this->client->selectDatabase($this->databaseName);
            $database->collection('User')->insertOne([
                '_id' => 'ghost-1',
                'name' => 'Ghost',
                'age_years' => 100,
                'email' => null,
                'profile' => 'missing-profile',
                'post_ids' => ['missing-post-1', 'missing-post-2'],
            ]);

            $ghost = $this->manager->find(User::class, 'ghost-1');
            self::assertInstanceOf(User::class, $ghost);
            self::assertSame('Ghost', $ghost->name);
            self::assertNull($ghost->profile);
            self::assertSame([], $ghost->posts);
        });
    }

    #[Test]
    public function itMapsEmbeddedArraysDatesAndNullValues(): void
    {
        $this->runInLoop(function (): void {
            $document = new EmbeddedDoc();
            $document->data = [
                'nested' => ['key' => 'value', 'count' => 3],
                'list' => ['a', 'b', 'c'],
            ];
            $document->metadata = ['tags' => ['one', 'two']];
            $document->seenAt = new DateTimeImmutable('2026-06-07 08:09:10');
            $document->optional = null;

            $this->manager->persist($document);
            $this->manager->flush();
            $id = $document->id;
            $this->manager->clear();

            $loaded = $this->manager->find(EmbeddedDoc::class, $id);
            self::assertInstanceOf(EmbeddedDoc::class, $loaded);
            self::assertSame($document->data, $loaded->data);
            self::assertSame($document->metadata, $loaded->metadata);
            self::assertInstanceOf(DateTimeImmutable::class, $loaded->seenAt);
            self::assertSame('2026-06-07 08:09:10', $loaded->seenAt->format('Y-m-d H:i:s'));
            self::assertNull($loaded->optional);
        });
    }

    #[Test]
    public function itPersistsAndHydratesInheritedDocument(): void
    {
        $this->runInLoop(function (): void {
            $document = new ChildDocument();
            $document->setBaseField('base value');
            $document->childField = 'child value';

            $this->manager->persist($document);
            $this->manager->flush();
            $id = $document->getId();

            self::assertMatchesRegularExpression('/^[0-9a-f]{24}$/', $id);

            $this->manager->clear();

            $loaded = $this->manager->find(ChildDocument::class, $id);
            self::assertInstanceOf(ChildDocument::class, $loaded);
            self::assertSame($id, $loaded->getId());
            self::assertSame('base value', $loaded->getBaseField());
            self::assertSame('child value', $loaded->childField);

            $found = $this->manager->findBy(ChildDocument::class, ['baseField' => 'base value']);
            self::assertCount(1, $found);
            self::assertSame($loaded, $found[0]);
        });
    }
}
