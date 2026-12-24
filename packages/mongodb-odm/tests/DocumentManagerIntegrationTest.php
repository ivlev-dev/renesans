<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\MongoDb\Bson\ObjectId;
use Renesans\MongoDb\Odm\Exception\OdmException;
use Renesans\MongoDb\Odm\Tests\Fixtures\ObjectIdUser;
use Renesans\MongoDb\Odm\Tests\Fixtures\User;

final class DocumentManagerIntegrationTest extends MongoIntegrationTestCase
{
    #[Test]
    public function itInsertsAndFindsDocumentWithIdentityMap(): void
    {
        $this->runInLoop(function (): void {
            $user = new User();
            $user->name = 'Alice';
            $user->age = 30;
            $user->email = 'alice@example.com';

            self::assertFalse($this->manager->contains($user));
            $this->manager->persist($user);
            $this->manager->flush();

            self::assertTrue($this->manager->contains($user));
            self::assertMatchesRegularExpression('/^[0-9a-f]{24}$/', $user->id);

            $found = $this->manager->find(User::class, $user->id);
            self::assertInstanceOf(User::class, $found);
            self::assertSame($user, $found);
            self::assertSame('Alice', $found->name);
            self::assertSame(30, $found->age);
            self::assertSame('alice@example.com', $found->email);

            $raw = $this->client
                ->selectDatabase($this->databaseName)
                ->collection('User')
                ->findOne(['_id' => $user->id]);

            self::assertNotNull($raw);
            self::assertSame('Alice', $raw['name']);
            self::assertSame(30, $raw['age_years']);
            self::assertSame('alice@example.com', $raw['email']);
        });
    }

    #[Test]
    public function itGeneratesAndFindsObjectIdDocument(): void
    {
        $this->runInLoop(function (): void {
            $user = new ObjectIdUser();
            $user->name = 'Bob';

            $this->manager->persist($user);
            $this->manager->flush();

            $userId = $user->id;
            self::assertInstanceOf(ObjectId::class, $userId);

            $found = $this->manager->find(ObjectIdUser::class, $userId);
            self::assertInstanceOf(ObjectIdUser::class, $found);
            self::assertSame($user, $found);

            $this->manager->clear();
            self::assertFalse($this->manager->contains($user));

            $loadedById = $this->manager->find(ObjectIdUser::class, $userId);
            self::assertInstanceOf(ObjectIdUser::class, $loadedById);
            $loadedId = $loadedById->id;
            self::assertNotNull($loadedId);
            self::assertNotSame($user, $loadedById);
            self::assertSame($userId->toHex(), $loadedId->toHex());
            self::assertSame('Bob', $loadedById->name);

            $this->manager->clear();
            $loadedByHex = $this->manager->find(ObjectIdUser::class, $userId->toHex());
            self::assertInstanceOf(ObjectIdUser::class, $loadedByHex);
            $loadedHexId = $loadedByHex->id;
            self::assertNotNull($loadedHexId);
            self::assertSame($userId->toHex(), $loadedHexId->toHex());
        });
    }

    #[Test]
    public function itUpdatesOnlyChangedFieldsAndFlushesOnlyChanges(): void
    {
        $this->runInLoop(function (): void {
            $user = new User();
            $user->name = 'Alice';
            $user->age = 30;
            $user->email = 'alice@example.com';
            $this->manager->persist($user);
            $this->manager->flush();
            $id = $user->id;

            $this->manager->clear();
            $loaded = $this->manager->find(User::class, $id);
            self::assertInstanceOf(User::class, $loaded);

            $collection = $this->client->selectDatabase($this->databaseName)->collection('User');
            $collection->updateOne(['_id' => $id], ['$set' => ['age_years' => 99]]);

            $this->manager->flush();

            $raw = $collection->findOne(['_id' => $id]);
            self::assertNotNull($raw);
            self::assertSame(99, $raw['age_years']);

            $loaded->name = 'Alicia';
            $this->manager->flush();

            $raw = $collection->findOne(['_id' => $id]);
            self::assertNotNull($raw);
            self::assertSame('Alicia', $raw['name']);
            self::assertSame(99, $raw['age_years']);
            self::assertSame('alice@example.com', $raw['email']);

            $loaded->age = 31;
            $this->manager->flush();

            $raw = $collection->findOne(['_id' => $id]);
            self::assertNotNull($raw);
            self::assertSame(31, $raw['age_years']);

            $this->manager->flush();

            $rawAgain = $collection->findOne(['_id' => $id]);
            self::assertSame($raw, $rawAgain);
        });
    }

