<?php

declare(strict_types=1);

namespace Renesans\Testing\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Orm\EntityManager;
use Renesans\Orm\SchemaTool;
use Renesans\Testing\Factory\Fake;
use Renesans\Testing\Factory\Factory;
use Renesans\Testing\Factory\FactoryException;
use Renesans\Testing\Factory\FactoryRegistry;
use Renesans\Testing\Tests\Fixtures\FactoryCode;
use Renesans\Testing\Tests\Fixtures\FactoryCodeFactory;
use Renesans\Testing\Tests\Fixtures\FactoryInvariant;
use Renesans\Testing\Tests\Fixtures\FactoryInvariantFactory;
use Renesans\Testing\Tests\Fixtures\FactoryPost;
use Renesans\Testing\Tests\Fixtures\FactoryPostFactory;
use Renesans\Testing\Tests\Fixtures\FactoryRequiredUnmappedFactory;
use Renesans\Testing\Tests\Fixtures\FactoryTag;
use Renesans\Testing\Tests\Fixtures\FactoryTagFactory;
use Renesans\Testing\Tests\Fixtures\FactoryUser;
use Renesans\Testing\Tests\Fixtures\FactoryUserFactory;

require_once __DIR__ . '/Fixtures/FactoryFixtures.php';

final class FactoryTest extends TestCase
{
    private EventLoop $loop;

    private ?ConnectionInterface $connection = null;

