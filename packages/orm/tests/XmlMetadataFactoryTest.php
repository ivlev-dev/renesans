<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/Fixtures/XmlTempFiles.php';
require_once __DIR__ . '/Fixtures/XmlEntities.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Orm\Exception\MappingException;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\MetadataFactory;
use Renesans\Orm\Metadata\Xml\XmlMappingLoader;
use Renesans\Orm\Tests\Fixtures\User;
use Renesans\Orm\Tests\Fixtures\XmlComment;
use Renesans\Orm\Tests\Fixtures\XmlPost;
use Renesans\Orm\Tests\Fixtures\XmlProfile;
use Renesans\Orm\Tests\Fixtures\XmlTag;
use Renesans\Orm\Tests\Fixtures\XmlTempFiles;
use Renesans\Orm\Tests\Fixtures\XmlUser;

final class XmlMetadataFactoryTest extends TestCase
{
    use XmlTempFiles;

    protected function tearDown(): void
    {
        $this->cleanupXmlTempFiles();
        parent::tearDown();
    }

    #[Test]
    public function itMapsClassWithoutAttributesThroughXml(): void
    {
        $loader = new XmlMappingLoader([__DIR__ . '/Fixtures/xml/entities.xml']);
        $factory = new MetadataFactory(null, $loader);
        self::assertSame($loader, $factory->getXmlLoader());

        $user = $factory->getMetadata(XmlUser::class);
        self::assertSame(XmlUser::class, $user->className);
        self::assertSame('xml_users', $user->tableName);
        self::assertSame(['id'], $user->idProperties);
        self::assertSame('version', $user->versionProperty);

        $id = $user->getProperty('id');
        self::assertNotNull($id);
        self::assertSame('id', $id->columnName);
        self::assertSame('int', $id->type);
        self::assertTrue($id->primary);
        self::assertTrue($id->generated);

        $name = $user->getProperty('name');
        self::assertNotNull($name);
        self::assertSame('name', $name->columnName);
        self::assertSame('string', $name->type);
        self::assertSame(100, $name->length);
        self::assertFalse($name->nullable);
        self::assertFalse($name->unique);
        self::assertSame(XmlUser::class, $name->declaringClass);

        $bio = $user->getProperty('bio');
        self::assertNotNull($bio);
        self::assertSame('bio', $bio->columnName);
        self::assertSame('text', $bio->type);
        self::assertTrue($bio->nullable);

        $version = $user->getProperty('version');
        self::assertNotNull($version);
        self::assertTrue($version->isVersion);
        self::assertSame($version, $user->getVersionProperty());
        self::assertSame('int', $version->type);

        $profile = $user->getAssociation('profile');
        self::assertNotNull($profile);
        self::assertSame(AssociationMetadata::ONE_TO_ONE, $profile->type);
        self::assertSame(XmlProfile::class, $profile->targetEntity);
        self::assertSame('user', $profile->mappedBy);
        self::assertNull($profile->columnName);
        self::assertFalse($profile->owning);
        self::assertFalse($profile->orphanRemoval);
        self::assertSame('lazy', $profile->fetch);

        $posts = $user->getAssociation('posts');
        self::assertNotNull($posts);
        self::assertSame(AssociationMetadata::ONE_TO_MANY, $posts->type);
        self::assertSame(XmlPost::class, $posts->targetEntity);
        self::assertSame('author', $posts->mappedBy);
        self::assertSame(['persist', 'remove'], $posts->cascade);
        self::assertTrue($posts->orphanRemoval);
        self::assertSame(['id' => 'ASC', 'title' => 'DESC'], $posts->orderBy);
        self::assertFalse($posts->owning);

        $tags = $user->getAssociation('tags');
        self::assertNotNull($tags);
        self::assertSame(AssociationMetadata::MANY_TO_MANY, $tags->type);
        self::assertSame(XmlTag::class, $tags->targetEntity);
        self::assertTrue($tags->owning);
        self::assertSame('xml_user_tags', $tags->joinTable);
        self::assertSame(['xml_user_id'], $tags->joinColumns);
        self::assertSame(['xml_tag_id'], $tags->inverseJoinColumns);
        self::assertSame(['persist', 'remove'], $tags->cascade);

        $profileMetadata = $factory->getMetadata(XmlProfile::class);
        $profileUser = $profileMetadata->getAssociation('user');
        self::assertNotNull($profileUser);
        self::assertSame(AssociationMetadata::ONE_TO_ONE, $profileUser->type);
        self::assertTrue($profileUser->owning);
        self::assertSame('user_id', $profileUser->columnName);
        self::assertSame('profile', $profileUser->inversedBy);

        $postMetadata = $factory->getMetadata(XmlPost::class);
        self::assertSame(5, $postMetadata->getProperty('views')?->default);
        $author = $postMetadata->getAssociation('author');
        self::assertNotNull($author);
        self::assertSame(AssociationMetadata::MANY_TO_ONE, $author->type);
        self::assertTrue($author->owning);
        self::assertTrue($author->nullable);
        self::assertSame('author_id', $author->columnName);
        self::assertSame('posts', $author->inversedBy);
        self::assertSame(['persist'], $author->cascade);

        $comments = $postMetadata->getAssociation('comments');
        self::assertNotNull($comments);
        self::assertSame('eager', $comments->fetch);
        self::assertSame(['id' => 'ASC'], $comments->orderBy);

        $commentMetadata = $factory->getMetadata(XmlComment::class);
        $post = $commentMetadata->getAssociation('post');
        self::assertNotNull($post);
        self::assertSame('post_id', $post->columnName);

        $tagMetadata = $factory->getMetadata(XmlTag::class);
        $users = $tagMetadata->getAssociation('users');
        self::assertNotNull($users);
        self::assertSame(AssociationMetadata::MANY_TO_MANY, $users->type);
        self::assertFalse($users->owning);
        self::assertSame('tags', $users->mappedBy);
        self::assertSame('xml_user_tags', $users->joinTable);
        self::assertSame(['xml_user_id'], $users->joinColumns);
        self::assertSame(['xml_tag_id'], $users->inverseJoinColumns);
    }

