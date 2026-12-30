<?php

declare(strict_types=1);

namespace Renesans\Session\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\ServerRequest;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\Session;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionOptions;
use Renesans\Session\SessionStoreException;
use Renesans\Session\SessionStoreInterface;
use Renesans\Session\SessionStoreLockInterface;
use Renesans\Session\SessionStoreTouchInterface;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class SessionLockingTest extends TestCase
{
    private function request(string $id): ServerRequest
    {
        return (new ServerRequest('GET', 'https://example.com/'))->withCookieParams(['renesans_session' => $id]);
    }

    private function runCoroutine(callable $callback): mixed
    {
        $loop = new EventLoop();
        Loop::set($loop);

        try {
            $future = Coroutine::createOn($loop, $callback)->getFuture();

            while (!$future->isSettled()) {
                $loop->runOnce(Duration::fromMilliseconds(5));
            }

            return $future->await();
        } finally {
            Loop::reset();
        }
    }

    #[Test]
    public function concurrentRequestsWithSameSessionIdAreSerialized(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new InMemorySessionStore($clock);
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $clock);
        $first = $manager->start(new ServerRequest('GET', 'https://example.com/'));
        $first->set('a', 1);
        $cookie = $manager->save($first);
        self::assertNotNull($cookie);
        $id = $first->id();

        $this->runCoroutine(function () use ($manager, $id): void {
            $order = [];
            $firstFuture = async(function () use ($manager, $id, &$order): void {
                $session = $manager->start($this->request($id));
                $order[] = 'first-start';
                $session->set('from', 'first');
                delay(0.03);
                $manager->save($session);
                $order[] = 'first-saved';
            });
            delay(0.005);
            $secondFuture = async(function () use ($manager, $id, &$order): void {
                $session = $manager->start($this->request($id));
                $order[] = 'second-start';
                self::assertSame(1, $session->get('a'));
                self::assertSame('first', $session->get('from'));
                $session->set('from', 'second');
                $manager->save($session);
            });

            Future::all([$firstFuture, $secondFuture])->await();

            self::assertSame(['first-start', 'first-saved', 'second-start'], $order);
        });

        $stored = $store->read($id);
        self::assertNotNull($stored);
        self::assertSame('second', $stored['data']['from'] ?? null);
        self::assertSame(1, $stored['data']['a'] ?? null);
    }

    #[Test]
    public function rotationCannotResurrectOldSessionId(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new InMemorySessionStore($clock);
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $clock);
        $session = $manager->start(new ServerRequest('GET', 'https://example.com/'));
        $session->set('user', 7);
        $cookie = $manager->save($session);
        self::assertNotNull($cookie);
        $oldId = $session->id();

        $newId = null;
        $secondId = null;

        $this->runCoroutine(function () use ($manager, $oldId, &$newId, &$secondId): void {
            $rotating = async(function () use ($manager, $oldId, &$newId): void {
                $session = $manager->start($this->request($oldId));
                $session->regenerate();
                $newId = $session->id();
                delay(0.02);
                $manager->save($session);
            });
            delay(0.005);
            $stale = async(function () use ($manager, $oldId, &$secondId): void {
                $session = $manager->start($this->request($oldId));
                $secondId = $session->id();
                $session->set('stale', true);
                $manager->save($session);
            });

            Future::all([$rotating, $stale])->await();
        });

        self::assertNotNull($newId);
        self::assertNotNull($secondId);
        self::assertNotSame($oldId, $newId);
        self::assertNotSame($oldId, $secondId);
        self::assertNull($store->read($oldId));
        self::assertNotNull($store->read($newId));
    }

    #[Test]
    public function failedWriteKeepsOldSessionAndReleasesLock(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $inner = new InMemorySessionStore($clock);
        $store = new FailingWriteSessionStore($inner);
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $clock);
        $session = $manager->start(new ServerRequest('GET', 'https://example.com/'));
        $session->set('user', 7);
        $cookie = $manager->save($session);
        self::assertNotNull($cookie);
        $oldId = $session->id();

        $store->failWrites = true;

        try {
            $loaded = $manager->start(
                (new ServerRequest('GET', 'https://example.com/'))->withCookieParams(['renesans_session' => $oldId]),
            );
            $loaded->regenerate();
            $manager->save($loaded);
            self::fail('Expected write failure');
        } catch (SessionStoreException) {
            self::addToAssertionCount(1);
        }

        self::assertNotNull($inner->read($oldId));

        $store->failWrites = false;
        $loadedAgain = $manager->start(
            (new ServerRequest('GET', 'https://example.com/'))->withCookieParams(['renesans_session' => $oldId]),
        );
        self::assertSame($oldId, $loadedAgain->id());
        self::assertSame(7, $loadedAgain->get('user'));
    }

    #[Test]
    public function touchStoreStillHonorsIdleTimeoutFromLastActivity(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new StaleTouchSessionStore($clock);
        $options = new SessionOptions(idleTimeout: 10, absoluteTimeout: 1000, gcProbability: 0);
        $manager = new SessionManager($store, $options, $clock);

        $session = $manager->start(new ServerRequest('GET', 'https://example.com/'));
        $session->set('user', 1);
        $manager->save($session);
        $id = $session->id();

        $now = 1025;
        $expired = $manager->start(
            (new ServerRequest('GET', 'https://example.com/'))->withCookieParams(['renesans_session' => $id]),
        );

        self::assertTrue($expired->isNew());
        self::assertNotSame($id, $expired->id());
        self::assertNull($store->read($id));
    }

    #[Test]
    public function middlewareReleasesLockOnErrorResponse(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new InMemorySessionStore($clock);
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $clock);
        $first = $manager->start(new ServerRequest('GET', 'https://example.com/'));
        $first->set('user', 1);
        $cookie = $manager->save($first);
        self::assertNotNull($cookie);

        $session = $manager->start(
            (new ServerRequest('GET', 'https://example.com/'))->withCookieParams(['renesans_session' => $first->id()]),
        );
        $manager->release($session);

        $again = $manager->start(
            (new ServerRequest('GET', 'https://example.com/'))->withCookieParams(['renesans_session' => $first->id()]),
        );
        self::assertSame($first->id(), $again->id());
    }
}

