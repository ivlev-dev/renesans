<?php

declare(strict_types=1);

namespace Renesans\Testing;

use DateTimeImmutable;
use DateTimeZone;
use Renesans\Cookie\Cookie;
use Renesans\Session\FileSessionStore;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\Session;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionMiddleware;
use Renesans\Session\SessionOptions;
use Renesans\Session\SessionStoreInterface;
use RuntimeException;

final class SessionTestHelper
{
    private readonly TestClock $clock;

    private readonly SessionOptions $options;

    private readonly SessionStoreInterface $store;

    private readonly SessionManager $manager;

    public function __construct(
        ?TestClock $clock = null,
        ?SessionOptions $options = null,
        ?SessionStoreInterface $store = null,
    ) {
        $this->clock = $clock ?? new TestClock();
        $this->options = $options ?? new SessionOptions(secure: false, gcProbability: 0);
        $this->store = $store ?? new InMemorySessionStore($this->clock->toClosure());
        $this->manager = new SessionManager($this->store, $this->options, $this->clock->toClosure());
    }

    public static function withFileStore(
        string $directory,
        ?TestClock $clock = null,
        ?SessionOptions $options = null,
    ): self {
        $resolvedClock = $clock ?? new TestClock();

        return new self(
            $resolvedClock,
            $options,
            new FileSessionStore($directory, $resolvedClock->toClosure()),
        );
    }

    public function clock(): TestClock
    {
        return $this->clock;
    }

    public function options(): SessionOptions
    {
        return $this->options;
    }

    public function store(): SessionStoreInterface
    {
        return $this->store;
    }

    public function manager(): SessionManager
    {
        return $this->manager;
    }

    public function middleware(): SessionMiddleware
    {
        return new SessionMiddleware($this->manager);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function createSession(array $data = [], bool $withCsrf = false, ?string $id = null): Session
    {
        return $this->createSessionWithCookie($data, $withCsrf, $id)[0];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{0: Session, 1: Cookie}
     */
    public function createSessionWithCookie(array $data = [], bool $withCsrf = false, ?string $id = null): array
    {
        $now = $this->clock->now();
        $session = new Session(
            id: $id ?? bin2hex(random_bytes(max(1, $this->options->idBytes))),
            data: $data,
            createdAt: $now,
            lastActivityAt: $now,
            isNew: true,
            clock: $this->clock->toClosure(),
            idBytes: $this->options->idBytes,
        );

        if ($withCsrf) {
            $session->csrfToken();
        }

        $cookie = $this->manager->save($session);

        if ($cookie === null) {
            throw new RuntimeException('Unable to persist newly created session');
        }

        return [$session, $cookie];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function createSessionWithCsrf(array $data = []): Session
    {
        return $this->createSession($data, true);
    }

    public function csrfToken(Session $session): string
    {
        $token = $session->csrfToken();
        $this->manager->save($session);

        return $token;
    }

    public function save(Session $session): ?Cookie
    {
        return $this->manager->save($session);
    }

    public function cookieFor(Session $session): Cookie
    {
        $lifetime = $this->options->cookieLifetime;
        $now = $this->clock->now();
        $value = $session->id();

        if ($this->options->signer !== null) {
            $value = $this->options->signer->sign($value, $lifetime, $now);
        }

        $expiresAt = $lifetime > 0
            ? (new DateTimeImmutable('@' . ($now + $lifetime)))->setTimezone(new DateTimeZone('UTC'))
            : null;

        return new Cookie(
            $this->options->cookieName,
            $value,
            $expiresAt,
            $lifetime > 0 ? $lifetime : null,
            $this->options->path,
            $this->options->domain,
            $this->options->secure,
            $this->options->httpOnly,
            $this->options->sameSite,
            $this->options->partitioned,
        );
    }

    public function destroy(Session $session): ?Cookie
    {
        return $this->manager->destroy($session);
    }
}
