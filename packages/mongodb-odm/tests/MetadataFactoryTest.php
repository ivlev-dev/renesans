<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\MongoDb\Odm\Exception\OdmException;
use Renesans\MongoDb\Odm\MetadataFactory;
use Renesans\MongoDb\Odm\Tests\Fixtures\ChildDocument;
use Renesans\MongoDb\Odm\Tests\Fixtures\DuplicateFieldDocument;
use Renesans\MongoDb\Odm\Tests\Fixtures\InvalidCollectionDocument;
use Renesans\MongoDb\Odm\Tests\Fixtures\MissingReferenceDocument;
use Renesans\MongoDb\Odm\Tests\Fixtures\NoDocument;
use Renesans\MongoDb\Odm\Tests\Fixtures\NoIdDocument;
use Renesans\MongoDb\Odm\Tests\Fixtures\ObjectIdUser;
use Renesans\MongoDb\Odm\Tests\Fixtures\Post;
use Renesans\MongoDb\Odm\Tests\Fixtures\Profile;
use Renesans\MongoDb\Odm\Tests\Fixtures\StaticIgnoredDocument;
use Renesans\MongoDb\Odm\Tests\Fixtures\TwoIdDocument;
use Renesans\MongoDb\Odm\Tests\Fixtures\User;

final class MetadataFactoryTest extends TestCase
{
    #[Test]
    public function itBuildsMetadataForDocumentWithDefaultCollection(): void
    {
        $factory = new MetadataFactory();
        $metadata = $factory->getMetadata(User::class);

        self::assertSame(User::class, $metadata->entityClass);
        self::assertSame('User', $metadata->getCollection());
        self::assertSame('id', $metadata->getIdProperty());
        self::assertTrue($metadata->getIdIsString());
        self::assertSame('_id', $metadata->getFieldName('id'));
        self::assertSame('name', $metadata->getFieldName('name'));
        self::assertSame('age_years', $metadata->getFieldName('age'));
        self::assertSame('post_ids', $metadata->getFieldName('posts'));
        self::assertSame(
            ['name' => 'name', 'age' => 'age_years', 'email' => 'email', 'createdAt' => 'createdAt'],
            $metadata->getFieldMap(),
        );
        self::assertSame(
            ['id', 'name', 'age', 'email', 'createdAt', 'profile', 'posts'],
            $metadata->getProperties(),
        );

        $profileReference = $metadata->getReference('profile');
        self::assertNotNull($profileReference);
        self::assertSame(Profile::class, $profileReference->targetClass);
        self::assertSame('profile', $profileReference->name);
        self::assertFalse($profileReference->many);
        self::assertSame('profile', $metadata->getFieldName('profile'));

        $postsReference = $metadata->getReference('posts');
        self::assertNotNull($postsReference);
        self::assertSame(Post::class, $postsReference->targetClass);
        self::assertSame('post_ids', $postsReference->name);
        self::assertTrue($postsReference->many);
        self::assertNull($metadata->getReference('name'));
    }

    #[Test]
    public function itUsesCustomCollectionAndDetectsObjectIdProperty(): void
    {
        $factory = new MetadataFactory();

        self::assertSame('profiles', $factory->getMetadata(Profile::class)->getCollection());
        self::assertSame('posts', $factory->getMetadata(Post::class)->getCollection());
        self::assertSame('object_id_users', $factory->getMetadata(ObjectIdUser::class)->getCollection());
        self::assertFalse($factory->getMetadata(ObjectIdUser::class)->getIdIsString());
    }

    #[Test]
    public function itCachesMetadataPerClass(): void
    {
        $factory = new MetadataFactory();
        $first = $factory->getMetadata(User::class);
        $second = $factory->getMetadata('\\' . User::class);

        self::assertSame($first, $second);
    }

    #[Test]
    public function itSupportsInheritedProperties(): void
    {
        $factory = new MetadataFactory();
        $metadata = $factory->getMetadata(ChildDocument::class);

        self::assertSame('child_documents', $metadata->getCollection());
        self::assertSame('id', $metadata->getIdProperty());
        self::assertSame('base_field', $metadata->getFieldName('baseField'));
        self::assertSame('childField', $metadata->getFieldName('childField'));
        self::assertSame(['id', 'baseField', 'childField'], $metadata->getProperties());
    }

    #[Test]
    public function itIgnoresStaticAndUnmappedProperties(): void
    {
        $metadata = (new MetadataFactory())->getMetadata(StaticIgnoredDocument::class);

        self::assertSame(['id', 'name'], $metadata->getProperties());
        self::assertSame(['name' => 'name'], $metadata->getFieldMap());
    }

    #[Test]
    public function itThrowsForUnknownProperty(): void
    {
        $metadata = (new MetadataFactory())->getMetadata(User::class);

        $this->expectException(OdmException::class);
        $metadata->getFieldName('missing');
    }

    #[Test]
    public function itThrowsForNonExistentClass(): void
    {
        $this->expectException(OdmException::class);
        (new MetadataFactory())->getMetadata('Renesans\\MongoDb\\Odm\\Tests\\Fixtures\\DoesNotExist');
    }

    #[Test]
    public function itThrowsForEmptyClassName(): void
    {
        $this->expectException(OdmException::class);
        (new MetadataFactory())->getMetadata('');
    }

    #[Test]
    public function itThrowsWithoutDocumentAttribute(): void
    {
        $this->expectException(OdmException::class);
        (new MetadataFactory())->getMetadata(NoDocument::class);
    }

    #[Test]
    public function itThrowsWithoutIdProperty(): void
    {
        $this->expectException(OdmException::class);
        (new MetadataFactory())->getMetadata(NoIdDocument::class);
    }

    #[Test]
    public function itThrowsWithMultipleIdProperties(): void
    {
        $this->expectException(OdmException::class);
        (new MetadataFactory())->getMetadata(TwoIdDocument::class);
    }

    #[Test]
    public function itThrowsWithDuplicateFieldNames(): void
    {
        $this->expectException(OdmException::class);
        (new MetadataFactory())->getMetadata(DuplicateFieldDocument::class);
    }

    #[Test]
    public function itThrowsWhenReferenceTargetIsMissing(): void
    {
        $this->expectException(OdmException::class);
        (new MetadataFactory())->getMetadata(MissingReferenceDocument::class);
    }

    #[Test]
    public function itThrowsWithInvalidCollectionName(): void
    {
        $this->expectException(OdmException::class);
        (new MetadataFactory())->getMetadata(InvalidCollectionDocument::class);
    }

    #[Test]
    public function itSharesMetadataBetweenFactoryInstances(): void
    {
        $first = (new MetadataFactory())->getMetadata(User::class);
        $second = (new MetadataFactory())->getMetadata('\\' . User::class);

        self::assertSame($first, $second);
        self::assertSame('User', $second->getCollection());
    }
}
