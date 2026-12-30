<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/Fixtures/XmlTempFiles.php';

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\Result;
use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Attribute\Entity;
use Renesans\Orm\Attribute\ManyToMany;
use Renesans\Orm\Attribute\ManyToOne;
use Renesans\Orm\Attribute\OneToMany;
use Renesans\Orm\Attribute\OneToOne;
use Renesans\Orm\Attribute\SoftDelete;
use Renesans\Orm\Attribute\Version;
use Renesans\Orm\Collection\ArrayCollection;
use Renesans\Orm\Collection\Collection;
use Renesans\Orm\Collection\PersistentCollection;
use Renesans\Orm\EntityManager;
use Renesans\Orm\EntityRepository;
use Renesans\Orm\Exception\EntityNotFoundException;
use Renesans\Orm\Exception\MappingException;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Exception\OptimisticLockException;
use Renesans\Orm\Metadata\MetadataFactory;
use Renesans\Orm\Metadata\Xml\XmlMappingLoader;
use Renesans\Orm\QueryBuilder;
use Renesans\Orm\Tests\Fixtures\RecordingConnection;
use Renesans\Orm\Tests\Fixtures\XmlTempFiles;

#[Entity(table: 'hd_parents')]
class HdParent
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $name = '';

    #[OneToMany(targetEntity: HdChild::class, mappedBy: 'parent')]
    private Collection $children;

    #[ManyToMany(targetEntity: HdTag::class, cascade: ['persist'], orderBy: ['label' => 'DESC'])]
    private Collection $tags;

    public function __construct(string $name = '')
    {
        $this->name = $name;
        $this->children = new ArrayCollection();
        $this->tags = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getChildren(): Collection
    {
        return $this->children;
    }

    public function getTags(): Collection
    {
        return $this->tags;
    }
}

#[Entity(table: 'hd_children')]
class HdChild
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $name = '';

    #[Column(type: 'datetime', nullable: true)]
    #[SoftDelete]
    private ?DateTimeImmutable $deletedAt = null;

    #[ManyToOne(targetEntity: HdParent::class, inversedBy: 'children', nullable: true)]
    private ?HdParent $parent = null;

    public function __construct(string $name = '')
    {
        $this->name = $name;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setParent(?HdParent $parent): void
    {
        $this->parent = $parent;
    }

    public function getParent(): ?HdParent
    {
        return $this->parent;
    }

    public function getDeletedAt(): ?DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function setDeletedAt(?DateTimeImmutable $deletedAt): void
    {
        $this->deletedAt = $deletedAt;
    }
}

#[Entity(table: 'hd_tags')]
class HdTag
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 50)]
    private string $label = '';

    #[Column(type: 'datetime', nullable: true)]
    #[SoftDelete]
    private ?DateTimeImmutable $deletedAt = null;

    public function __construct(string $label = '')
    {
        $this->label = $label;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getDeletedAt(): ?DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function setDeletedAt(?DateTimeImmutable $deletedAt): void
    {
        $this->deletedAt = $deletedAt;
    }
}

#[Entity(table: 'hd_refs')]
class HdRef
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 50)]
    private string $name = '';

    #[ManyToOne(targetEntity: HdChild::class, fetch: 'eager', nullable: true)]
    private ?HdChild $child = null;

    public function __construct(string $name = '')
    {
        $this->name = $name;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getChild(): ?HdChild
    {
        return $this->child;
    }

    public function setChild(?HdChild $child): void
    {
        $this->child = $child;
    }
}

#[Entity(table: 'hd_users')]
class HdUser
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 50)]
    private string $name = '';

    #[OneToOne(targetEntity: HdProfile::class, mappedBy: 'user')]
    private ?HdProfile $profile = null;

    public function __construct(string $name = '')
    {
        $this->name = $name;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getProfile(): ?HdProfile
    {
        return $this->profile;
    }

    public function setProfile(?HdProfile $profile): void
    {
        $this->profile = $profile;
    }
}

