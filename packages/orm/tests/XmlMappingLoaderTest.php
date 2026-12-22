<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/Fixtures/XmlTempFiles.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Orm\Exception\MappingException;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\Xml\XmlMappingLoader;
use Renesans\Orm\Tests\Fixtures\XmlTempFiles;

final class XmlMappingLoaderTest extends TestCase
{
    use XmlTempFiles;

    protected function tearDown(): void
    {
        $this->cleanupXmlTempFiles();
        parent::tearDown();
    }

    #[Test]
    public function itParsesFullXmlMapping(): void
    {
        $path = $this->xmlFile($this->fullXml());
        $loader = new XmlMappingLoader([$path]);
        $entities = $loader->load();

        self::assertCount(1, $entities);
        self::assertTrue($loader->has('App\\Entity\\User'));
        self::assertTrue($loader->has('\\App\\Entity\\User'));
        self::assertFalse($loader->has('App\\Entity\\Missing'));
        self::assertSame(['App\\Entity\\User'], $loader->classes());
        self::assertSame($entities, $loader->load());
        self::assertSame($entities['App\\Entity\\User'], $loader->getRaw('App\\Entity\\User'));
        self::assertSame($entities['App\\Entity\\User'], $loader->getEntityMapping('App\\Entity\\User'));
        self::assertNull($loader->getEntityMapping('App\\Entity\\Missing'));

        $entity = $entities['App\\Entity\\User'];
        self::assertSame('App\\Entity\\User', $entity['name']);
        self::assertSame('users', $entity['table']);
        self::assertSame(['id', 'name', 'bio', 'version'], array_column($entity['properties'], 'name'));

        $id = $entity['properties'][0];
        self::assertSame('int', $id['type']);
        self::assertSame('id', $id['column']);
        self::assertTrue($id['primary']);
        self::assertTrue($id['generated']);
        self::assertFalse($id['isVersion']);

        $name = $entity['properties'][1];
        self::assertSame('string', $name['type']);
        self::assertSame('name', $name['column']);
        self::assertSame(100, $name['length']);
        self::assertFalse($name['nullable']);
        self::assertFalse($name['unique']);

        $bio = $entity['properties'][2];
        self::assertSame('text', $bio['type']);
        self::assertNull($bio['column']);
        self::assertTrue($bio['nullable']);

        $version = $entity['properties'][3];
        self::assertTrue($version['isVersion']);
        self::assertSame('int', $version['type']);
        self::assertSame('version', $version['column']);

        self::assertCount(4, $entity['associations']);
        [$oneToOne, $oneToMany, $manyToMany, $manyToOne] = $entity['associations'];

        self::assertSame(AssociationMetadata::ONE_TO_ONE, $oneToOne['type']);
        self::assertSame('profile', $oneToOne['field']);
        self::assertSame('App\\Entity\\Profile', $oneToOne['targetEntity']);
        self::assertSame('user', $oneToOne['mappedBy']);
        self::assertFalse($oneToOne['orphanRemoval']);
        self::assertSame('lazy', $oneToOne['fetch']);

        self::assertSame(AssociationMetadata::ONE_TO_MANY, $oneToMany['type']);
        self::assertSame('posts', $oneToMany['field']);
        self::assertSame('author', $oneToMany['mappedBy']);
        self::assertSame(['persist', 'remove'], $oneToMany['cascade']);
        self::assertTrue($oneToMany['orphanRemoval']);
        self::assertSame(['id' => 'ASC', 'created_at' => 'DESC'], $oneToMany['orderBy']);

        self::assertSame(AssociationMetadata::MANY_TO_MANY, $manyToMany['type']);
        self::assertSame('posts_tags', $manyToMany['joinTable']);
        self::assertSame(['posts_id'], $manyToMany['joinColumns']);
        self::assertSame(['tags_id'], $manyToMany['inverseJoinColumns']);
        self::assertSame('posts', $manyToMany['mappedBy']);
        self::assertSame(['persist'], $manyToMany['cascade']);

        self::assertSame(AssociationMetadata::MANY_TO_ONE, $manyToOne['type']);
        self::assertSame('author', $manyToOne['field']);
        self::assertSame('author_id', $manyToOne['column']);
        self::assertSame('posts', $manyToOne['inversedBy']);
        self::assertTrue($manyToOne['nullable']);
        self::assertSame(['persist', 'remove'], $manyToOne['cascade']);
    }