    #[Test]
    public function itRemovesDocumentsAndClearsIdentityMap(): void
    {
        $this->runInLoop(function (): void {
            $first = new User();
            $first->name = 'First';
            $second = new User();
            $second->name = 'Second';

            $this->manager->persist($first);
            $this->manager->persist($second);
            $this->manager->flush();

            $this->manager->remove($first);
            self::assertFalse($this->manager->contains($first));
            $this->manager->flush();

            self::assertNull($this->manager->find(User::class, $first->id));

            $remaining = $this->manager->find(User::class, $second->id);
            self::assertSame($second, $remaining);
            self::assertCount(1, $this->manager->findAll(User::class));

            $this->manager->clear();
            self::assertFalse($this->manager->contains($second));

            $reloaded = $this->manager->find(User::class, $second->id);
            self::assertInstanceOf(User::class, $reloaded);
            self::assertNotSame($second, $reloaded);
            self::assertSame('Second', $reloaded->name);
        });
    }

    #[Test]
    public function itRejectsUnsafeCriteriaAndSortThroughManager(): void
    {
        $cases = [
            '$where' => ['$where' => 'sleep(5000)'],
            '$expr' => ['$expr' => ['$gt' => [1, 2]]],
            '$function' => ['$function' => ['body' => 'return 1']],
        ];

        foreach ($cases as $operator => $criteria) {
            try {
                $this->manager->findBy(User::class, $criteria);
                self::fail('Criteria with "' . $operator . '" was accepted');
            } catch (OdmException $exception) {
                self::assertStringContainsString($operator, $exception->getMessage());
            }
        }

        try {
            $this->manager->findOneBy(User::class, ['email' => ['$ne' => null, 'role' => 'admin']]);
            self::fail('Criteria mixing operators with literals was accepted');
        } catch (OdmException $exception) {
            self::assertStringContainsString('mixes operators', $exception->getMessage());
        }

        try {
            $this->manager->count(User::class, ['passwordHash' => 'secret']);
            self::fail('Criteria on an unmapped field was accepted');
        } catch (OdmException $exception) {
            self::assertStringContainsString('is not mapped', $exception->getMessage());
        }

        try {
            $this->manager->findBy(User::class, [], sort: ['name' => ['$where' => 'sleep(5000)']]);
            self::fail('Sort with an operator document was accepted');
        } catch (OdmException $exception) {
            self::assertStringContainsString('Sort operator "$where"', $exception->getMessage());
        }
    }

    #[Test]
    public function itQueriesWithWhitelistedOperatorsThroughManager(): void
    {
        $this->runInLoop(function (): void {
            $user = new User();
            $user->name = 'Alice';
            $user->age = 30;
            $this->manager->persist($user);
            $this->manager->flush();
            $id = $user->id;
            $this->manager->clear();

            $found = $this->manager->findBy(
                User::class,
                [
                    'name' => ['$regex' => '^A', '$options' => 'i'],
                    'age' => ['$gte' => 18, '$lt' => 65],
                    'email' => ['$exists' => true],
                ],
                sort: ['age' => -1],
            );
            self::assertCount(1, $found);
            self::assertInstanceOf(User::class, $found[0]);
            self::assertSame($id, $found[0]->id);

            self::assertSame(1, $this->manager->count(User::class, ['$or' => [['name' => 'Alice'], ['age' => 99]]]));
            self::assertSame(
                0,
                $this->manager->count(User::class, ['age' => ['$gte' => 18], 'name' => ['$ne' => 'Alice']]),
            );
        });
    }

    #[Test]
    public function itCancelsRemovalWhenPersistedAgain(): void
    {
        $this->runInLoop(function (): void {
            $user = new User();
            $user->name = 'Keep';
            $this->manager->persist($user);
            $this->manager->flush();
            $id = $user->id;

            $this->manager->remove($user);
            $this->manager->persist($user);
            $this->manager->flush();

            self::assertSame($user, $this->manager->find(User::class, $id));
        });
    }
}