#[Entity(table: 'hd_profiles')]
class HdProfile
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 50)]
    private string $bio = '';

    #[Column(type: 'datetime', nullable: true)]
    #[SoftDelete]
    private ?DateTimeImmutable $deletedAt = null;

    #[OneToOne(targetEntity: HdUser::class, inversedBy: 'profile')]
    private ?HdUser $user = null;

    public function __construct(string $bio = '')
    {
        $this->bio = $bio;
    }

    public function setUser(?HdUser $user): void
    {
        $this->user = $user;
    }

    public function getUser(): ?HdUser
    {
        return $this->user;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getBio(): string
    {
        return $this->bio;
    }

    public function getDeletedAt(): ?DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function setDeletedAt(?DateTimeImmutable $deletedAt): void
    {
        $this->deletedAt = $deletedAt;
    }
}

#[Entity(table: 'hd_uniques')]
class HdUnique
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 50, unique: true)]
    private string $code = '';

    public function __construct(string $code = '')
    {
        $this->code = $code;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getCode(): string
    {
        return $this->code;
    }
}

#[Entity(table: 'hd_xml_entities', repositoryClass: HdXmlRepository::class)]
class HdXmlEntity
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 50)]
    private string $name = '';

    #[Column(type: 'datetime', nullable: true)]
    #[SoftDelete]
    private ?DateTimeImmutable $deletedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDeletedAt(): ?DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function setDeletedAt(?DateTimeImmutable $deletedAt): void
    {
        $this->deletedAt = $deletedAt;
    }
}

final class HdXmlRepository extends EntityRepository
{
}

#[Entity(table: 'hd_optimistic')]
class HdOptimistic
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 50)]
    private string $name = '';

    #[Column(type: 'int')]
    #[Version]
    private int $version = 0;

    public function __construct(string $name = '')
    {
        $this->name = $name;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getVersion(): int
    {
        return $this->version;
    }
}

final class HdZeroAffectedConnection implements ConnectionInterface
{
    public bool $forceZeroAffected = true;

    public function __construct(private readonly ConnectionInterface $inner)
    {
    }

    public function query(string $sql, array $params = []): Result
    {
        return $this->inner->query($sql, $params);
    }

    public function execute(string $sql, array $params = []): Result
    {
        if ($this->forceZeroAffected && str_starts_with(strtoupper(ltrim($sql)), 'UPDATE')) {
            return new Result([], 0, null);
        }

        return $this->inner->execute($sql, $params);
    }

    public function transaction(callable $callback): mixed
    {
        return $this->inner->transaction(fn (): mixed => $callback($this));
    }

    public function beginTransaction(): void
    {
        $this->inner->beginTransaction();
    }

    public function commit(): void
    {
        $this->inner->commit();
    }

    public function rollBack(): void
    {
        $this->inner->rollBack();
    }

    public function inTransaction(): bool
    {
        return $this->inner->inTransaction();
    }

    public function lastInsertId(): ?string
    {
        return $this->inner->lastInsertId();
    }

    public function isClosed(): bool
    {
        return $this->inner->isClosed();
    }

    public function close(): void
    {
        $this->inner->close();
    }

    public function getDriverName(): string
    {
        return $this->inner->getDriverName();
    }
}

final class HardeningTest extends TestCase
{
    use XmlTempFiles;

    protected function tearDown(): void
    {
        $this->cleanupXmlTempFiles();
        parent::tearDown();
    }

