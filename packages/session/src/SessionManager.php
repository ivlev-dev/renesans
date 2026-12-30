<?php

declare(strict_types=1);

namespace Renesans\Session;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieParser;
use Renesans\Coroutine\Coroutine;

use function Renesans\Coroutine\delay;

final class SessionManager
{
    private const string HEX_DIGITS = '0123456789abcdef';

    /**
     * @var \Closure(): int
     */
    private readonly \Closure $clock;

    private readonly CookieParser $cookieParser;

    private ?int $cachedTimestamp = null;

    private ?DateTimeImmutable $cachedDateTime = null;

    private static ?DateTimeZone $utc = null;

    private const float LOCK_RETRY_SECONDS = 0.005;

    private const float LOCK_WAIT_TIMEOUT_SECONDS = 5.0;

    /**
     * @var array<int, array{id: string, token: string}>
     */
    private array $sessionLocks = [];

    public function __construct(
        private readonly SessionStoreInterface $store,
        private readonly SessionOptions $options = new SessionOptions(),
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
        $this->cookieParser = new CookieParser();
    }

    public function start(ServerRequestInterface $request): Session
    {
        $now = $this->now();

        if ($request->getCookieParams() === [] && $request->getHeader('Cookie') === []) {
            return $this->createSession($now);
        }

        $cookies = $this->cookieParser->fromRequest($request);
        $raw = $cookies[$this->options->cookieName] ?? null;

        if ($raw === null || $raw === '') {
            return $this->createSession($now);
        }

        $id = $raw;

        if ($this->options->signer !== null) {
            $verified = $this->options->signer->verify($raw, $now);

            if ($verified === null) {
                return $this->createSession($now);
            }

            $id = $verified;
        }

        if (!$this->isValidId($id)) {
            return $this->createSession($now);
        }

        $lock = $this->acquireSessionLock($id);

        try {
            $payload = $this->store->read($id);

            if ($payload === null) {
                $this->releaseLockById($lock);

                return $this->createSession($now);
            }

            try {
                $session = Session::fromStorage($id, $payload, $this->clock, $this->options->idBytes);
            } catch (InvalidSessionException) {
                $this->store->destroy($id);
                $this->releaseLockById($lock);

                return $this->createSession($now);
            }

            $idleExpired = $now - $session->getLastActivityAt() >= $this->options->idleTimeout;
            $absoluteExpired = $now - $session->getCreatedAt() >= $this->options->absoluteTimeout;

            if ($idleExpired || $absoluteExpired) {
                $this->store->destroy($id);
                $this->releaseLockById($lock);

                return $this->createSession($now);
            }

            $this->attachLock($session, $lock);
        } catch (\Throwable $error) {
            $this->releaseLockById($lock);

            throw $error;
        }

        return $session;
    }

    public function save(Session $session): ?Cookie
    {
        $now = $this->now();

        try {
            return $this->saveWithLock($session, $now);
        } finally {
            $this->releaseLock($session);
        }
    }

    private function saveWithLock(Session $session, int $now): ?Cookie
    {
        $pendingIds = $session->pendingDestroyIds();

        if ($session->isPersistedDestroyed() && !$session->isDestroyed()) {
            return $this->buildDeletionCookie();
        }

        if ($session->isDestroyed()) {
            $ids = $pendingIds;

            if (!in_array($session->id(), $ids, true)) {
                $ids[] = $session->id();
            }

            foreach ($ids as $id) {
                $this->store->destroy($id);
            }

            $session->markPersisted($now);

            return $this->buildDeletionCookie();
        }

        $absoluteRemaining = $session->getCreatedAt() + $this->options->absoluteTimeout - $now;

        if ($absoluteRemaining <= 0) {
            $this->store->destroy($session->id());
            $session->destroy();
            $session->markPersisted($now);

            return $this->buildDeletionCookie();
        }

        $needsCookie = $session->requiresCookie();
        $ttl = max(1, min($this->options->idleTimeout, $absoluteRemaining));
        $payloadChanged = $session->isNew() || $session->isDirty();
        $session->ageFlash();
        $payloadChanged = $payloadChanged || $session->isDirty();
        $session->touchActivity($now);

        if (!$payloadChanged && $this->store instanceof SessionStoreTouchInterface) {
            $touched = $this->store instanceof SessionStoreClockInterface
                ? $this->store->touchAt($session->id(), $ttl, $now, $now)
                : $this->store->touch($session->id(), $ttl, $now);

            if ($touched) {
                foreach ($pendingIds as $id) {
                    $this->store->destroy($id);
                }

                $session->markPersisted($now);

                if (!$needsCookie) {
                    return null;
                }

                return $this->buildSessionCookie($session->id(), $now);
            }

            $payloadChanged = true;
        }

        if ($payloadChanged || !$this->store instanceof SessionStoreTouchInterface) {
            $payload = $session->toStorage();

            if ($this->store instanceof SessionStoreClockInterface) {
                $this->store->writeAt($session->id(), $payload, $ttl, $now);
            } else {
                $this->store->write($session->id(), $payload, $ttl);
            }
        }

        foreach ($pendingIds as $id) {
            $this->store->destroy($id);
        }

        $session->markPersisted($now);

        if (!$needsCookie) {
            return null;
        }

        return $this->buildSessionCookie($session->id(), $now);
    }

    public function release(Session $session): void
    {
        $this->releaseLock($session);
    }

    public function invalidate(Session $session): ?Cookie
    {
        $session->invalidate();

        return $this->save($session);
    }

