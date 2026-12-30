<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Attribute\ManyToOne;
use Renesans\Orm\Attribute\OneToMany;
use Renesans\Orm\Exception\MappingException;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\ClassMetadata;
use Renesans\Orm\Metadata\MetadataFactory;
use Renesans\Orm\Tests\Fixtures\ChildEntity;
use Renesans\Orm\Tests\Fixtures\CompositeKey;
use Renesans\Orm\Tests\Fixtures\DuplicateColumnEntity;
use Renesans\Orm\Tests\Fixtures\GeneratedCompositeEntity;
use Renesans\Orm\Tests\Fixtures\MissingTargetEntity;
use Renesans\Orm\Tests\Fixtures\NoIdEntity;
use Renesans\Orm\Tests\Fixtures\NotAnEntity;
use Renesans\Orm\Tests\Fixtures\ParentMapped;
use Renesans\Orm\Tests\Fixtures\Post;
use Renesans\Orm\Tests\Fixtures\Profile;
use Renesans\Orm\Tests\Fixtures\Tag;
use Renesans\Orm\Tests\Fixtures\TwoVersionEntity;
use Renesans\Orm\Tests\Fixtures\User;
use Renesans\Orm\Tests\Fixtures\BadFetchEntity;
use Renesans\Orm\Tests\Fixtures\BadMappedByEntity;
use Renesans\Orm\Tests\Fixtures\WrongMappedByTargetEntity;

final class MetadataFactoryTest extends TestCase
{
    #[Test]
    public function itMapsUserEntityAndAssociations(): void
    {
        $factory = new MetadataFactory();
        $metadata = $factory->getMetadata(User::class);

        self::assertSame($metadata, $factory->getMetadata(User::class));
        self::assertSame(User::class, $metadata->className);
        self::assertSame('users', $metadata->tableName);
        self::assertSame(['id'], $metadata->idProperties);
        self::assertNull($metadata->versionProperty);
        self::assertSame('id', $metadata->getSingleIdentifierProperty());

        $id = $metadata->getProperty('id');
        self::assertNotNull($id);
        self::assertTrue($id->primary);
        self::assertTrue($id->generated);
        self::assertSame('int', $id->type);
        self::assertSame('id', $id->columnName);

        $name = $metadata->getProperty('name');
        self::assertNotNull($name);
        self::assertSame('name', $name->columnName);
        self::assertSame('string', $name->type);
        self::assertSame(100, $name->length);
        self::assertFalse($name->nullable);

        $email = $metadata->getProperty('email');
        self::assertNotNull($email);
        self::assertTrue($email->nullable);
        self::assertSame(150, $email->length);

        $meta = $metadata->getProperty('meta');
        self::assertNotNull($meta);
        self::assertSame('json', $meta->type);
        self::assertTrue($meta->nullable);

        $createdAt = $metadata->getProperty('createdAt');
        self::assertNotNull($createdAt);
        self::assertSame('created_at', $createdAt->columnName);
        self::assertSame('datetime', $createdAt->type);

        self::assertSame('name', $metadata->getColumnName('name'));
        self::assertSame('name', $metadata->getPropertyNameByColumn('name'));
        self::assertNull($metadata->getProperty('missing'));
        self::assertNull($metadata->getAssociation('missing'));
        self::assertTrue($metadata->isIdentifier('id'));
        self::assertFalse($metadata->isIdentifier('name'));
        self::assertSame(['id'], $metadata->getIdentifierColumnNames());

        $posts = $metadata->getAssociation('posts');
        self::assertNotNull($posts);
        self::assertSame(AssociationMetadata::ONE_TO_MANY, $posts->type);
        self::assertSame(Post::class, $posts->targetEntity);
        self::assertSame('author', $posts->mappedBy);
        self::assertSame(['persist'], $posts->cascade);
        self::assertFalse($posts->orphanRemoval);
        self::assertSame('lazy', $posts->fetch);
        self::assertFalse($posts->owning);
        self::assertFalse($posts->isOwning());
        self::assertFalse($posts->isToOne());
        self::assertTrue($posts->isToMany());
        self::assertTrue($posts->hasCascade('persist'));
        self::assertFalse($posts->hasCascade('remove'));

        $profile = $metadata->getAssociation('profile');
        self::assertNotNull($profile);
        self::assertSame(AssociationMetadata::ONE_TO_ONE, $profile->type);
        self::assertSame(Profile::class, $profile->targetEntity);
        self::assertSame('user', $profile->mappedBy);
        self::assertFalse($profile->owning);
        self::assertNull($profile->columnName);

        $tags = $metadata->getAssociation('tags');
        self::assertNotNull($tags);
        self::assertSame(AssociationMetadata::MANY_TO_MANY, $tags->type);
        self::assertSame(Tag::class, $tags->targetEntity);
        self::assertSame('users', $tags->inversedBy);
        self::assertTrue($tags->owning);
        self::assertSame('users_tags', $tags->joinTable);
        self::assertSame(['users_id'], $tags->joinColumns);
        self::assertSame(['tags_id'], $tags->inverseJoinColumns);
        self::assertSame(['persist'], $tags->cascade);
        self::assertSame('users_id', $tags->getJoinColumn());
        self::assertSame('tags_id', $tags->getInverseJoinColumn());
    }