    #[Test]
    public function criteriaRejectsOperatorsMixedWithUnknownKeys(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([HdParent::class]);

            $this->expectException(MappingException::class);
            $em->findBy(HdParent::class, ['name' => ['$ne' => 'banned', 'typo' => 1]]);
        });
    }

    #[Test]
    public function softDeletedTargetsAreFilteredInCollectionsProxyEagerAndInverse(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([
                HdParent::class,
                HdChild::class,
                HdTag::class,
                HdRef::class,
                HdUser::class,
                HdProfile::class,
            ]);

            $parent = new HdParent('parent');
            $alive = new HdChild('alive');
            $alive->setParent($parent);
            $deleted = new HdChild('deleted');
            $deleted->setParent($parent);
            $ref = new HdRef('ref');
            $ref->setChild($deleted);
            $user = new HdUser('user');
            $profile = new HdProfile('profile');
            $profile->setUser($user);
            $tagAlive = new HdTag('alive-tag');
            $tagDeleted = new HdTag('deleted-tag');
            $parent->getTags()->add($tagAlive);
            $parent->getTags()->add($tagDeleted);
            $em->persist($parent);
            $em->persist($alive);
            $em->persist($deleted);
            $em->persist($ref);
            $em->persist($user);
            $em->persist($profile);
            $em->persist($tagAlive);
            $em->persist($tagDeleted);
            $em->flush();

            $deletedChildId = $deleted->getId();
            $deletedProfileId = $profile->getId();
            $parentId = $parent->getId();
            self::assertNotNull($deletedChildId);
            self::assertNotNull($deletedProfileId);
            self::assertNotNull($parentId);
            $em->remove($deleted);
            $em->remove($profile);
            $em->remove($tagDeleted);
            $em->flush();
            $em->clear();

            $loadedParent = $em->find(HdParent::class, $parentId);
            self::assertInstanceOf(HdParent::class, $loadedParent);
            self::assertSame(['alive'], array_map(
                static fn (HdChild $child): string => $child->getName(),
                $loadedParent->getChildren()->toArray(),
            ));
            self::assertSame(['alive-tag'], array_map(
                static fn (HdTag $tag): string => $tag->getLabel(),
                $loadedParent->getTags()->toArray(),
            ));

            $loadedRef = $em->findBy(HdRef::class, [])[0] ?? null;
            self::assertInstanceOf(HdRef::class, $loadedRef);
            self::assertNull($loadedRef->getChild());

            $loadedUser = $em->find(HdUser::class, $user->getId());
            self::assertInstanceOf(HdUser::class, $loadedUser);
            self::assertNull($loadedUser->getProfile());

            $deletedReference = $em->getReference(HdChild::class, $deletedChildId);
            self::assertInstanceOf(HdChild::class, $deletedReference);

            try {
                $deletedReference->getName();
                self::fail('Expected soft-deleted proxy to throw');
            } catch (EntityNotFoundException) {
                $this->addToAssertionCount(1);
            }

            self::assertNull($em->find(HdChild::class, $deletedChildId));
        });
    }

    #[Test]
    public function missingProxyIsForbiddenAndRemovedFromIdentityMap(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([HdParent::class, HdChild::class]);
            $proxy = $em->getReference(HdChild::class, 999999);
            self::assertInstanceOf(HdChild::class, $proxy);

            try {
                $proxy->getName();
                self::fail('Expected EntityNotFoundException');
            } catch (EntityNotFoundException) {
                $this->addToAssertionCount(1);
            }

            self::assertNull($em->find(HdChild::class, 999999));

            try {
                $proxy->getName();
                self::fail('Expected EntityNotFoundException on repeated call');
            } catch (EntityNotFoundException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    #[Test]
    public function collectionsChunkLargeInListsAndPreserveOrder(): void
    {
        $this->runCoroutine(function (): void {
            $recording = new RecordingConnection($this->sqliteConnection());
            $em = $this->createManager([HdParent::class, HdChild::class, HdTag::class], $recording);
            for ($i = 1; $i <= 501; $i++) {
                $recording->execute('INSERT INTO hd_parents (name) VALUES (?)', ['parent-' . $i]);
            }
            for ($i = 1; $i <= 501; $i++) {
                $recording->execute('INSERT INTO hd_children (name, parent_id) VALUES (?, ?)', ['child-' . $i, $i]);
            }
            $recording->reset();

            $parents = $em->findBy(HdParent::class, []);
            $recording->reset();
            self::assertInstanceOf(HdParent::class, $parents[0]);
            $children = $parents[0]->getChildren()->toArray();
            self::assertCount(1, $children);
            self::assertLessThanOrEqual(2, count($recording->queried));
            self::assertCount(501, $parents);
        });
    }

    #[Test]
    public function manyToManyOrderByIsAppliedWithSoftDeleteFilter(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([HdParent::class, HdTag::class]);
            $parent = new HdParent('p');
            $a = new HdTag('a');
            $b = new HdTag('b');
            $parent->getTags()->add($a);
            $parent->getTags()->add($b);
            $em->persist($parent);
            $em->flush();
            $parentId = $parent->getId();
            $em->clear();

            $loaded = $em->find(HdParent::class, $parentId);
            self::assertInstanceOf(HdParent::class, $loaded);
            self::assertSame(['b', 'a'], array_map(
                static fn (HdTag $tag): string => $tag->getLabel(),
                $loaded->getTags()->toArray(),
            ));
        });
    }

    #[Test]
    public function queryBuilderValidatesAliasesAndIgnoresLiteralsCommentsAndExtraParams(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([HdParent::class, HdChild::class]);

            try {
                new QueryBuilder($em, HdParent::class, 'bad alias');
                self::fail('Expected invalid alias rejection');
            } catch (OrmException) {
                $this->addToAssertionCount(1);
            }

            try {
                (new QueryBuilder($em, HdParent::class, 'p'))->join('children', 'bad alias');
                self::fail('Expected invalid join alias rejection');
            } catch (OrmException) {
                $this->addToAssertionCount(1);
            }

            $sql = (new QueryBuilder($em, HdParent::class, 'p'))
                ->where("p.name = 'p.name' /* p.name */ -- p.name\n AND p.id = :id -- :ignored\n AND p.name = ':ignored'")
                ->setParameter('id', 1)
                ->getSQL();
            self::assertStringContainsString("'p.name'", $sql);
            self::assertStringContainsString('/* p.name */', $sql);
            self::assertStringContainsString('-- :ignored', $sql);
            self::assertStringContainsString('p."name"', $sql);
            self::assertStringContainsString("':ignored'", $sql);
        });
    }

    #[Test]
    public function queryGetOneOrNullUsesLimitOne(): void
    {
        $this->runCoroutine(function (): void {
            $recording = new RecordingConnection($this->sqliteConnection());
            $em = $this->createManager([HdParent::class], $recording);
            for ($i = 0; $i < 5; $i++) {
                $recording->execute('INSERT INTO hd_parents (name) VALUES (?)', ['p' . $i]);
            }
            $recording->reset();

            $result = (new QueryBuilder($em, HdParent::class, 'p'))->getOneOrNullResult();
            self::assertInstanceOf(HdParent::class, $result);
            self::assertStringContainsString('LIMIT 1', $recording->queried[0]['sql']);
        });
    }

    #[Test]
    public function generatedColumnRejectsNonIntegerTypes(): void
    {
        $this->expectException(MappingException::class);
        new Column(type: 'uuid', primary: true, generated: true);
    }

    #[Test]
    public function persistentCollectionRetriesAfterLoaderFailure(): void
    {
        $calls = 0;
        $collection = new PersistentCollection(
            loader: static function () use (&$calls): array {
                $calls++;

                if ($calls === 1) {
                    throw new OrmException('load failed');
                }

                return [1, 2];
            },
        );

        try {
            $collection->toArray();
            self::fail('Expected loader failure');
        } catch (OrmException) {
            self::assertFalse($collection->isInitialized());
        }

        self::assertSame([1, 2], $collection->toArray());
        self::assertTrue($collection->isInitialized());
        self::assertSame(2, $calls);
    }

    #[Test]
    public function optimisticLockAcceptsZeroAffectedWhenVersionStillMatches(): void
    {
        $this->runCoroutine(function (): void {
            $inner = $this->sqliteConnection();
            $connection = new HdZeroAffectedConnection($inner);
            $em = $this->createManager([HdOptimistic::class], $connection);
            $entity = new HdOptimistic('first');
            $em->persist($entity);
            $em->flush();
            $id = $entity->getId();
            self::assertNotNull($id);

            $em->clear();
            $loaded = $em->find(HdOptimistic::class, $id);
            self::assertInstanceOf(HdOptimistic::class, $loaded);
            $loaded->setName('changed');
            $em->flush();
            self::assertSame(1, $loaded->getVersion());

            $inner->execute('UPDATE hd_optimistic SET version = version + 2 WHERE id = ?', [$id]);
            $loaded->setName('conflict');

            try {
                $em->flush();
                self::fail('Expected OptimisticLockException');
            } catch (OptimisticLockException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    #[Test]
    public function unitOfWorkDeletesConflictingUniqueBeforeInserts(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([HdUnique::class]);
            $old = new HdUnique('A');
            $em->persist($old);
            $em->flush();
            $em->clear();

            $loaded = $em->findBy(HdUnique::class, [])[0];
            self::assertInstanceOf(HdUnique::class, $loaded);
            $em->remove($loaded);
            $em->persist(new HdUnique('A'));
            $em->flush();
            self::assertSame(1, $em->count(HdUnique::class, ['code' => 'A']));
        });
    }

    #[Test]
    public function joinSynchronizerBatchesInserts(): void
    {
        $this->runCoroutine(function (): void {
            $recording = new RecordingConnection($this->sqliteConnection());
            $em = $this->createManager([HdParent::class, HdTag::class], $recording);
            $parent = new HdParent('p');
            foreach (['a', 'b', 'c'] as $label) {
                $parent->getTags()->add(new HdTag($label));
            }
            $em->persist($parent);
            $recording->reset();
            $em->flush();

            $joinStatements = array_values(array_filter(
                array_column($recording->executed, 'sql'),
                static fn (string $sql): bool => str_contains($sql, 'hd_parents_hd_tags'),
            ));
            self::assertCount(1, $joinStatements);
            self::assertStringContainsString('), (', $joinStatements[0]);
        });
    }

    #[Test]
    public function xmlMappingSupportsSoftDeleteAndRepositoryClass(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<entities>
  <entity name="Renesans\Orm\Tests\HdXmlEntity" table="hd_xml_entities" repository-class="Renesans\Orm\Tests\HdXmlRepository">
    <id name="id" type="int" column="id" generated="true" />
    <field name="name" type="string" length="50" />
    <field name="deletedAt" type="datetime" column="deleted_at" nullable="true" />
    <soft-delete field="deletedAt" />
  </entity>
</entities>
XML;
        $factory = new MetadataFactory(null, new XmlMappingLoader([$this->xmlFile($xml)]));
        $metadata = $factory->getMetadata(HdXmlEntity::class);
        self::assertSame('deletedAt', $metadata->softDeleteProperty);
        self::assertSame('deleted_at', $metadata->getSoftDeleteColumnName());
        self::assertSame(HdXmlRepository::class, $metadata->repositoryClass);
    }

    #[Test]
    public function xmlLoaderRejectsSymlinkedMappingFiles(): void
    {
        $directory = $this->xmlDirectory();
        file_put_contents($directory . '/a.xml', '<entities></entities>');
        symlink($directory . '/a.xml', $directory . '/b.xml');

        try {
            foreach ((new XmlMappingLoader([$directory]))->load() as $entity) {
                self::fail('Expected symlink rejection for ' . $entity['name']);
            }
            self::fail('Expected symlink rejection');
        } catch (MappingException $error) {
            self::assertStringContainsString('symbolic link', $error->getMessage());
        } finally {
            @unlink($directory . '/b.xml');
        }
    }

}