    #[Test]
    public function itGivesXmlPriorityOverAttributes(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<entities>
  <entity name="Renesans\Orm\Tests\Fixtures\User" table="xml_override_users">
    <id name="id" type="int" column="id" generated="true" />
    <field name="name" type="string" length="77" />
  </entity>
</entities>
XML;
        $factory = new MetadataFactory(null, new XmlMappingLoader([$this->xmlFile($xml)]));
        $metadata = $factory->getMetadata(User::class);

        self::assertSame('xml_override_users', $metadata->tableName);
        self::assertSame(['id', 'name'], array_keys($metadata->properties));
        self::assertSame(77, $metadata->getProperty('name')?->length);
        self::assertNull($metadata->getProperty('email'));
        self::assertSame([], $metadata->associations);
        self::assertNull($metadata->versionProperty);
    }

    #[Test]
    public function itMixesXmlAndAttributeMappedEntities(): void
    {
        $factory = new MetadataFactory(null, new XmlMappingLoader([__DIR__ . '/Fixtures/xml/entities.xml']));

        $xmlMetadata = $factory->getMetadata(XmlUser::class);
        $attributeMetadata = $factory->getMetadata(User::class);
        $postMetadata = $factory->getMetadata(\Renesans\Orm\Tests\Fixtures\Post::class);

        self::assertSame('xml_users', $xmlMetadata->tableName);
        self::assertSame('users', $attributeMetadata->tableName);
        self::assertSame('posts', $postMetadata->tableName);
        self::assertSame(
            $attributeMetadata,
            $factory->getMetadata(User::class),
        );
    }

    #[Test]
    public function itCanReplaceXmlLoaderAndClearCache(): void
    {
        $factory = new MetadataFactory();
        self::assertNull($factory->getXmlLoader());
        $attribute = $factory->getMetadata(User::class);
        self::assertSame('users', $attribute->tableName);

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<entities>
  <entity name="Renesans\Orm\Tests\Fixtures\User" table="replaced_users">
    <id name="id" type="int" generated="true" />
    <field name="name" type="string" />
  </entity>
</entities>
XML;
        $loader = new XmlMappingLoader([$this->xmlFile($xml)]);
        $factory->setXmlLoader($loader);
        self::assertSame($loader, $factory->getXmlLoader());
        self::assertSame('replaced_users', $factory->getMetadata(User::class)->tableName);

        $factory->setXmlLoader(null);
        self::assertSame('users', $factory->getMetadata(User::class)->tableName);
    }