    private ?EntityManager $entityManager = null;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
        $path = sys_get_temp_dir() . '/renesans-testing-factory-' . bin2hex(random_bytes(8)) . '.sqlite';
        $this->tempFiles[] = $path;
        $connection = (new SqliteDriver())->connect(
            new ConnectionOptions(driver: 'sqlite', database: $path),
            $this->loop,
        );
        $this->connection = $connection;
        $entityManager = new EntityManager($connection);
        $this->entityManager = $entityManager;
        $this->runCoroutine(function () use ($entityManager): void {
            $schemaTool = new SchemaTool($entityManager, [
                FactoryUser::class,
                FactoryPost::class,
                FactoryTag::class,
                FactoryCode::class,
            ]);
            $schemaTool->createSchema();
        });
    }

    protected function tearDown(): void
    {
        $connection = $this->connection;

        if ($connection !== null && !$connection->isClosed()) {
            try {
                $this->runCoroutine(function () use ($connection): void {
                    $connection->close();
                });
            } catch (\Throwable) {
            }
        }

        $this->connection = null;
        $this->entityManager = null;

        foreach ($this->tempFiles as $file) {
            foreach ([$file, $file . '-wal', $file . '-shm', $file . '-journal'] as $candidate) {
                if (is_file($candidate)) {
                    @unlink($candidate);
                }
            }
        }

        $this->tempFiles = [];
        Loop::reset();
        parent::tearDown();
    }

    #[Test]
    public function fakeGeneratorIsSeedableAndCoversAllDataTypes(): void
    {
        $first = new Fake(123456);
        $second = new Fake(123456);

        self::assertSame($first->int(1, 1000), $second->int(1, 1000));
        self::assertSame($first->string(16), $second->string(16));
        self::assertSame($first->name(), $second->name());
        self::assertSame($first->email(), $second->email());
        self::assertSame($first->uuid(), $second->uuid());
        self::assertSame($first->bool(), $second->bool());

        $fake = new Fake(42);
        self::assertSame(7, $fake->intBetween(7, 7));
        self::assertSame(7, $fake->number(7, 7));
        self::assertSame(0, $fake->int(0, 0));

        for ($i = 0; $i < 20; $i++) {
            $value = $fake->int(5, 10);
            self::assertGreaterThanOrEqual(5, $value);
            self::assertLessThanOrEqual(10, $value);
            $float = $fake->float(1.5, 2.5);
            self::assertGreaterThanOrEqual(1.5, $float);
            self::assertLessThanOrEqual(2.5, $float);
        }

        self::assertSame(12, strlen($fake->string(12)));
        self::assertSame(0, strlen($fake->string(0)));
        self::assertFalse($fake->bool(0));
        self::assertTrue($fake->bool(100));
        self::assertStringContainsString(' ', $fake->name());
        self::assertStringContainsString('@example.com', $fake->email());
        self::assertStringContainsString('@example.com', $fake->safeEmail());
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $fake->date());
        $dateTime = $fake->dateTime();
        self::assertInstanceOf(DateTimeImmutable::class, $dateTime);
        self::assertSame('UTC', $dateTime->getTimezone()->getName());
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $fake->uuid(),
        );
        self::assertSame('a', $fake->randomElement(['a']));
        self::assertContains($fake->choice([1, 2, 3]), [1, 2, 3]);
        self::assertContains($fake->pick(['x', 'y']), ['x', 'y']);
        self::assertSame(3, count(explode(' ', $fake->words(3))));
        self::assertStringEndsWith('.', $fake->sentence(3));
        self::assertSame(25, strlen($fake->text(25)));
        self::assertSame(0, strlen($fake->text(0)));

        $fake->seed(42);
        $replayed = new Fake(42);
        self::assertSame($replayed->int(), $fake->int());
        self::assertSame($replayed->string(8), $fake->string(8));

        $fresh = Fake::seeded(11);
        self::assertSame(5, strlen($fresh->string(5)));
    }

    #[Test]
    public function fakeGeneratorRejectsInvalidArguments(): void
    {
        $fake = new Fake(1);

        try {
            $fake->int(10, 5);
            self::fail('Expected int range error');
        } catch (InvalidArgumentException) {
        }

        try {
            $fake->bool(101);
            self::fail('Expected bool chance error');
        } catch (InvalidArgumentException) {
        }

        try {
            $fake->string(-1);
            self::fail('Expected string length error');
        } catch (InvalidArgumentException) {
        }

        try {
            $fake->float(NAN, 1.0);
            self::fail('Expected float range error');
        } catch (InvalidArgumentException) {
        }

        try {
            $fake->randomElement([]);
            self::fail('Expected empty element error');
        } catch (InvalidArgumentException) {
        }

        self::addToAssertionCount(1);
    }

    #[Test]
    public function makeBuildsEntityWithAutoFakeValuesAndOverrides(): void
    {
        $factory = new FactoryUserFactory(null, new Fake(7));
        $user = $factory->make();

        self::assertInstanceOf(FactoryUser::class, $user);
        self::assertNull($user->getId());
        self::assertNotSame('', $user->getName());
        self::assertNotNull($user->getEmail());
        self::assertStringContainsString('@example.com', $user->getEmail());
        self::assertGreaterThanOrEqual(18, $user->getAge());
        self::assertLessThanOrEqual(80, $user->getAge());
        self::assertTrue($user->isActive());
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $user->getUuid());
        self::assertInstanceOf(DateTimeImmutable::class, $user->getCreatedAt());
        self::assertIsArray($user->getMeta());

        $overridden = $factory->make([
            'display_name' => 'Custom Name',
            'email' => 'custom@example.com',
            'age' => 42,
            'active' => false,
            'created_at' => null,
            'meta' => ['role' => 'admin'],
        ]);

        self::assertInstanceOf(FactoryUser::class, $overridden);
        self::assertSame('Custom Name', $overridden->getName());
        self::assertSame('custom@example.com', $overridden->getEmail());
        self::assertSame(42, $overridden->getAge());
        self::assertFalse($overridden->isActive());
        self::assertNull($overridden->getCreatedAt());
        self::assertSame(['role' => 'admin'], $overridden->getMeta());
    }

    #[Test]
    public function statesAndSequenceTransformGeneratedAttributes(): void
    {
        $factory = new FactoryUserFactory(null, new Fake(9));
        $stated = $factory
            ->state(['active' => false, 'age' => 10])
            ->state(static function (array $attributes): array {
                self::assertFalse($attributes['active']);
                self::assertSame(10, $attributes['age']);

                return [
                    'name' => trim((string) $attributes['name']) . '!',
                    'age' => ((int) $attributes['age']) + 1,
                ];
            });
        $user = $stated->make(['active' => true]);

        self::assertInstanceOf(FactoryUser::class, $user);
        self::assertTrue($user->isActive());
        self::assertSame(11, $user->getAge());
        self::assertStringEndsWith('!', $user->getName());

        $sequenced = $factory->sequence([
            ['name' => 'Alice'],
            ['name' => 'Bob'],
            ['name' => 'Carol'],
        ]);
        $batch = $sequenced->count(5)->make();
        self::assertIsArray($batch);
        self::assertCount(5, $batch);
        self::assertSame(['Alice', 'Bob', 'Carol', 'Alice', 'Bob'], array_map(
            static fn (FactoryUser $item): string => $item->getName(),
            $batch,
        ));

        $callableSequence = $factory->sequence([
            static fn (array $attributes): array => ['name' => 'Generated ' . $attributes['age']],
        ]);
        $single = $callableSequence->make(['name' => 'Explicit']);
        self::assertInstanceOf(FactoryUser::class, $single);
        self::assertSame('Explicit', $single->getName());

        $generated = $callableSequence->times(2)->make();
        self::assertIsArray($generated);
        self::assertCount(2, $generated);
        self::assertStringStartsWith('Generated ', $generated[0]->getName());

        $empty = $factory->count(0)->make();
        self::assertSame([], $empty);
    }

    #[Test]
    public function generatedStringAndIntPrimaryKeysAreFilledAutomatically(): void
    {
        $factory = new FactoryCodeFactory(null, new Fake(3));
        $codes = $factory->count(3)->make();
        self::assertIsArray($codes);
        self::assertCount(3, $codes);
        $names = array_map(static fn (FactoryCode $code): string => $code->getCode(), $codes);
        self::assertSame($names, array_values(array_unique($names)));

        foreach ($codes as $code) {
            self::assertLessThanOrEqual(20, strlen($code->getCode()));
            self::assertGreaterThan(0, $code->getValue());
        }
    }

    #[Test]
    public function createPersistsEntitiesAndEnforcesFactoryValidation(): void
    {
        $this->runCoroutine(function (): void {
            $entityManager = $this->entityManager();
            $factory = new FactoryUserFactory($entityManager, new Fake(21));

            $user = $factory->create([
                'display_name' => 'Persisted',
                'email' => 'persisted@example.com',
                'age' => 33,
            ]);
            self::assertInstanceOf(FactoryUser::class, $user);
            self::assertNotNull($user->getId());
            self::assertSame('Persisted', $user->getName());
            self::assertTrue($entityManager->contains($user));
            self::assertSame(1, (int) $entityManager->getConnection()->query('SELECT COUNT(*) FROM factory_users')->scalar());

            $id = $user->getId();
            $entityManager->clear();
            $loaded = $entityManager->find(FactoryUser::class, $id);
            self::assertInstanceOf(FactoryUser::class, $loaded);
            self::assertSame('Persisted', $loaded->getName());
            self::assertSame('persisted@example.com', $loaded->getEmail());
            self::assertSame(33, $loaded->getAge());
            $createdAt = $loaded->getCreatedAt();
            self::assertInstanceOf(DateTimeImmutable::class, $createdAt);
            self::assertSame('UTC', $createdAt->getTimezone()->getName());
            self::assertIsArray($loaded->getMeta());

            $many = $factory->createMany(3, ['active' => false]);
            self::assertCount(3, $many);
            self::assertSame(4, (int) $entityManager->getConnection()->query('SELECT COUNT(*) FROM factory_users')->scalar());

            foreach ($many as $item) {
                self::assertFalse($item->isActive());
                self::assertNotNull($item->getId());
            }

            self::assertSame([], $factory->count(0)->create());

            try {
                $factory->make(['unknown_field' => 1]);
                self::fail('Expected unknown attribute failure');
            } catch (FactoryException $error) {
                self::assertStringContainsString('unknown_field', $error->getMessage());
            }

            try {
                $factory->count(-1);
                self::fail('Expected negative count failure');
            } catch (FactoryException $error) {
                self::assertStringContainsString('negative', strtolower($error->getMessage()));
            }

            try {
                $factory->sequence([]);
                self::fail('Expected empty sequence failure');
            } catch (FactoryException $error) {
                self::assertStringContainsString('empty', strtolower($error->getMessage()));
            }

            $withoutEntityManager = new FactoryUserFactory();
            try {
                $withoutEntityManager->create();
                self::fail('Expected missing EntityManager failure');
            } catch (FactoryException $error) {
                self::assertStringContainsString('EntityManager', $error->getMessage());
            }
        });
    }

    #[Test]
    public function associationsSupportEntityFactoriesAndCallables(): void
    {
        $this->runCoroutine(function (): void {
            $entityManager = $this->entityManager();
            $connection = $this->connection();
            $users = new FactoryUserFactory($entityManager, new Fake(31));
            $posts = new FactoryPostFactory($entityManager, new Fake(32));
            $tags = new FactoryTagFactory($entityManager, new Fake(33));

            $author = $users->create(['name' => 'Author']);
            $php = $tags->create(['label' => 'php']);
            $orm = $tags->create(['label' => 'orm']);
            $post = $posts->create([
                'title' => 'Hello',
                'author' => $author,
                'tags' => [$php, $orm],
            ]);
            self::assertInstanceOf(FactoryPost::class, $post);
            self::assertNotNull($post->getId());
            self::assertSame($author, $post->getAuthor());
            self::assertCount(2, $post->getTags());
            self::assertSame(2, (int) $connection->query('SELECT COUNT(*) FROM factory_posts_tags')->scalar());

            $callablePost = $posts->create([
                'title' => 'Callable',
                'author' => static function () use ($users): FactoryUser {
                    $author = $users->create(['name' => 'Callable Author']);
                    self::assertInstanceOf(FactoryUser::class, $author);

                    return $author;
                },
                'tags' => [
                    $tags->state(['label' => 'factory-tag-1']),
                    $tags->state(['label' => 'factory-tag-2']),
                ],
            ]);
            self::assertInstanceOf(FactoryPost::class, $callablePost);
            $callableAuthor = $callablePost->getAuthor();
            self::assertInstanceOf(FactoryUser::class, $callableAuthor);
            self::assertNotNull($callableAuthor->getId());
            self::assertSame('Callable Author', $callableAuthor->getName());
            self::assertCount(2, $callablePost->getTags());
            self::assertSame(4, (int) $connection->query('SELECT COUNT(*) FROM factory_posts_tags')->scalar());

            $factoryPost = $posts->create([
                'title' => 'Direct Factory',
                'author' => $users,
            ]);
            self::assertInstanceOf(FactoryPost::class, $factoryPost);
            $factoryAuthor = $factoryPost->getAuthor();
            self::assertInstanceOf(FactoryUser::class, $factoryAuthor);
            self::assertNotNull($factoryAuthor->getId());
            self::assertSame(3, (int) $connection->query('SELECT COUNT(*) FROM factory_posts')->scalar());

            $made = $posts->make([
                'title' => 'Not persisted',
                'author' => $users,
            ]);
            self::assertInstanceOf(FactoryPost::class, $made);
            self::assertNull($made->getId());
            $madeAuthor = $made->getAuthor();
            self::assertInstanceOf(FactoryUser::class, $madeAuthor);
            self::assertNull($madeAuthor->getId());
            self::assertSame(3, (int) $connection->query('SELECT COUNT(*) FROM factory_posts')->scalar());
        });
    }

    #[Test]
    public function factoryUsesConstructorForRequiredParametersAndInitializesUnmappedProperties(): void
    {
        $factory = new FactoryInvariantFactory(null, new Fake(5));
        $entity = $factory->make(['label' => 'Hello']);
        self::assertInstanceOf(FactoryInvariant::class, $entity);
        self::assertSame('Hello', $entity->getLabel());
        self::assertSame('ctor:Hello', $entity->getInvariant());
        self::assertSame('', $entity->getAuto());

        $requiredUnmapped = new FactoryRequiredUnmappedFactory(null, new Fake(6));

        try {
            $requiredUnmapped->make();
            self::fail('Expected FactoryException for unmapped required constructor parameter');
        } catch (FactoryException $error) {
            self::assertStringContainsString('secret', $error->getMessage());
        }
    }

    #[Test]
    public function registryResolvesFactoriesAndDelegatesMakeCreate(): void
    {
        $this->runCoroutine(function (): void {
            $entityManager = $this->entityManager();
            $registry = new FactoryRegistry($entityManager, new Fake(55));
            $register = new \ReflectionMethod($registry, 'register');
            $register->invoke($registry, FactoryUser::class, FactoryUserFactory::class);
            $register->invoke($registry, FactoryPost::class, static function () use ($entityManager): Factory {
                return new FactoryPostFactory($entityManager);
            });
            $register->invoke($registry, FactoryTag::class, new FactoryTagFactory($entityManager));

            self::assertTrue($registry->has(FactoryUser::class));
            self::assertFalse($registry->has(FactoryCode::class));
            self::assertInstanceOf(FactoryUserFactory::class, $registry->for(FactoryUser::class));
            self::assertInstanceOf(FactoryPostFactory::class, $registry->for(FactoryPost::class));
            self::assertInstanceOf(FactoryTagFactory::class, $registry->for(FactoryTag::class));

            $made = $registry->make(FactoryUser::class, ['name' => 'Made']);
            self::assertInstanceOf(FactoryUser::class, $made);
            self::assertNull($made->getId());
            self::assertSame('Made', $made->getName());

            $created = $registry->create(FactoryUser::class, ['name' => 'Created']);
            self::assertInstanceOf(FactoryUser::class, $created);
            self::assertNotNull($created->getId());
            self::assertSame('Created', $created->getName());

            $registry->forget(FactoryTag::class);
            self::assertFalse($registry->has(FactoryTag::class));

            try {
                $registry->for(FactoryTag::class);
                self::fail('Expected missing factory failure');
            } catch (FactoryException $error) {
                self::assertStringContainsString('not registered', $error->getMessage());
            }

            try {
                $register->invoke($registry, FactoryCode::class, 'No\\Such\\Factory');
                self::fail('Expected invalid factory class failure');
            } catch (FactoryException $error) {
                self::assertStringContainsString('must extend', $error->getMessage());
            }
        });
    }

    private function runCoroutine(callable $callback): mixed
    {
        return CoroutineRunner::run($callback, $this->loop);
    }

    private function connection(): ConnectionInterface
    {
        if ($this->connection === null) {
            throw new \LogicException('Connection is not initialized');
        }

        return $this->connection;
    }

    private function entityManager(): EntityManager
    {
        if ($this->entityManager === null) {
            throw new \LogicException('EntityManager is not initialized');
        }

        return $this->entityManager;
    }
}
