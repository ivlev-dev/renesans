<?php

declare(strict_types=1);

namespace Renesans\Session\Tests;

use DateTimeZone;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieParser;
use Renesans\Cookie\CookieSigner;
use Renesans\Cookie\SameSite;
use Renesans\Http\Message\ServerRequest;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionOptions;
use Renesans\Session\SessionStoreInterface;
use Renesans\Session\SessionStoreTouchInterface;

final class SessionManagerTest extends TestCase
{
    #[Test]
    public function itCreatesSavesAndLoadsSessions(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(), $this->clock($now));
        $request = $this->request();

        $session = $manager->start($request);

        self::assertTrue($session->isNew());
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $session->id());
        self::assertSame(1000, $session->getCreatedAt());
        self::assertSame(1000, $session->getLastActivityAt());
        self::assertSame(0, $store->count());

        $session->set('user', 42);
        $cookie = $manager->save($session);

        self::assertInstanceOf(Cookie::class, $cookie);
        self::assertSame('renesans_session', $cookie->name);
        self::assertSame($session->id(), $cookie->value);
        self::assertNull($cookie->expiresAt);
        self::assertNull($cookie->maxAge);
        self::assertSame('/', $cookie->path);
        self::assertNull($cookie->domain);
        self::assertTrue($cookie->secure);
        self::assertTrue($cookie->httpOnly);
        self::assertSame(SameSite::Lax, $cookie->sameSite);
        self::assertFalse($cookie->partitioned);
        self::assertFalse($session->isNew());
        self::assertFalse($session->isDirty());
        self::assertFalse($session->requiresCookie());
        self::assertNull($manager->save($session));
        self::assertSame(1, $store->count());

        $now = 1100;
        $loaded = $manager->start($this->request([$cookie->name => $cookie->value]));

        self::assertFalse($loaded->isNew());
        self::assertSame($cookie->value, $loaded->id());
        self::assertSame(42, $loaded->get('user'));
        self::assertSame(1000, $loaded->getCreatedAt());
        self::assertSame(1000, $loaded->getLastActivityAt());
        self::assertNull($manager->save($loaded));
        self::assertSame(1100, $loaded->getLastActivityAt());
        $stored = $store->read($cookie->value);
        self::assertNotNull($stored);
        self::assertSame(1100, $stored['lastActivityAt']);
    }

    #[Test]
    public function itLoadsSessionFromCookieHeader(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(), $this->clock($now));
        $session = $manager->start($this->request());
        $session->set('key', 'value');
        $cookie = $manager->save($session);
        self::assertNotNull($cookie);

        $request = $this->request()->withHeader('Cookie', 'other=1; ' . $cookie->name . '=' . rawurlencode($cookie->value));
        $loaded = $manager->start($request);

        self::assertSame($cookie->value, $loaded->id());
        self::assertSame('value', $loaded->get('key'));
    }

    #[Test]
    public function itBuildsCookieWithCustomFlagsAndSigner(): void
    {
        $now = 1000;
        $signer = new CookieSigner('secret-key');
        $options = new SessionOptions(
            cookieName: 'sid',
            cookieLifetime: 3600,
            secure: true,
            httpOnly: false,
            sameSite: SameSite::Strict,
            path: '/app',
            domain: 'example.com',
            partitioned: true,
            signer: $signer,
            idBytes: 16,
        );
        $manager = new SessionManager(new InMemorySessionStore($this->clock($now)), $options, $this->clock($now));

        $session = $manager->start($this->request());
        $cookie = $manager->save($session);

        self::assertNotNull($cookie);
        self::assertSame('sid', $cookie->name);
        self::assertNotSame($session->id(), $cookie->value);
        self::assertSame($session->id(), $signer->verify($cookie->value, 1000));
        self::assertSame(3600, $cookie->maxAge);
        $expiresAt = $cookie->expiresAt;
        self::assertNotNull($expiresAt);
        self::assertSame(4600, $expiresAt->getTimestamp());
        self::assertSame('UTC', $expiresAt->getTimezone()->getName());
        self::assertSame('/app', $cookie->path);
        self::assertSame('example.com', $cookie->domain);
        self::assertTrue($cookie->secure);
        self::assertFalse($cookie->httpOnly);
        self::assertSame(SameSite::Strict, $cookie->sameSite);
        self::assertTrue($cookie->partitioned);
        self::assertSame(32, strlen($session->id()));

        $parsed = (new CookieParser())->parseSetCookieHeader(
            (new \Renesans\Cookie\CookieFormatter())->build($cookie),
        );
        self::assertNotNull($parsed);
        self::assertSame($cookie->value, $parsed->value);

        $loaded = $manager->start($this->request(['sid' => $cookie->value]));
        self::assertSame($session->id(), $loaded->id());

        $tampered = substr($cookie->value, 0, -1) . ($cookie->value[strlen($cookie->value) - 1] === 'A' ? 'B' : 'A');
        self::assertNotSame($session->id(), $manager->start($this->request(['sid' => $tampered]))->id());

        $now = 4600;
        self::assertNotSame($session->id(), $manager->start($this->request(['sid' => $cookie->value]))->id());
    }

    #[Test]
    public function itIgnoresMalformedAndTamperedCookies(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(), $this->clock($now));
        $values = [
            'garbage',
            str_repeat('a', 63),
            str_repeat('a', 65),
            strtoupper(str_repeat('a', 64)),
            '../' . str_repeat('a', 62),
            str_repeat('a', 64) . 'x',
            "bad\0value",
        ];

        foreach ($values as $value) {
            $session = $manager->start($this->request(['renesans_session' => $value]));

            self::assertTrue($session->isNew());
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $session->id());
            self::assertNotSame($value, $session->id());
        }
    }

    #[Test]
    public function itReplacesCorruptedStoreDataWithNewSession(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(), $this->clock($now));
        $id = str_repeat('a', 64);

        $store->write($id, ['createdAt' => 1000, 'lastActivityAt' => 1000, 'data' => ['bad' => new \stdClass()], 'flash' => []], 60);

        $session = $manager->start($this->request(['renesans_session' => $id]));

        self::assertTrue($session->isNew());
        self::assertNotSame($id, $session->id());
        self::assertNull($store->read($id));

        $store->write($id, ['bogus' => true], 60);

        $session = $manager->start($this->request(['renesans_session' => $id]));

        self::assertTrue($session->isNew());
        self::assertNotSame($id, $session->id());
        self::assertNull($store->read($id));
    }

    #[Test]
    public function itExpiresSessionsByIdleTimeout(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $options = new SessionOptions(idleTimeout: 1800, absoluteTimeout: 86400);
        $manager = new SessionManager($store, $options, $this->clock($now));
        $session = $manager->start($this->request());
        $session->set('user', 7);
        $cookie = $manager->save($session);
        self::assertNotNull($cookie);
        $id = $session->id();

        $now = 2799;
        $loaded = $manager->start($this->request(['renesans_session' => $id]));
        self::assertSame($id, $loaded->id());
        self::assertSame(7, $loaded->get('user'));
        $manager->save($loaded);

        $now = 4598;
        $loaded = $manager->start($this->request(['renesans_session' => $id]));
        self::assertSame($id, $loaded->id());
        $manager->save($loaded);

        $now = 6398;
        $expired = $manager->start($this->request(['renesans_session' => $id]));

        self::assertNotSame($id, $expired->id());
        self::assertTrue($expired->isNew());
        self::assertSame([], $expired->all());
        self::assertNull($store->read($id));
    }

    #[Test]
    public function itExpiresSessionsByAbsoluteTimeout(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $options = new SessionOptions(idleTimeout: 4000, absoluteTimeout: 5000);
        $manager = new SessionManager($store, $options, $this->clock($now));
        $session = $manager->start($this->request());
        $session->set('user', 7);
        $manager->save($session);
        $id = $session->id();

        $now = 4000;
        $loaded = $manager->start($this->request(['renesans_session' => $id]));
        self::assertSame($id, $loaded->id());
        $manager->save($loaded);

        $now = 5500;
        $loaded = $manager->start($this->request(['renesans_session' => $id]));
        self::assertSame($id, $loaded->id());
        $manager->save($loaded);

        $now = 6000;
        $expired = $manager->start($this->request(['renesans_session' => $id]));

        self::assertNotSame($id, $expired->id());
        self::assertTrue($expired->isNew());
        self::assertNull($store->read($id));
    }

    #[Test]
    public function itRegeneratesSessionIdAndDestroysOldSession(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(), $this->clock($now));
        $session = $manager->start($this->request());
        $session->set('user', 7);
        $manager->save($session);
        $oldId = $session->id();

        $loaded = $manager->start($this->request(['renesans_session' => $oldId]));
        $loaded->regenerate();
        $cookie = $manager->save($loaded);

        self::assertNotNull($cookie);
        self::assertNotSame($oldId, $loaded->id());
        self::assertSame($loaded->id(), $cookie->value);
        self::assertNull($store->read($oldId));
        $stored = $store->read($loaded->id());
        self::assertNotNull($stored);
        self::assertSame(7, $stored['data']['user']);
        self::assertTrue($manager->start($this->request(['renesans_session' => $oldId]))->isNew());
    }

    #[Test]
    public function itKeepsOldSessionWhenRegenerateDestroyOldIsFalse(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(), $this->clock($now));
        $session = $manager->start($this->request());
        $session->set('user', 7);
        $manager->save($session);
        $oldId = $session->id();

        $loaded = $manager->start($this->request(['renesans_session' => $oldId]));
        $loaded->regenerate(false);
        $cookie = $manager->save($loaded);

        self::assertNotNull($cookie);
        self::assertNotSame($oldId, $loaded->id());
        self::assertNotNull($store->read($oldId));
        self::assertSame(7, $manager->start($this->request(['renesans_session' => $oldId]))->get('user'));
        self::assertSame(7, $manager->start($this->request(['renesans_session' => $loaded->id()]))->get('user'));
    }

    #[Test]
    public function itInvalidatesAndDestroysSessions(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(), $this->clock($now));
        $session = $manager->start($this->request());
        $session->set('user', 7);
        $session->csrfToken();
        $manager->save($session);
        $oldId = $session->id();

        $loaded = $manager->start($this->request(['renesans_session' => $oldId]));
        $cookie = $manager->invalidate($loaded);

        self::assertNotNull($cookie);
        self::assertNotSame($oldId, $loaded->id());
        self::assertSame($loaded->id(), $cookie->value);
        self::assertNull($store->read($oldId));
        $stored = $store->read($loaded->id());
        self::assertNotNull($stored);
        self::assertSame([], $stored['data']);
        self::assertNull($stored['csrfToken'] ?? null);
        self::assertFalse($loaded->isDestroyed());

        $destroyCookie = $manager->destroy($loaded);

        self::assertNotNull($destroyCookie);
        self::assertSame('', $destroyCookie->value);
        self::assertSame(0, $destroyCookie->maxAge);
        $destroyExpiresAt = $destroyCookie->expiresAt;
        self::assertNotNull($destroyExpiresAt);
        self::assertSame(0, $destroyExpiresAt->getTimestamp());
        self::assertSame('1970-01-01 00:00:00', $destroyExpiresAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        self::assertTrue($destroyCookie->secure);
        self::assertTrue($destroyCookie->httpOnly);
        self::assertSame('/', $destroyCookie->path);
        self::assertFalse($loaded->isDestroyed());
        self::assertTrue($loaded->isPersistedDestroyed());
        self::assertNull($store->read($loaded->id()));
        self::assertNotNull($manager->destroy($loaded));
        self::assertTrue($loaded->isPersistedDestroyed());
    }

    #[Test]
    public function itTouchesUnchangedSessionWithoutRewritingPayload(): void
    {
        $now = 1000;
        $store = new CountingTouchStore($this->clock($now));
        $options = new SessionOptions(idleTimeout: 1500, absoluteTimeout: 10000, gcProbability: 0);
        $manager = new SessionManager($store, $options, $this->clock($now));

        $session = $manager->start($this->request());
        $session->set('user', 7);
        $cookie = $manager->save($session);

        self::assertNotNull($cookie);
        self::assertSame(1, $store->writes);
        $id = $session->id();

        $now = 1500;
        $loaded = $manager->start($this->request(['renesans_session' => $id]));

        self::assertSame($id, $loaded->id());
        self::assertSame(7, $loaded->get('user'));
        self::assertNull($manager->save($loaded));
        self::assertSame(1, $store->writes);
        self::assertSame(1, $store->touches);
        self::assertSame(1500, $loaded->getLastActivityAt());
        self::assertSame(1500, $store->read($id)['lastActivityAt'] ?? null);

        $now = 2600;
        $stillAlive = $manager->start($this->request(['renesans_session' => $id]));

        self::assertSame($id, $stillAlive->id());
        self::assertSame(7, $stillAlive->get('user'));
    }

    #[Test]
    public function itWritesFullPayloadWhenSessionChanges(): void
    {
        $now = 1000;
        $store = new CountingTouchStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $this->clock($now));

        $session = $manager->start($this->request());
        $session->set('user', 1);
        $manager->save($session);
        $id = $session->id();

        $now = 1100;
        $loaded = $manager->start($this->request(['renesans_session' => $id]));
        $loaded->set('user', 2);
        $manager->save($loaded);

        self::assertSame(2, $store->writes);
        self::assertSame(0, $store->touches);
        self::assertSame(2, $store->read($id)['data']['user'] ?? null);
    }

    #[Test]
    public function itPersistsFlashAgingEvenWhenUserDataIsUnchanged(): void
    {
        $now = 1000;
        $store = new CountingTouchStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $this->clock($now));

        $session = $manager->start($this->request());
        $session->flash('notice', 'saved');
        $manager->save($session);
        $id = $session->id();

        self::assertSame(1, $store->writes);
        $storedBefore = $store->read($id);
        self::assertNotNull($storedBefore);
        self::assertSame(['notice' => 'saved'], $storedBefore['flash'] ?? null);

        $now = 1100;
        $loaded = $manager->start($this->request(['renesans_session' => $id]));
        self::assertSame('saved', $loaded->getFlash('notice'));
        $manager->save($loaded);

        self::assertSame(2, $store->writes);
        self::assertSame(0, $store->touches);
        $storedAfter = $store->read($id);
        self::assertNotNull($storedAfter);
        self::assertArrayHasKey('flash', $storedAfter);
        self::assertSame([], $storedAfter['flash']);

        $now = 1200;
        self::assertNull($manager->start($this->request(['renesans_session' => $id]))->getFlash('notice'));
    }

    #[Test]
    public function itRefreshesTtlWhenTouchStoreMissesTheSession(): void
    {
        $now = 1000;
        $store = new CountingTouchStore($this->clock($now));
        $store->failTouch = true;
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $this->clock($now));
        $session = $manager->start($this->request());
        $session->set('user', 7);
        $manager->save($session);
        $id = $session->id();

        $now = 1100;
        $loaded = $manager->start($this->request(['renesans_session' => $id]));
        $manager->save($loaded);

        self::assertSame(1, $store->touches);
        self::assertSame(2, $store->writes);
        self::assertSame(7, $store->read($id)['data']['user'] ?? null);
    }

    #[Test]
    public function itPassesBoundedTtlToStore(): void
    {
        $now = 1000;
        $store = new RecordingStore();
        $options = new SessionOptions(idleTimeout: 86400, absoluteTimeout: 86400);
        $manager = new SessionManager($store, $options, $this->clock($now));
        $session = $manager->start($this->request());
        $manager->save($session);

        self::assertSame([86400], $store->ttls);

        $now = 86000;
        $loaded = $manager->start($this->request(['renesans_session' => $session->id()]));
        $manager->save($loaded);

        self::assertSame([86400, 1400], $store->ttls);
    }

    #[Test]
    public function itCollectsGarbageWithProbabilityOrExplicitly(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $store->write('expired', ['a' => 1], 10);
        $now = 1010;
        $options = new SessionOptions(gcProbability: 0);
        $manager = new SessionManager($store, $options, $this->clock($now));

        self::assertSame(0, $manager->gc());
        self::assertSame(1, $manager->gc(true));
        self::assertNull($store->read('expired'));

        $store->write('expired-two', ['a' => 2], 10);
        $now = 1021;
        $always = new SessionManager($store, new SessionOptions(gcProbability: 100), $this->clock($now));

        self::assertSame(1, $always->gc());
        self::assertSame($options, $manager->getOptions());
        self::assertSame($store, $manager->getStore());
    }

    #[Test]
    public function itDoesNotExtendCookieWhenSessionAlreadyHasOne(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $options = new SessionOptions(cookieLifetime: 3600);
        $manager = new SessionManager($store, $options, $this->clock($now));
        $session = $manager->start($this->request());
        $cookie = $manager->save($session);
        self::assertNotNull($cookie);

        $now = 2000;
        $loaded = $manager->start($this->request(['renesans_session' => $cookie->value]));
        $loaded->set('data', 'changed');

        self::assertNull($manager->save($loaded));
        self::assertSame('changed', $manager->start($this->request(['renesans_session' => $cookie->value]))->get('data'));
    }

    #[Test]
    public function itRefreshesCookieExpirationForDifferentTimestamps(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $options = new SessionOptions(secure: false, cookieLifetime: 60);
        $manager = new SessionManager($store, $options, $this->clock($now));

        $first = $manager->save($manager->start($this->request()));
        self::assertNotNull($first);
        self::assertSame(1060, $first->expiresAt?->getTimestamp());

        $now = 2000;
        $second = $manager->save($manager->start($this->request()));
        self::assertNotNull($second);
        self::assertSame(2060, $second->expiresAt?->getTimestamp());
        self::assertNotSame($first->expiresAt, $second->expiresAt);
    }

    /**
     * @param array<string, string> $cookies
     */
    private function request(array $cookies = []): ServerRequest
    {
        $request = new ServerRequest('GET', 'https://example.com/');

        return $cookies === [] ? $request : $request->withCookieParams($cookies);
    }

    #[Test]
    public function itInvalidatesPersistedSessionsForUser(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(), $this->clock($now));
        $first = $manager->start($this->request());
        $first->set('auth.user_id', 'u-1');
        $firstCookie = $manager->save($first);
        self::assertNotNull($firstCookie);

        $second = $manager->start($this->request());
        $second->set('auth.user_id', 'u-1');
        $secondCookie = $manager->save($second);
        self::assertNotNull($secondCookie);

        $third = $manager->start($this->request());
        $third->set('auth.user_id', 'u-2');
        $thirdCookie = $manager->save($third);
        self::assertNotNull($thirdCookie);

        self::assertSame(2, $manager->destroyForUser('u-1'));

        $reloaded = $manager->start($this->request([$firstCookie->name => $firstCookie->value]));
        self::assertTrue($reloaded->isNew());
        self::assertNull($reloaded->get('auth.user_id'));

        $stillValid = $manager->start($this->request([$thirdCookie->name => $thirdCookie->value]));
        self::assertFalse($stillValid->isNew());
        self::assertSame('u-2', $stillValid->get('auth.user_id'));
    }

    #[Test]
    public function itDelegatesUserSessionRevocationToStoreAndLegacyDuckType(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $store->write('s1', ['data' => ['auth.user_id' => 'u-1']], 60);
        $store->write('s2', ['data' => ['auth.user_id' => 'u-2']], 60);
        $manager = new SessionManager($store, new SessionOptions(), $this->clock($now));

        self::assertTrue($manager->supportsUserRevocation());
        self::assertSame(1, $manager->destroyForUser('u-1'));
        self::assertNull($store->read('s1'));
        self::assertNotNull($store->read('s2'));

        $legacyStore = new class () implements SessionStoreInterface {
            /** @var list<array{0: string, 1: string}> */
            public array $destroyed = [];

            public function read(string $id): ?array
            {
                return null;
            }

            public function write(string $id, array $data, int $ttlSeconds): void
            {
            }

            public function destroy(string $id): void
            {
            }

            public function gc(int $maxLifetimeSeconds): int
            {
                return 0;
            }

            public function destroyForUser(string $userId, string $sessionKey = 'auth.user_id'): int
            {
                $this->destroyed[] = [$userId, $sessionKey];

                return 2;
            }
        };
        $legacyManager = new SessionManager($legacyStore, new SessionOptions(), $this->clock($now));
        self::assertTrue($legacyManager->supportsUserRevocation());
        self::assertSame(2, $legacyManager->destroyForUser('u-1', 'custom_key'));
        self::assertSame([['u-1', 'custom_key']], $legacyStore->destroyed);
        self::assertSame(0, $legacyManager->destroyForUser(''));
    }

    private function clock(mixed &$now): \Closure
    {
        return static function () use (&$now): int {
            return (int) $now;
        };
    }
}