    #[Test]
    public function itRejectsInvalidXmlMappings(): void
    {
        $cases = [
            '<entities><entity name="Renesans\Orm\Tests\Fixtures\XmlUser"><id name="id" type="int" generated="true" /><field name="missingProperty" type="string" /></entity></entities>',
            '<entities><entity name="Renesans\Orm\Tests\Fixtures\XmlUser"><field name="name" type="string" /></entity></entities>',
            '<entities><entity name="Renesans\Orm\Tests\Fixtures\XmlUser"><id name="id" type="int" generated="true" /><field name="name" type="string" column="same" /><field name="bio" type="text" column="same" /></entity></entities>',
            '<entities><entity name="Renesans\Orm\Tests\Fixtures\XmlUser"><id name="id" type="int" generated="true" /><field name="name" type="string" column="author_id" /><many-to-one field="profile" target-entity="Renesans\Orm\Tests\Fixtures\XmlProfile" column="author_id" /></entity><entity name="Renesans\Orm\Tests\Fixtures\XmlProfile"><id name="id" type="int" generated="true" /><field name="bio" type="string" /></entity></entities>',
            '<entities><entity name="Renesans\Orm\Tests\Fixtures\XmlUser"><id name="id" type="int" generated="true" /><many-to-one field="profile" target-entity="No\Such\Entity" /></entity></entities>',
            '<entities><entity name="Renesans\Orm\Tests\Fixtures\XmlUser"><id name="id" type="int" generated="true" /><one-to-many field="posts" target-entity="Renesans\Orm\Tests\Fixtures\XmlPost" mapped-by="missing" /></entity><entity name="Renesans\Orm\Tests\Fixtures\XmlPost"><id name="id" type="int" generated="true" /></entity></entities>',
            '<entities><entity name="Renesans\Orm\Tests\Fixtures\XmlUser"><id name="id" type="int" generated="true" /><many-to-one field="profile" target-entity="Renesans\Orm\Tests\Fixtures\XmlProfile" inversed-by="missing" /></entity><entity name="Renesans\Orm\Tests\Fixtures\XmlProfile"><id name="id" type="int" generated="true" /></entity></entities>',
            '<entities><entity name="Renesans\Orm\Tests\Fixtures\XmlUser"><id name="id" type="int" generated="true" /><many-to-one field="posts" target-entity="Renesans\Orm\Tests\Fixtures\XmlPost" inversed-by="title" /></entity><entity name="Renesans\Orm\Tests\Fixtures\XmlPost"><id name="id" type="int" generated="true" /><field name="title" type="string" /></entity></entities>',
            '<entities><entity name="Renesans\Orm\Tests\Fixtures\XmlUser"><id name="id" type="int" generated="true" /><field name="name" type="string" /><many-to-many field="tags" target-entity="Renesans\Orm\Tests\Fixtures\XmlTag" mapped-by="missing" /></entity><entity name="Renesans\Orm\Tests\Fixtures\XmlTag"><id name="id" type="int" generated="true" /></entity></entities>',
            '<entities><entity name="Renesans\Orm\Tests\Fixtures\XmlUser"><id name="id" type="int" generated="true" /><version name="version" type="string" /></entity></entities>',
            '<entities><entity name="Renesans\Orm\Tests\Fixtures\XmlUser"><id name="id" type="int" generated="true" /><field name="name" type="string" /><many-to-one field="missingAssociation" target-entity="Renesans\Orm\Tests\Fixtures\XmlProfile" /></entity><entity name="Renesans\Orm\Tests\Fixtures\XmlProfile"><id name="id" type="int" generated="true" /></entity></entities>',
            '<entities><entity name="Does\Not\Exist"><id name="id" type="int" generated="true" /></entity></entities>',
        ];

        foreach ($cases as $xml) {
            $factory = new MetadataFactory(null, new XmlMappingLoader([$this->xmlFile($xml)]));
            $class = str_contains($xml, 'Does\\Not\\Exist') || str_contains($xml, 'Does\Not\Exist') ? 'Does\Not\Exist' : XmlUser::class;
            $thrown = false;

            try {
                $factory->getMetadata($class);
            } catch (MappingException) {
                $thrown = true;
            }

            self::assertTrue($thrown, "Expected MappingException for XML: {$xml}");
        }
    }
}