    #[Test]
    public function itMapsPostVersionAndOwningAssociations(): void
    {
        $factory = new MetadataFactory();
        $metadata = $factory->getMetadata(Post::class);

        self::assertSame('posts', $metadata->tableName);
        self::assertSame('version', $metadata->versionProperty);
        $version = $metadata->getProperty('version');
        self::assertNotNull($version);
        self::assertTrue($version->isVersion);
        self::assertSame('int', $version->type);
        self::assertSame($version, $metadata->getVersionProperty());

        $body = $metadata->getProperty('body');
        self::assertNotNull($body);
        self::assertSame('text', $body->type);
        self::assertTrue($body->nullable);

        $author = $metadata->getAssociation('author');
        self::assertNotNull($author);
        self::assertSame(AssociationMetadata::MANY_TO_ONE, $author->type);
        self::assertSame(User::class, $author->targetEntity);
        self::assertTrue($author->owning);
        self::assertTrue($author->nullable);
        self::assertSame('author_id', $author->columnName);
        self::assertSame('posts', $author->inversedBy);
        self::assertSame('author_id', $metadata->getColumnName('author'));

        $comments = $metadata->getAssociation('comments');
        self::assertNotNull($comments);
        self::assertSame(AssociationMetadata::ONE_TO_MANY, $comments->type);
        self::assertSame('post', $comments->mappedBy);
        self::assertSame(['id' => 'ASC'], $comments->orderBy);
        self::assertTrue($comments->orphanRemoval);

        $tags = $metadata->getAssociation('tags');
        self::assertNotNull($tags);
        self::assertSame('posts_tags', $tags->joinTable);
        self::assertSame(['posts_id'], $tags->joinColumns);
        self::assertSame(['tags_id'], $tags->inverseJoinColumns);
        self::assertTrue($tags->owning);
    }

    #[Test]
    public function itMapsOneToOneOwningSideAndInverseManyToMany(): void
    {
        $factory = new MetadataFactory();

        $profile = $factory->getMetadata(Profile::class);
        $user = $profile->getAssociation('user');
        self::assertNotNull($user);
        self::assertSame(AssociationMetadata::ONE_TO_ONE, $user->type);
        self::assertSame(User::class, $user->targetEntity);
        self::assertTrue($user->owning);
        self::assertSame('profile', $user->inversedBy);
        self::assertSame('user_id', $user->columnName);
        self::assertSame('user_id', $profile->getColumnName('user'));

        $tag = $factory->getMetadata(Tag::class);
        $posts = $tag->getAssociation('posts');
        self::assertNotNull($posts);
        self::assertSame(AssociationMetadata::MANY_TO_MANY, $posts->type);
        self::assertSame(Post::class, $posts->targetEntity);
        self::assertSame('tags', $posts->mappedBy);
        self::assertFalse($posts->owning);
        self::assertSame('posts_tags', $posts->joinTable);
        self::assertSame(['posts_id'], $posts->joinColumns);
        self::assertSame(['tags_id'], $posts->inverseJoinColumns);

        $users = $tag->getAssociation('users');
        self::assertNotNull($users);
        self::assertSame('users_tags', $users->joinTable);
        self::assertFalse($users->owning);
    }