    #[Test]
    public function itSupportsAliasesChildrenJoinColumnsAndOrderBy(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<entities>
  <entity name="App\Entity\User" table="users">
    <id name="id" type="int" generated="1" />
    <field name="score" type="decimal" precision="8" scale="2" default="1.5" primary="false" />
    <field name="active" type="bool" default="true" />
    <field name="meta" type="json" default="{&quot;a&quot;:1}" />
    <field name="code" type="string" default="" />
    <one-to-one field="profile" targetEntity="App\Entity\Profile" mappedBy="user" orphanRemoval="1" nullable="0" />
    <many-to-one field="author" targetEntity="App\Entity\Author" joinColumn="author_id" inversedBy="items" cascade="all" fetch="EAGER" />
    <one-to-many field="items" targetEntity="App\Entity\Item" mappedBy="author" orderBy="id ASC">
      <order-by field="created_at" direction="desc" />
    </one-to-many>
    <many-to-many field="tags" targetEntity="App\Entity\Tag" joinTable="item_tags" joinColumns="item_a,item_b" inverseJoinColumns="tag_a,tag_b" cascade="persist, merge" fetch="lazy">
      <join-column name="item_c" />
      <inverse-join-column name="tag_c" />
    </many-to-many>
  </entity>
</entities>
XML;
        $loader = new XmlMappingLoader([$this->xmlFile($xml)]);
        $entity = $loader->getRaw('App\\Entity\\User');
        $properties = $entity['properties'];

        self::assertTrue($properties[0]['generated']);
        self::assertTrue($properties[0]['primary']);
        self::assertSame('decimal', $properties[1]['type']);
        self::assertSame(8, $properties[1]['precision']);
        self::assertSame(2, $properties[1]['scale']);
        self::assertSame(1.5, $properties[1]['default']);
        self::assertFalse($properties[1]['primary']);
        self::assertNull($properties[1]['column']);
        self::assertTrue($properties[2]['default']);
        self::assertSame(['a' => 1], $properties[3]['default']);
        self::assertSame('', $properties[4]['default']);

        $associations = $entity['associations'];
        self::assertTrue($associations[0]['orphanRemoval']);
        self::assertFalse($associations[0]['nullable']);
        self::assertSame('author_id', $associations[1]['column']);
        self::assertSame(['all'], $associations[1]['cascade']);
        self::assertSame('eager', $associations[1]['fetch']);
        self::assertSame(['id' => 'ASC', 'created_at' => 'DESC'], $associations[2]['orderBy']);
        self::assertSame(['item_a', 'item_b', 'item_c'], $associations[3]['joinColumns']);
        self::assertSame(['tag_a', 'tag_b', 'tag_c'], $associations[3]['inverseJoinColumns']);
        self::assertSame(['persist', 'merge'], $associations[3]['cascade']);
    }

    #[Test]
    public function itLoadsMultipleFilesAndDirectoriesInSortedOrder(): void
    {
        $directory = $this->xmlDirectory();
        file_put_contents($directory . '/b.xml', $this->simpleEntityXml('App\\Entity\\B', 'bs'));
        file_put_contents($directory . '/a.xml', $this->simpleEntityXml('App\\Entity\\A', 'as'));

        $loader = new XmlMappingLoader([$directory]);
        self::assertSame(['App\\Entity\\A', 'App\\Entity\\B'], $loader->classes());
        self::assertSame('as', $loader->getRaw('App\\Entity\\A')['table']);

        $extra = $this->xmlFile($this->simpleEntityXml('App\\Entity\\C', 'cs'));
        $loader = new XmlMappingLoader([$extra, $directory]);
        self::assertSame(['App\\Entity\\C', 'App\\Entity\\A', 'App\\Entity\\B'], $loader->classes());
    }

    #[Test]
    public function itRejectsDuplicateEntities(): void
    {
        $fileA = $this->xmlFile($this->simpleEntityXml('App\\Entity\\Same', 'one'), 'a.xml');
        $fileB = $this->xmlFile($this->simpleEntityXml('App\\Entity\\Same', 'two'), 'b.xml');

        $loader = new XmlMappingLoader([$fileA, $fileB]);

        $this->assertMappingFailure(static fn () => $loader->load());
    }

    #[Test]
    public function itRejectsUnknownElementsAndAttributes(): void
    {
        $cases = [
            '<entities><foo /></entities>',
            '<entities><entity name="App\\Entity\\A" table="a" unknown="1"><id name="id" type="int" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" unknown="1" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><unknown /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><many-to-one field="u" target-entity="X" unknown="1" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><one-to-many field="xs" target-entity="X" mapped-by="a"><unknown /></one-to-many></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><one-to-many field="xs" target-entity="X" mapped-by="a" mappedBy="a" /></entity></entities>',
        ];

        foreach ($cases as $xml) {
            $loader = new XmlMappingLoader([$this->xmlFile($xml)]);
            $this->assertMappingFailure(static fn () => $loader->load());
        }
    }

