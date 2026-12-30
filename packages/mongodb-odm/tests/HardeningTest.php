<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\MongoDb\Bson\ObjectId;
use Renesans\MongoDb\MongoClient;
use Renesans\MongoDb\MongoClientOptions;
use Renesans\MongoDb\Odm\Attribute\Document;
use Renesans\MongoDb\Odm\Attribute\Field;
use Renesans\MongoDb\Odm\Attribute\Id;
use Renesans\MongoDb\Odm\Attribute\Reference;
use Renesans\MongoDb\Odm\DocumentManager;
use Renesans\MongoDb\Odm\Exception\OdmException;
use Renesans\MongoDb\Odm\Internal\DocumentMapper;
use Renesans\MongoDb\Odm\MetadataFactory;
use Renesans\MongoDb\Odm\Tests\Fixtures\ObjectIdUser;
use Renesans\MongoDb\Odm\Tests\Fixtures\Post;
use Renesans\MongoDb\Odm\Tests\Fixtures\Profile;
use Renesans\MongoDb\Odm\Tests\Fixtures\User;
use Renesans\MongoDb\Tests\Support\FakeMongoServer;
use Time\Duration;

use function Renesans\Coroutine\async;

#[Document('int_docs')]
final class IntIdDocument
{
    #[Id]
    public ?int $id = null;

    #[Field]
    public string $name = '';
}

#[Document('bad_docs')]
final class BadIdDocument
{
    #[Id]
    public float $id = 0.0;
}

#[Document('object_ref_docs')]
final class ObjectRefDocument
{
    #[Id]
    public string $id;

    #[Reference(targetDocument: ObjectIdUser::class)]
    public ?ObjectIdUser $owner = null;
}

require_once dirname(__DIR__, 2) . '/mongodb/tests/Support/FakeMongoServer.php';

final class HardeningTest extends TestCase
{
    private EventLoop $loop;

    /** @var list<FakeMongoServer> */
    private array $servers = [];