    public function destroy(Session $session): ?Cookie
    {
        $session->destroy();

        return $this->save($session);
    }

    public function gc(bool $force = false): int
    {
        if (!$force) {
            $probability = $this->options->gcProbability;

            if ($probability <= 0) {
                return 0;
            }

            if ($probability < 100 && random_int(1, 100) > $probability) {
                return 0;
            }
        }

        return $this->store->gc($this->options->absoluteTimeout);
    }

    public function getOptions(): SessionOptions
    {
        return $this->options;
    }

    public function getStore(): SessionStoreInterface
    {
        return $this->store;
    }

    public function supportsUserRevocation(): bool
    {
        return $this->store instanceof SessionStoreUserInterface || is_callable([$this->store, 'destroyForUser']);
    }

    public function destroyForUser(string $userId, string $sessionKey = 'auth.user_id'): int
    {
        if ($userId === '' || $sessionKey === '') {
            return 0;
        }

        if ($this->store instanceof SessionStoreUserInterface) {
            return $this->store->destroyForUser($userId, $sessionKey);
        }

        if (is_callable([$this->store, 'destroyForUser'])) {
            $result = \Closure::fromCallable([$this->store, 'destroyForUser'])($userId, $sessionKey);

            return is_int($result) ? $result : 0;
        }

        error_log(sprintf(
            'SessionManager: store %s does not implement %s; sessions for user were not revoked.',
            $this->store::class,
            SessionStoreUserInterface::class,
        ));

        return 0;
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    /**
     * @return array{id: string, token: string}|null
     */
    private function acquireSessionLock(string $id): ?array
    {
        if (!$this->store instanceof SessionStoreLockInterface) {
            return null;
        }

        $token = bin2hex(random_bytes(16));
        $ttl = max(30, min($this->options->absoluteTimeout, 300));
        $deadline = hrtime(true) + (int) (self::LOCK_WAIT_TIMEOUT_SECONDS * 1_000_000_000);

        while (!$this->store->acquireLock($id, $token, $ttl)) {
            if (hrtime(true) >= $deadline) {
                throw new SessionStoreException('Unable to acquire session lock');
            }

            if (Coroutine::getCurrent() !== null) {
                delay(self::LOCK_RETRY_SECONDS);
            } else {
                usleep((int) (self::LOCK_RETRY_SECONDS * 1_000_000));
            }
        }

        return ['id' => $id, 'token' => $token];
    }

    /**
     * @param array{id: string, token: string}|null $lock
     */
    private function attachLock(Session $session, ?array $lock): void
    {
        if ($lock === null) {
            return;
        }

        $objectId = spl_object_id($session);
        $this->sessionLocks[$objectId] = $lock;
        $session->attachLockReleaser(function () use ($objectId): void {
            $lock = $this->sessionLocks[$objectId] ?? null;

            if ($lock === null) {
                return;
            }

            unset($this->sessionLocks[$objectId]);
            $this->releaseLockById($lock);
        });
    }

    private function releaseLock(Session $session): void
    {
        $lock = $this->sessionLocks[spl_object_id($session)] ?? null;

        if ($lock === null) {
            return;
        }

        unset($this->sessionLocks[spl_object_id($session)]);
        $this->releaseLockById($lock);
    }

    /**
     * @param array{id: string, token: string}|null $lock
     */
    private function releaseLockById(?array $lock): void
    {
        if ($lock === null || !$this->store instanceof SessionStoreLockInterface) {
            return;
        }

        $this->store->releaseLock($lock['id'], $lock['token']);
    }

    private function createSession(int $now): Session
    {
        $id = bin2hex(random_bytes($this->options->idBytes > 0 ? $this->options->idBytes : 1));

        return new Session(
            $id,
            [],
            $now,
            $now,
            [],
            null,
            true,
            $this->clock,
            $this->options->idBytes,
        );
    }

    private function isValidId(string $id): bool
    {
        return strlen($id) === $this->options->idBytes * 2
            && strspn($id, self::HEX_DIGITS) === strlen($id);
    }

    private function buildSessionCookie(string $id, int $now): Cookie
    {
        $lifetime = $this->options->cookieLifetime;
        $maxAge = $lifetime > 0 ? $lifetime : null;
        $expiresAt = $lifetime > 0 ? $this->utcTimestamp($now + $lifetime) : null;
        $value = $id;

        if ($this->options->signer !== null) {
            $value = $this->options->signer->sign($id, $lifetime, $now);
        }

        return new Cookie(
            $this->options->cookieName,
            $value,
            $expiresAt,
            $maxAge,
            $this->options->path,
            $this->options->domain,
            $this->options->secure,
            $this->options->httpOnly,
            $this->options->sameSite,
            $this->options->partitioned,
        );
    }

    private function buildDeletionCookie(): Cookie
    {
        return new Cookie(
            $this->options->cookieName,
            '',
            $this->utcTimestamp(0),
            0,
            $this->options->path,
            $this->options->domain,
            $this->options->secure,
            $this->options->httpOnly,
            $this->options->sameSite,
            $this->options->partitioned,
        );
    }

    private function utcTimestamp(int $timestamp): DateTimeImmutable
    {
        if ($this->cachedTimestamp === $timestamp && $this->cachedDateTime !== null) {
            return clone $this->cachedDateTime;
        }

        $date = (new DateTimeImmutable('@' . $timestamp))->setTimezone(self::$utc ??= new DateTimeZone('UTC'));
        $this->cachedTimestamp = $timestamp;
        $this->cachedDateTime = $date;

        return $date;
    }
}