    #[Test]
    public function itRejectsInvalidValuesAndDuplicates(): void
    {
        $cases = [
            '<entities><entity name=""><id name="id" type="int" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A" table=""><id name="id" type="int" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="unknown" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" generated="maybe" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /></entity><entity name="App\\Entity\\A"><id name="id" type="int" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><field name="id" type="string" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><field name="x" type="string" length="0" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><field name="x" type="int" length="abc" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><field name="x" type="decimal" precision="2" scale="5" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><field name="x" type="string" generated="true" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><field name="x" type="int" default="abc" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><field name="x" type="bool" default="yes" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><field name="x" type="json" default="{" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><field name="x" type="string" column="" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><field name="x" type="string" nullable="yes" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><many-to-one field="u" target-entity="X" cascade="bogus" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><many-to-one field="u" target-entity="X" cascade="persist," /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><many-to-one field="u" target-entity="X" fetch="sometimes" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><many-to-one field="u" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><one-to-many field="xs" target-entity="X" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><one-to-many field="xs" target-entity="X" mapped-by="a" order-by="id SIDEWAYS" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><one-to-one field="p" target-entity="X" mapped-by="a" inversed-by="b" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><many-to-many field="t" target-entity="X" join-column="" inverse-join-column="b" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><many-to-many field="t" target-entity="X" join-columns="a,,b" inverse-join-column="b" /></entity></entities>',
            '<entities><entity name="App\\Entity\\A"><id name="id" type="int" /><many-to-many field="t" target-entity="X" join-columns="a,a" inverse-join-column="b" /></entity></entities>',
        ];

        foreach ($cases as $xml) {
            $loader = new XmlMappingLoader([$this->xmlFile($xml)]);
            $this->assertMappingFailure(static fn () => $loader->load());
        }
    }

    #[Test]
    public function itRejectsDoctypeEntityXxeBrokenXmlAndWrongRoot(): void
    {
        $cases = [
            '<!DOCTYPE entities [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><entities><entity name="A"><id name="id" type="int" /><field name="x" type="string" default="&xxe;" /></entity></entities>',
            '<!doctype entities><entities></entities>',
            '<!ENTITY xxe "boom"><entities />',
            '<entities><entity name="A"><id name="id" type="int" /></entities>',
            '',
            '<not-entities />',
            '<entities><entity name="A" /></entities><extra />',
            '<entities>text<entity name="A" /></entities>',
        ];

        foreach ($cases as $xml) {
            $loader = new XmlMappingLoader([$this->xmlFile($xml)]);
            $this->assertMappingFailure(static fn () => $loader->load());
        }
    }

    #[Test]
    public function itRejectsMissingPaths(): void
    {
        $missing = sys_get_temp_dir() . '/renesans-missing-' . bin2hex(random_bytes(8)) . '.xml';
        $this->assertMappingFailure(static fn () => new XmlMappingLoader([$missing]));
        $this->assertMappingFailure(static fn () => new XmlMappingLoader(['']));
        $this->assertMappingFailure(static fn () => new XmlMappingLoader([123]));
    }

    #[Test]
    public function itThrowsForMissingRawMapping(): void
    {
        $loader = new XmlMappingLoader([$this->xmlFile($this->simpleEntityXml('App\\Entity\\A', 'as'))]);
        $this->assertMappingFailure(static fn () => $loader->getRaw('App\\Entity\\Missing'));
    }

    private function fullXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<entities>
  <entity name="App\Entity\User" table="users">
    <id name="id" type="int" column="id" generated="true" />
    <field name="name" type="string" column="name" length="100" nullable="false" unique="false" />
    <field name="bio" type="text" nullable="true" />
    <version name="version" type="int" column="version" />
    <one-to-one field="profile" target-entity="App\Entity\Profile" mapped-by="user" orphan-removal="false" fetch="lazy" />
    <one-to-many field="posts" target-entity="App\Entity\Post" mapped-by="author" orphan-removal="true" order-by="id ASC, created_at DESC" cascade="persist,remove" fetch="lazy" />
    <many-to-many field="tags" target-entity="App\Entity\Tag" join-table="posts_tags" join-column="posts_id" inverse-join-column="tags_id" mapped-by="posts" cascade="persist" fetch="lazy" />
    <many-to-one field="author" target-entity="App\Entity\User" column="author_id" inversed-by="posts" nullable="true" cascade="persist,remove" fetch="lazy" />
  </entity>
</entities>
XML;
    }

    private function simpleEntityXml(string $name, string $table): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><entities><entity name="' . $name . '" table="' . $table . '"><id name="id" type="int" generated="true" /><field name="name" type="string" /></entity></entities>';
    }

    private function assertMappingFailure(callable $callback): void
    {
        $thrown = false;

        try {
            $callback();
        } catch (MappingException) {
            $thrown = true;
        }

        self::assertTrue($thrown, 'Expected MappingException');
    }
}
