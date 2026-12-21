<?php

declare(strict_types=1);

namespace Renesans\Session\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Session\InvalidSessionException;
use Renesans\Session\Session;

final class SessionTest extends TestCase
{
    #[Test]
    public function itStoresReadsChecksRemovesAndClearsData(): void
    {
        $session = $this->session();

        self::assertNull($session->get('missing'));
        self::assertSame('fallback', $session->get('missing', 'fallback'));
        self::assertFalse($session->has('user'));

        $session->set('user', ['id' => 42, 'name' => 'Alice']);
        $session->set('null', null);

        self::assertTrue($session->has('user'));
        self::assertTrue($session->has('null'));
        self::assertSame(['id' => 42, 'name' => 'Alice'], $session->get('user'));
        self::assertNull($session->get('null', 'fallback'));
        self::assertSame(['user' => ['id' => 42, 'name' => 'Alice'], 'null' => null], $session->all());
        self::assertTrue($session->isDirty());

        $session->remove('user');

        self::assertFalse($session->has('user'));
        self::assertSame(['null' => null], $session->all());

        $session->clear();

        self::assertSame([], $session->all());
    }

    #[Test]
    public function itValidatesKeysAndSerializableValues(): void
    {
        $session = $this->session();

        try {
            $session->set('', 'value');
            self::fail('Expected invalid key exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $session->set("bad\0key", 'value');
            self::fail('Expected invalid key exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $session->set('object', new \stdClass());
            self::fail('Expected unserializable value exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $session->set('float', INF);
            self::fail('Expected non-finite float exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $session->set('scalars', [
            'string' => 'текст',
            'binary' => "\x00\xFF\xFE",
            'int' => PHP_INT_MAX,
            'float' => 1.25,
            'bool' => false,
            'null' => null,
            'nested' => [1, 2, ['a' => 'b']],
        ]);

        self::assertSame("\x00\xFF\xFE", $session->get('scalars')['binary']);
    }

    #[Test]
    public function itPushesAndPullsValues(): void
    {
        $session = $this->session();

        $session->push('items', 'first');
        $session->push('items', 'second');

        self::assertSame(['first', 'second'], $session->get('items'));
        self::assertSame(['first', 'second'], $session->pull('items'));
        self::assertFalse($session->has('items'));
        self::assertSame('default', $session->pull('items', 'default'));

        $session->set('scalar', 'value');

        $this->expectException(InvalidArgumentException::class);
        $session->push('scalar', 'next');
    }

    #[Test]
    public function itHandlesFlashLifecycleAcrossRequests(): void
    {
        $now = 1000;
        $clock = $this->clock($now);
        $session = $this->session(clock: $clock);

        $session->flash('status', 'saved');

        self::assertTrue($session->hasFlash('status'));
        self::assertSame('saved', $session->getFlash('status'));
        self::assertSame('fallback', $session->getFlash('missing', 'fallback'));

        $session->ageFlash();

        $next = Session::fromStorage($session->id(), $session->toStorage(), $clock);

        self::assertSame('saved', $next->getFlash('status'));
        self::assertTrue($next->hasFlash('status'));

        $next->ageFlash();
        $third = Session::fromStorage($next->id(), $next->toStorage(), $clock);

        self::assertFalse($third->hasFlash('status'));
        self::assertNull($third->getFlash('status'));
    }

    #[Test]
    public function itReflashesAndKeepsSelectedFlashValues(): void
    {
        $now = 1000;
        $clock = $this->clock($now);
        $session = $this->session(clock: $clock);

        $session->flash('one', 1);
        $session->flash('two', 2);
        $session->ageFlash();

        $next = Session::fromStorage($session->id(), $session->toStorage(), $clock);
        $next->keep('one');
        $next->ageFlash();

        $third = Session::fromStorage($next->id(), $next->toStorage(), $clock);

        self::assertSame(1, $third->getFlash('one'));
        self::assertFalse($third->hasFlash('two'));

        $third->reflash();
        $third->ageFlash();

        $fourth = Session::fromStorage($third->id(), $third->toStorage(), $clock);

        self::assertSame(1, $fourth->getFlash('one'));
    }

    #[Test]
    public function itOverridesExistingFlashWithNewFlashInSameRequest(): void
    {
        $now = 1000;
        $clock = $this->clock($now);
        $session = $this->session(clock: $clock);

        $session->flash('message', 'old');
        $session->ageFlash();

        $next = Session::fromStorage($session->id(), $session->toStorage(), $clock);
        $next->flash('message', 'new');

        self::assertSame('new', $next->getFlash('message'));
        self::assertSame(['message' => 'new'], $next->allFlash());
    }

    #[Test]
    public function itGeneratesAndValidatesCsrfTokens(): void
    {
        $session = $this->session();

        self::assertFalse($session->validateCsrfToken(null));
        self::assertFalse($session->validateCsrfToken(''));
        self::assertNull($session->toStorage()['csrfToken']);

        $token = $session->csrfToken();

        self::assertSame(64, strlen($token));
        self::assertSame($token, $session->getCsrfToken());
        self::assertTrue($session->validateCsrfToken($token));
        self::assertFalse($session->validateCsrfToken('wrong'));
        self::assertFalse($session->validateCsrfToken(substr($token, 0, -1)));

        $newToken = $session->regenerateCsrfToken();

        self::assertNotSame($token, $newToken);
        self::assertTrue($session->validateCsrfToken($newToken));
        self::assertFalse($session->validateCsrfToken($token));
    }

    #[Test]
    public function itRegeneratesSessionIdAndPreservesData(): void
    {
        $session = $this->session();
        $oldId = $session->id();
        $session->set('user', 7);

        $session->regenerate();

        self::assertNotSame($oldId, $session->id());
        self::assertSame(64, strlen($session->id()));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $session->id());
        self::assertSame(7, $session->get('user'));
        self::assertSame([$oldId], $session->pendingDestroyIds());
        self::assertTrue($session->isRegenerated());
        self::assertTrue($session->requiresCookie());
    }

    #[Test]
    public function itKeepsOldIdWhenRegenerateDestroyOldIsFalse(): void
    {
        $session = $this->session();
        $oldId = $session->id();

        $session->regenerate(false);

        self::assertNotSame($oldId, $session->id());
        self::assertSame([], $session->pendingDestroyIds());
    }

    #[Test]
    public function itInvalidatesSessionDataAndCreatesNewId(): void
    {
        $now = 1000;
        $session = $this->session(clock: $this->clock($now));
        $oldId = $session->id();
        $session->set('user', 7);
        $session->flash('status', 'ok');
        $session->csrfToken();
        $session->markPersisted($now);

        $session->invalidate();

        self::assertNotSame($oldId, $session->id());
        self::assertSame([$oldId], $session->pendingDestroyIds());
        self::assertSame([], $session->all());
        self::assertSame([], $session->allFlash());
        self::assertNull($session->toStorage()['csrfToken']);
        self::assertTrue($session->isNew());
        self::assertTrue($session->requiresCookie());
        self::assertFalse($session->isDestroyed());
    }

    #[Test]
    public function itDestroysSession(): void
    {
        $session = $this->session();
        $session->set('user', 7);
        $session->flash('status', 'ok');
        $session->csrfToken();

        $session->destroy();

        self::assertTrue($session->isDestroyed());
        self::assertSame([], $session->all());
        self::assertSame([], $session->allFlash());
        self::assertNull($session->toStorage()['csrfToken']);
    }

    #[Test]
    public function itTracksTimestampsAndTouches(): void
    {
        $now = 1000;
        $clock = $this->clock($now);
        $session = new Session(bin2hex(random_bytes(32)), [], 1000, 1000, [], null, false, $clock);

        self::assertFalse($session->isNew());
        self::assertFalse($session->isDirty());
        self::assertSame(1000, $session->getCreatedAt());
        self::assertSame(1000, $session->getLastActivityAt());

        $now = 1600;
        $session->touch();

        self::assertSame(1000, $session->getCreatedAt());
        self::assertSame(1600, $session->getLastActivityAt());
        self::assertTrue($session->isDirty());
    }

    #[Test]
    public function itUpdatesActivityWithoutMarkingContentDirty(): void
    {
        $now = 1000;
        $session = new Session(bin2hex(random_bytes(32)), [], 1000, 1000, [], null, false, $this->clock($now));

        $now = 1600;
        $session->touchActivity();

        self::assertSame(1600, $session->getLastActivityAt());
        self::assertFalse($session->isDirty());
        self::assertSame(1600, $session->toStorage()['lastActivityAt']);
    }

    #[Test]
    public function itUsesConfiguredIdBytes(): void
    {
        $session = new Session('abc', [], 1000, 1000, [], null, true, $this->fixedClock(1000), 16);

        $session->regenerate();

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $session->id());
    }

    #[Test]
    public function itRoundsTripsStoragePayload(): void
    {
        $now = 1000;
        $clock = $this->clock($now);
        $session = new Session('abc', [], 1000, 1000, [], null, true, $clock);
        $session->set('binary', "\x00\xFF");
        $session->set('float', 1.5);
        $session->set('list', [1, 'two', 3.0]);
        $session->set('map', ['key' => null]);
        $session->flash('notice', 'ok');
        $session->ageFlash();
        $token = $session->csrfToken();

        $restored = Session::fromStorage(
            'abc',
            $session->toStorage(),
            $clock,
        );

        self::assertSame("\x00\xFF", $restored->get('binary'));
        self::assertSame(1.5, $restored->get('float'));
        self::assertSame([1, 'two', 3.0], $restored->get('list'));
        self::assertSame(['key' => null], $restored->get('map'));
        self::assertSame('ok', $restored->getFlash('notice'));
        self::assertSame($token, $restored->csrfToken());
    }

    #[Test]
    public function itRejectsCorruptedStoragePayload(): void
    {
        $clock = $this->fixedClock(1000);

        foreach ([
            [],
            ['createdAt' => 'bad', 'lastActivityAt' => 1000, 'data' => [], 'flash' => []],
            ['createdAt' => 1000, 'lastActivityAt' => 1000, 'data' => 'bad', 'flash' => []],
            ['createdAt' => 1000, 'lastActivityAt' => 1000, 'data' => [1 => 'bad-key'], 'flash' => []],
            ['createdAt' => 1000, 'lastActivityAt' => 1000, 'data' => ['x' => new \stdClass()], 'flash' => []],
            ['createdAt' => 1000, 'lastActivityAt' => 1000, 'data' => [], 'flash' => [], 'csrfToken' => ''],
        ] as $payload) {
            try {
                Session::fromStorage('abc', $payload, $clock);
                self::fail('Expected corrupted session exception');
            } catch (InvalidSessionException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function itMarksPersistedSessionClean(): void
    {
        $session = $this->session();
        $session->set('key', 'value');
        $session->regenerate();

        $session->markPersisted(2000);

        self::assertFalse($session->isNew());
        self::assertFalse($session->isDirty());
        self::assertFalse($session->requiresCookie());
        self::assertFalse($session->isRegenerated());
        self::assertSame([], $session->pendingDestroyIds());
        self::assertSame(2000, $session->getLastActivityAt());
    }

    #[Test]
    public function itRejectsEmptyIdWhenRestoringFromStorage(): void
    {
        $this->expectException(InvalidSessionException::class);

        Session::fromStorage('', [
            'createdAt' => 1000,
            'lastActivityAt' => 1000,
            'data' => [],
            'flash' => [],
        ], $this->fixedClock(1000));
    }

    #[Test]
    public function itValidatesNestedStorageDataOnlyOnce(): void
    {
        $clock = $this->fixedClock(1000);
        $session = Session::fromStorage('abc', [
            'createdAt' => 1000,
            'lastActivityAt' => 1000,
            'data' => [
                'nested' => ['a' => [1, 2, 3.5, null, false, "\x00"]],
            ],
            'flash' => [
                'notice' => 'ok',
            ],
        ], $clock);

        self::assertSame(['a' => [1, 2, 3.5, null, false, "\x00"]], $session->get('nested'));
        self::assertSame('ok', $session->getFlash('notice'));
    }

    private function session(?string $id = null, ?\Closure $clock = null): Session
    {
        return new Session(
            $id ?? bin2hex(random_bytes(32)),
            [],
            1000,
            1000,
            [],
            null,
            true,
            $clock ?? $this->fixedClock(1000),
        );
    }

    private function fixedClock(int $now): \Closure
    {
        return static fn (): int => $now;
    }

    private function clock(mixed &$now): \Closure
    {
        return static function () use (&$now): int {
            return (int) $now;
        };
    }
}