    #[Test]
    public function itMapsCompositePrimaryKey(): void
    {
        $metadata = (new MetadataFactory())->getMetadata(CompositeKey::class);

        self::assertSame(['tenant', 'code'], $metadata->idProperties);
        self::assertNull($metadata->getSingleIdentifierProperty());
        self::assertSame(['tenant', 'code'], $metadata->getIdentifierColumnNames());
        $tenant = $metadata->getProperty('tenant');
        self::assertNotNull($tenant);
        self::assertSame('tenant', $tenant->columnName);
        self::assertTrue($tenant->primary);
        $code = $metadata->getProperty('code');
        self::assertNotNull($code);
        self::assertSame('code', $code->columnName);
        self::assertTrue($code->primary);
        $value = $metadata->getProperty('value');
        self::assertNotNull($value);
        self::assertSame('value', $value->columnName);
        self::assertFalse($value->primary);
    }

    #[Test]
    public function itMapsInheritedPropertiesFromParentClass(): void
    {
        $metadata = (new MetadataFactory())->getMetadata(ChildEntity::class);

        self::assertSame('child_entities', $metadata->tableName);
        self::assertSame(['id'], $metadata->idProperties);
        $note = $metadata->getProperty('note');
        self::assertNotNull($note);
        self::assertSame('note', $note->columnName);
        self::assertSame(ParentMapped::class, $note->declaringClass);
        self::assertTrue($note->nullable);
        self::assertNotNull($metadata->getProperty('title'));
    }

    #[Test]
    public function itRejectsInvalidEntityMappings(): void
    {
        $factory = new MetadataFactory();

        foreach ([
            NotAnEntity::class,
            NoIdEntity::class,
            DuplicateColumnEntity::class,
            MissingTargetEntity::class,
            BadFetchEntity::class,
            BadMappedByEntity::class,
            WrongMappedByTargetEntity::class,
            TwoVersionEntity::class,
            GeneratedCompositeEntity::class,
            'Renesans\\Orm\\Tests\\Fixtures\\DoesNotExist',
        ] as $class) {
            $thrown = false;

            try {
                $factory->getMetadata($class);
            } catch (MappingException) {
                $thrown = true;
            }

            self::assertTrue($thrown, "Expected MappingException for {$class}");
        }
    }

    #[Test]
    public function itValidatesAttributeArguments(): void
    {
        $cases = [
            static fn () => new Column(type: 'invalid'),
            static fn () => new Column(type: 'int', generated: true),
            static fn () => new Column(type: 'int', length: 0),
            static fn () => new Column(type: 'int', precision: 2, scale: 5),
            static fn () => new Column(type: 'int', name: ''),
            static fn () => new ManyToOne(targetEntity: User::class, cascade: ['invalid']),
            static fn () => new ManyToOne(targetEntity: User::class, fetch: 'sometimes'),
            static fn () => new OneToMany(targetEntity: Post::class, mappedBy: 'author', fetch: 'never'),
            static fn () => new OneToMany(targetEntity: Post::class, mappedBy: ''),
        ];

        foreach ($cases as $case) {
            $thrown = false;

            try {
                $case();
            } catch (MappingException) {
                $thrown = true;
            }

            self::assertTrue($thrown);
        }
    }

    #[Test]
    public function itSharesAttributeMetadataBetweenFactoryInstances(): void
    {
        $first = (new MetadataFactory())->getMetadata(User::class);
        $second = (new MetadataFactory())->getMetadata('\\' . User::class);

        self::assertSame($first, $second);
        self::assertSame('users', $second->tableName);
    }

    #[Test]
    public function itClearsSharedMetadataCache(): void
    {
        $firstFactory = new MetadataFactory();
        $first = $firstFactory->getMetadata(User::class);
        $second = (new MetadataFactory())->getMetadata(User::class);

        self::assertSame($first, $second);

        $firstFactory->clearCache();
        $third = (new MetadataFactory())->getMetadata(User::class);

        self::assertNotSame($second, $third);
    }
}
