<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests;

use DateTime;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Renesans\MongoDb\Bson\ObjectId;
use Renesans\MongoDb\Odm\Internal\DocumentMapper;
use Renesans\MongoDb\Odm\MetadataFactory;
use Renesans\MongoDb\Odm\Tests\Fixtures\ChildDocument;
use Renesans\MongoDb\Odm\Tests\Fixtures\EmbeddedDoc;
use Renesans\MongoDb\Odm\Tests\Fixtures\ObjectIdUser;
use Renesans\MongoDb\Odm\Tests\Fixtures\Post;
use Renesans\MongoDb\Odm\Tests\Fixtures\Profile;
use Renesans\MongoDb\Odm\Tests\Fixtures\ReadonlyDoc;
use Renesans\MongoDb\Odm\Tests\Fixtures\StaticIgnoredDocument;
use Renesans\MongoDb\Odm\Tests\Fixtures\User;

final class MappingTest extends TestCase
{
    private MetadataFactory $factory;

    private DocumentMapper $mapper;

    protected function setUp(): void
    {
        $this->factory = new MetadataFactory();
        $this->mapper = new DocumentMapper($this->factory);
    }

    #[Test]
    public function itExtractsFieldsAndReferencesAndGeneratesStringId(): void
    {
        $metadata = $this->factory->getMetadata(User::class);
        $user = (new ReflectionClass(User::class))->newInstanceWithoutConstructor();
        $user->name = 'Alice';
        $user->age = 31;
        $user->email = null;
        $user->createdAt = new DateTimeImmutable('2026-01-02 03:04:05');

        $profile = (new ReflectionClass(Profile::class))->newInstanceWithoutConstructor();
        $profile->id = 'profile-1';
        $profile->bio = 'bio';
        $user->profile = $profile;

        $postOne = (new ReflectionClass(Post::class))->newInstanceWithoutConstructor();
        $postOne->id = 'post-1';
        $postOne->title = 'first';
        $postTwo = (new ReflectionClass(Post::class))->newInstanceWithoutConstructor();
        $postTwo->id = 'post-2';
        $postTwo->title = 'second';
        $user->posts = [$postOne, $postTwo];

        $document = $this->mapper->extract($user, $metadata, true);

        self::assertIsString($document['_id']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{24}$/', $document['_id']);
        self::assertSame($document['_id'], $user->id);
        self::assertSame('Alice', $document['name']);
        self::assertSame(31, $document['age_years']);
        self::assertNull($document['email']);
        self::assertSame($user->createdAt, $document['createdAt']);
        self::assertSame('profile-1', $document['profile']);
        self::assertSame(['post-1', 'post-2'], $document['post_ids']);
    }

    #[Test]
    public function itGeneratesObjectIdForObjectIdProperty(): void
    {
        $metadata = $this->factory->getMetadata(ObjectIdUser::class);
        $user = (new ReflectionClass(ObjectIdUser::class))->newInstanceWithoutConstructor();
        $user->name = 'Bob';

        $document = $this->mapper->extract($user, $metadata, true);

        self::assertInstanceOf(ObjectId::class, $document['_id']);
        self::assertSame($document['_id'], $user->id);
        self::assertSame('Bob', $document['name']);
    }

    #[Test]
    public function itExtractsOnlyMappedProperties(): void
    {
        $metadata = $this->factory->getMetadata(StaticIgnoredDocument::class);
        $documentObject = (new ReflectionClass(StaticIgnoredDocument::class))->newInstanceWithoutConstructor();
        $documentObject->name = 'Mapped';
        $documentObject->unmapped = 'Ignored';

        $document = $this->mapper->extract($documentObject, $metadata, true);

        self::assertSame(['_id', 'name'], array_keys($document));
        self::assertSame('Mapped', $document['name']);
    }

    #[Test]
    public function itExtractsEmbeddedArraysNullsAndDates(): void
    {
        $metadata = $this->factory->getMetadata(EmbeddedDoc::class);
        $object = (new ReflectionClass(EmbeddedDoc::class))->newInstanceWithoutConstructor();
        $object->id = 'embedded-1';
        $object->data = ['nested' => ['value' => 42, 'flag' => true], 'list' => [1, 2, 3]];
        $object->metadata = ['key' => 'value'];
        $object->seenAt = new DateTimeImmutable('2025-12-31 23:59:59');
        $object->optional = null;

        $document = $this->mapper->extract($object, $metadata);

        self::assertSame('embedded-1', $document['_id']);
        self::assertSame(['nested' => ['value' => 42, 'flag' => true], 'list' => [1, 2, 3]], $document['data']);
        self::assertSame(['key' => 'value'], $document['meta']);
        self::assertInstanceOf(DateTimeImmutable::class, $document['seenAt']);
        self::assertArrayHasKey('optional', $document);
        self::assertNull($document['optional']);
    }

    #[Test]
    public function itHydratesFieldsIntoObjectWithoutConstructor(): void
    {
        $metadata = $this->factory->getMetadata(User::class);
        $user = (new ReflectionClass(User::class))->newInstanceWithoutConstructor();
        $date = new DateTimeImmutable('2026-05-06 07:08:09');

        $this->mapper->hydrateFields($user, $metadata, [
            '_id' => 'user-1',
            'name' => 'Alice',
            'age_years' => 33,
            'email' => 'alice@example.com',
            'createdAt' => $date,
        ]);

        self::assertSame('user-1', $user->id);
        self::assertSame('Alice', $user->name);
        self::assertSame(33, $user->age);
        self::assertSame('alice@example.com', $user->email);
        self::assertSame($date, $user->createdAt);
        self::assertNull($user->profile);
        self::assertSame([], $user->posts);
    }

    #[Test]
    public function itHydratesInheritedProtectedProperties(): void
    {
        $metadata = $this->factory->getMetadata(ChildDocument::class);
        $document = (new ReflectionClass(ChildDocument::class))->newInstanceWithoutConstructor();

        $this->mapper->hydrateFields($document, $metadata, [
            '_id' => 'child-1',
            'base_field' => 'base',
            'childField' => 'child',
        ]);

        self::assertSame('child-1', $document->getId());
        self::assertSame('base', $document->getBaseField());
        self::assertSame('child', $document->childField);
    }

    #[Test]
    public function itHydratesReadonlyProperties(): void
    {
        $metadata = $this->factory->getMetadata(ReadonlyDoc::class);
        $document = (new ReflectionClass(ReadonlyDoc::class))->newInstanceWithoutConstructor();

        $this->mapper->hydrateFields($document, $metadata, [
            '_id' => 'readonly-1',
            'title' => 'Readonly title',
        ]);

        self::assertSame('readonly-1', $document->id);
        self::assertSame('Readonly title', $document->title);
    }

    #[Test]
    public function itConvertsBsonDateLikeObjectToDateTimeImmutable(): void
    {
        $metadata = $this->factory->getMetadata(EmbeddedDoc::class);
        $object = (new ReflectionClass(EmbeddedDoc::class))->newInstanceWithoutConstructor();
        $dateLike = new class () {
            public function toDateTime(): DateTime
            {
                return new DateTime('2024-02-03 04:05:06');
            }
        };

        $this->mapper->hydrateFields($object, $metadata, [
            '_id' => 'embedded-2',
            'seenAt' => $dateLike,
            'data' => ['date' => $dateLike],
        ]);

        self::assertInstanceOf(DateTimeImmutable::class, $object->seenAt);
        self::assertSame('2024-02-03 04:05:06', $object->seenAt->format('Y-m-d H:i:s'));
        self::assertInstanceOf(DateTimeImmutable::class, $object->data['date']);
    }

    #[Test]
    public function itNormalizesIdsForQueries(): void
    {
        $stringMetadata = $this->factory->getMetadata(User::class);
        $objectIdMetadata = $this->factory->getMetadata(ObjectIdUser::class);
        $hex = '507f1f77bcf86cd799439011';
        $objectId = ObjectId::fromHex($hex);

        self::assertSame($hex, $this->mapper->normalizeIdForQuery($stringMetadata, $objectId));
        self::assertSame($hex, $this->mapper->normalizeIdForQuery($stringMetadata, $hex));
        self::assertInstanceOf(ObjectId::class, $this->mapper->normalizeIdForQuery($objectIdMetadata, $hex));
        self::assertSame($objectId->toHex(), $this->mapper->normalizeIdForQuery($objectIdMetadata, $objectId)->toHex());
        self::assertSame($hex, $this->mapper->canonicalId($objectId));
    }

    #[Test]
    public function itMapsCriteriaAndSort(): void
    {
        $metadata = $this->factory->getMetadata(User::class);
        $profile = (new ReflectionClass(Profile::class))->newInstanceWithoutConstructor();
        $profile->id = 'profile-1';

        $mapped = $this->mapper->mapCriteria($metadata, [
            'id' => 'user-1',
            'name' => 'Alice',
            'age' => ['$gt' => 18],
            'profile' => $profile,
            'email' => 'alice@example.com',
            '$or' => [
                ['name' => 'Bob'],
                ['age' => ['$lt' => 40]],
            ],
        ]);

        self::assertSame([
            '_id' => 'user-1',
            'name' => 'Alice',
            'age_years' => ['$gt' => 18],
            'profile' => 'profile-1',
            'email' => 'alice@example.com',
            '$or' => [
                ['name' => 'Bob'],
                ['age_years' => ['$lt' => 40]],
            ],
        ], $mapped);

        self::assertSame(
            ['age_years' => -1, '_id' => 1, 'name' => 1],
            $this->mapper->mapSort($metadata, ['age' => -1, 'id' => 1, 'name' => 1]),
        );
    }

    #[Test]
    public function itBuildsComparableSnapshots(): void
    {
        $date = new DateTimeImmutable('2026-01-01 00:00:00');
        $sameDate = new DateTime('2026-01-01 00:00:00');

        $first = $this->mapper->snapshot([
            '_id' => 'a',
            'age_years' => 20,
            'seenAt' => $date,
            'data' => ['a' => 1, 'b' => [2, 3]],
        ]);
        $second = $this->mapper->snapshot([
            '_id' => 'b',
            'age_years' => 20,
            'seenAt' => $sameDate,
            'data' => ['a' => 1, 'b' => [2, 3]],
        ]);
        $changed = $this->mapper->snapshot([
            '_id' => 'a',
            'age_years' => 21,
            'seenAt' => $date,
            'data' => ['a' => 1, 'b' => [2, 3]],
        ]);

        self::assertSame($first, $second);
        self::assertNotSame($first, $changed);
        self::assertArrayNotHasKey('_id', $first);
    }
}