    /** @var list<MongoClient> */
    private array $clients = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            try {
                $client->close();
            } catch (\Throwable) {
            }
        }

        $this->clients = [];

        foreach ($this->servers as $server) {
            $server->stop();
        }

        $this->servers = [];
        Loop::reset();
    }

    #[Test]
    public function eagerReferenceLoadingBatchesPerTargetClass(): void
    {
        $log = sys_get_temp_dir() . '/renesans-odm-' . bin2hex(random_bytes(6)) . '.log';
        $server = $this->startServer([
            'log_file' => $log,
            'documents' => [
                'User' => [
                    ['_id' => 'u1', 'name' => 'Alice', 'age_years' => 30, 'email' => null, 'profile' => 'p1', 'post_ids' => ['post1']],
                    ['_id' => 'u2', 'name' => 'Bob', 'age_years' => 25, 'email' => null, 'profile' => 'p2', 'post_ids' => ['post2']],
                ],
                'profiles' => [
                    ['_id' => 'p1', 'bio' => 'one'],
                    ['_id' => 'p2', 'bio' => 'two'],
                ],
                'posts' => [
                    ['_id' => 'post1', 'title' => 'first', 'author_id' => 'u1'],
                    ['_id' => 'post2', 'title' => 'second', 'author_id' => 'u2'],
                ],
            ],
        ]);
        $manager = $this->manager($server);

        try {
            $users = $this->runCoroutine(static fn (): array => $manager->findAll(User::class));
            self::assertCount(2, $users);
            self::assertInstanceOf(Profile::class, $users[0]->profile);
            self::assertSame('one', $users[0]->profile->bio);
            self::assertCount(1, $users[0]->posts);
            self::assertInstanceOf(Post::class, $users[0]->posts[0]);
            self::assertSame($users[0], $users[0]->posts[0]->author);

            $lines = file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $findCount = count(array_filter($lines, static fn (string $line): bool => $line === 'FIND'));
            self::assertSame(3, $findCount);
        } finally {
            @unlink($log);
        }
    }

    #[Test]
    public function identityMapDoesNotKeepDocumentsAlive(): void
    {
        $server = $this->startServer([
            'documents' => [
                'profiles' => [['_id' => 'p1', 'bio' => 'bio']],
            ],
        ]);
        $manager = $this->manager($server);

        $this->runCoroutine(static function () use ($manager): void {
            $profile = $manager->find(Profile::class, 'p1');
            self::assertInstanceOf(Profile::class, $profile);
            $reference = \WeakReference::create($profile);
            unset($profile);
            gc_collect_cycles();
            self::assertNull($reference->get());
        });
    }

    #[Test]
    public function rejectsChangingManagedIdAndChecksUpdateMatchedCount(): void
    {
        $server = $this->startServer([
            'documents' => [
                'profiles' => [['_id' => 'p1', 'bio' => 'bio']],
            ],
        ]);
        $manager = $this->manager($server);

        try {
            $this->runCoroutine(static function () use ($manager): void {
                $profile = $manager->find(Profile::class, 'p1');
                self::assertInstanceOf(Profile::class, $profile);
                $profile->id = 'changed';

                try {
                    $manager->flush();
                    self::fail('Expected id change rejection');
                } catch (OdmException $error) {
                    self::assertStringContainsString('Cannot change identifier', $error->getMessage());
                }
            });
        } finally {
            $server->stop();
        }

        $log = sys_get_temp_dir() . '/renesans-odm-' . bin2hex(random_bytes(6)) . '.log';
        $server = $this->startServer([
            'log_file' => $log,
            'fail_update_zero' => true,
            'documents' => [
                'profiles' => [['_id' => 'p1', 'bio' => 'bio']],
            ],
        ]);
        $manager = $this->manager($server);

        try {
            $this->runCoroutine(static function () use ($manager): void {
                $profile = $manager->find(Profile::class, 'p1');
                self::assertInstanceOf(Profile::class, $profile);
                $profile->bio = 'changed';

                try {
                    $manager->flush();
                    self::fail('Expected matchedCount rejection');
                } catch (OdmException $error) {
                    self::assertStringContainsString('was not found during update', $error->getMessage());
                }
            });
        } finally {
            @unlink($log);
        }
    }

    #[Test]
    public function validatesIdTypesAndHandlesExplicitIntIds(): void
    {
        $factory = new MetadataFactory();

        try {
            $factory->getMetadata(BadIdDocument::class);
            self::fail('Expected unsupported id rejection');
        } catch (OdmException $error) {
            self::assertStringContainsString('supported type', $error->getMessage());
        }

        $server = $this->startServer(['documents' => []]);
        $manager = $this->manager($server);

        $this->runCoroutine(static function () use ($manager): void {
            $document = new IntIdDocument();
            $document->name = 'auto';

            try {
                $manager->persist($document);
                self::fail('Expected int id generation rejection');
            } catch (OdmException $error) {
                self::assertStringContainsString('int identifier must be assigned', $error->getMessage());
            }

            $document->id = 7;
            $manager->persist($document);
            $manager->flush();
            $manager->clear();
            $loaded = $manager->find(IntIdDocument::class, '7');
            self::assertInstanceOf(IntIdDocument::class, $loaded);
            self::assertSame(7, $loaded->id);
        });
    }

    #[Test]
    public function normalizesHexStringReferenceCriteriaToObjectId(): void
    {
        $factory = new MetadataFactory();
        $mapper = new DocumentMapper($factory);
        $metadata = $factory->getMetadata(ObjectRefDocument::class);
        $hex = '507f1f77bcf86cd799439011';

        $mapped = $mapper->mapCriteria($metadata, ['owner' => $hex]);
        self::assertInstanceOf(ObjectId::class, $mapped['owner']);
        self::assertSame($hex, $mapped['owner']->toHex());

        $mappedIn = $mapper->mapCriteria($metadata, ['owner' => ['$in' => [$hex]]]);
        self::assertInstanceOf(ObjectId::class, $mappedIn['owner']['$in'][0]);
        self::assertSame($hex, $mappedIn['owner']['$in'][0]->toHex());
    }

    #[Test]
    public function persistsUpdatesAndRemovesDocumentsThroughFakeServer(): void
    {
        $server = $this->startServer(['documents' => []]);
        $manager = $this->manager($server);

        $this->runCoroutine(static function () use ($manager): void {
            $profile = new Profile();
            $profile->id = 'p1';
            $profile->bio = 'first';
            $manager->persist($profile);
            $manager->flush();
            $manager->clear();

            $loaded = $manager->find(Profile::class, 'p1');
            self::assertInstanceOf(Profile::class, $loaded);
            self::assertSame('first', $loaded->bio);
            $loaded->bio = 'second';
            $manager->flush();
            $manager->clear();

            $reloaded = $manager->find(Profile::class, 'p1');
            self::assertInstanceOf(Profile::class, $reloaded);
            self::assertSame('second', $reloaded->bio);

            $manager->remove($reloaded);
            $manager->flush();
            $manager->clear();
            self::assertNull($manager->find(Profile::class, 'p1'));
        });
    }

    /**
     * @param array<string, mixed> $config
     */
    private function startServer(array $config): FakeMongoServer
    {
        $server = new FakeMongoServer($config);
        $this->servers[] = $server;

        return $server;
    }

    private function manager(FakeMongoServer $server): DocumentManager
    {
        $client = new MongoClient(new MongoClientOptions(
            host: '127.0.0.1',
            port: $server->port(),
            tls: false,
            connectTimeout: 1.0,
            requestTimeout: 2.0,
        ), $this->loop);
        $this->clients[] = $client;

        return new DocumentManager($client, 'testdb', new MetadataFactory());
    }

    private function runCoroutine(callable $callback, float $timeout = 5.0): mixed
    {
        $future = async($callback);
        $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            $now = hrtime(true);

            if ($now >= $deadline) {
                self::fail('ODM operation did not complete in time');
            }

            $this->loop->runOnce(Duration::fromNanoseconds(max(1, min(20_000_000, $deadline - $now))));
        }

        return $future->await();
    }
}