final class CountingTouchStore implements SessionStoreInterface, SessionStoreTouchInterface
{
    /**
     * @var array<string, array{data: array<string, mixed>, expiresAt: int}>
     */
    private array $sessions = [];

    public int $writes = 0;

    public int $touches = 0;

    public bool $failTouch = false;

    /**
     * @param \Closure(): int $clock
     */
    public function __construct(private readonly \Closure $clock)
    {
    }

    public function read(string $id): ?array
    {
        $entry = $this->sessions[$id] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($entry['expiresAt'] <= ($this->clock)()) {
            unset($this->sessions[$id]);

            return null;
        }

        return $entry['data'];
    }

    public function write(string $id, array $data, int $ttlSeconds): void
    {
        $this->writes++;
        $this->sessions[$id] = [
            'data' => $data,
            'expiresAt' => ($this->clock)() + $ttlSeconds,
        ];
    }

    public function touch(string $id, int $ttlSeconds, ?int $lastActivityAt = null): bool
    {
        $this->touches++;

        if ($this->failTouch) {
            return false;
        }

        $entry = $this->sessions[$id] ?? null;

        if ($entry === null || $entry['expiresAt'] <= ($this->clock)()) {
            return false;
        }

        $entry['expiresAt'] = ($this->clock)() + $ttlSeconds;

        if ($lastActivityAt !== null && array_key_exists('lastActivityAt', $entry['data'])) {
            $entry['data']['lastActivityAt'] = $lastActivityAt;
        }

        $this->sessions[$id] = $entry;

        return true;
    }

    public function destroy(string $id): void
    {
        unset($this->sessions[$id]);
    }

    public function gc(int $maxLifetimeSeconds): int
    {
        return 0;
    }
}

final class RecordingStore implements SessionStoreInterface
{
    /**
     * @var array<string, array<string, mixed>>
     */
    private array $sessions = [];

    /**
     * @var list<int>
     */
    public array $ttls = [];

    public function read(string $id): ?array
    {
        return $this->sessions[$id] ?? null;
    }

    public function write(string $id, array $data, int $ttlSeconds): void
    {
        $this->sessions[$id] = $data;
        $this->ttls[] = $ttlSeconds;
    }

    public function destroy(string $id): void
    {
        unset($this->sessions[$id]);
    }

    public function gc(int $maxLifetimeSeconds): int
    {
        return 0;
    }
}