final class FailingWriteSessionStore implements SessionStoreInterface, SessionStoreLockInterface, SessionStoreTouchInterface
{
    public bool $failWrites = false;

    public function __construct(private readonly InMemorySessionStore $inner)
    {
    }

    public function read(string $id): ?array
    {
        return $this->inner->read($id);
    }

    public function write(string $id, array $data, int $ttlSeconds): void
    {
        if ($this->failWrites) {
            throw new SessionStoreException('write failed');
        }

        $this->inner->write($id, $data, $ttlSeconds);
    }

    public function destroy(string $id): void
    {
        $this->inner->destroy($id);
    }

    public function gc(int $maxLifetimeSeconds): int
    {
        return $this->inner->gc($maxLifetimeSeconds);
    }

    public function touch(string $id, int $ttlSeconds, ?int $lastActivityAt = null): bool
    {
        return $this->inner->touch($id, $ttlSeconds, $lastActivityAt);
    }

    public function acquireLock(string $id, string $token, int $ttlSeconds): bool
    {
        return $this->inner->acquireLock($id, $token, $ttlSeconds);
    }

    public function releaseLock(string $id, string $token): void
    {
        $this->inner->releaseLock($id, $token);
    }
}

final class StaleTouchSessionStore implements SessionStoreInterface, SessionStoreTouchInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $sessions = [];

    public function __construct(\Closure $clock)
    {
        unset($clock);
    }

    public function read(string $id): ?array
    {
        return $this->sessions[$id] ?? null;
    }

    public function write(string $id, array $data, int $ttlSeconds): void
    {
        $this->sessions[$id] = $data;
    }

    public function destroy(string $id): void
    {
        unset($this->sessions[$id]);
    }

    public function gc(int $maxLifetimeSeconds): int
    {
        return 0;
    }

    public function touch(string $id, int $ttlSeconds, ?int $lastActivityAt = null): bool
    {
        return isset($this->sessions[$id]);
    }
}
