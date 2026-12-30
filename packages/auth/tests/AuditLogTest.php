<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Renesans\Auth\ApiTokenGuard;
use Renesans\Auth\ApiTokenManager;
use Renesans\Auth\ApiTokenOptions;
use Renesans\Auth\Audit\AuditAction;
use Renesans\Auth\Audit\AuditEvent;
use Renesans\Auth\Audit\AuditOutcome;
use Renesans\Auth\Audit\AuditQuery;
use Renesans\Auth\Audit\AuditTrail;
use Renesans\Auth\Audit\CallableAuditLog;
use Renesans\Auth\Audit\InMemoryAuditLog;
use Renesans\Auth\Audit\NullAuditLog;
use Renesans\Auth\Audit\PsrAuditLogger;
use Renesans\Auth\Audit\SensitiveDataMasker;
use Renesans\Auth\AuthManager;
use Renesans\Auth\Gate;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryApiTokenStore;
use Renesans\Auth\InMemoryPasswordResetStore;
use Renesans\Auth\InMemoryRememberTokenStore;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\PasswordResetManager;
use Renesans\Auth\PasswordResetOptions;
use Renesans\Auth\RememberMeManager;
use Renesans\Auth\RememberMeOptions;
use Renesans\Auth\SessionGuard;
use Renesans\Auth\Tests\Support\AuthTestSupport;
use Renesans\Cookie\CookieJar;
use Renesans\Http\Message\ServerRequest;
use Renesans\Security\ClientIpResolver;
use Renesans\Security\TrustedProxies;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\Password\PasswordPolicy;
use Renesans\Password\PasswordPolicyException;
use Renesans\Session\Session;

final class AuditLogTest extends TestCase
{
    use AuthTestSupport;

    #[Test]
    public function auditEventIsImmutableAndMasksSensitiveMetadataRecursively(): void
    {
        $event = new AuditEvent(
            timestamp: 100,
            actorId: 'u-1',
            actorType: AuditAction::ACTOR_USER,
            action: AuditAction::AUTH_LOGIN_FAILED,
            resource: 'user:u-1',
            ip: '127.0.0.1',
            requestId: 'req-1',
            outcome: AuditOutcome::FAILURE,
            metadata: [
                'password' => 'TopSecret123',
                'nested' => [
                    'api_key' => 'key-123',
                    'Token' => 'tok-456',
                    'safe' => 'ok',
                    'list' => [['secret' => 'hidden', 'attempts' => 3]],
                ],
                'authorization' => 'Bearer abc.def.ghi',
                'safe_bearer' => 'Bearer abc.def.ghi',
                'jwt' => 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.signature',
                'recovery_code' => 'ABCD-EFGH',
                'code' => '123456',
                'attempts' => 3,
                'object' => new \stdClass(),
            ],
        );

        self::assertSame(100, $event->timestamp);
        self::assertSame('u-1', $event->actorId);
        self::assertSame('user', $event->actorType);
        self::assertSame('auth.login.failed', $event->action);
        self::assertSame('failure', $event->outcome);
        self::assertSame(SensitiveDataMasker::REDACTED, $event->metadata['password']);
        self::assertSame(SensitiveDataMasker::REDACTED, $event->metadata['authorization']);
        self::assertSame(SensitiveDataMasker::REDACTED, $event->metadata['safe_bearer']);
        self::assertSame(SensitiveDataMasker::REDACTED, $event->metadata['jwt']);
        self::assertSame(SensitiveDataMasker::REDACTED, $event->metadata['recovery_code']);
        self::assertSame(SensitiveDataMasker::REDACTED, $event->metadata['code']);
        self::assertSame(3, $event->metadata['attempts']);
        self::assertSame('[object stdClass]', $event->metadata['object']);

        $nested = $event->metadata['nested'];
        self::assertIsArray($nested);
        self::assertSame(SensitiveDataMasker::REDACTED, $nested['api_key']);
        self::assertSame(SensitiveDataMasker::REDACTED, $nested['Token']);
        self::assertSame('ok', $nested['safe']);
        $list = $nested['list'];
        self::assertIsArray($list);
        $first = $list[0];
        self::assertIsArray($first);
        self::assertSame(SensitiveDataMasker::REDACTED, $first['secret']);
        self::assertSame(3, $first['attempts']);

        $withMore = $event->withMetadata(['extra' => 'value', 'password' => 'Again123']);
        self::assertSame('value', $withMore->metadata['extra']);
        self::assertSame(SensitiveDataMasker::REDACTED, $withMore->metadata['password']);
        self::assertNotSame($event, $withMore);
        self::assertSame(SensitiveDataMasker::REDACTED, $event->metadata['password']);

        $array = $event->toArray();
        self::assertSame('auth.login.failed', $array['action']);
        self::assertSame('failure', $array['outcome']);
        self::assertSame('127.0.0.1', $array['ip']);
        self::assertSame('req-1', $array['request_id']);

        $invalidCases = [
            static fn () => new AuditEvent(100, null, '', 'action'),
            static fn () => new AuditEvent(100, null, 'user', ''),
            static fn () => new AuditEvent(100, null, 'user', 'action', outcome: ''),
            static fn () => new AuditEvent(-1, null, 'user', 'action'),
            static fn () => new AuditEvent(100, "a\0b", 'user', 'action'),
            static fn () => new AuditEvent(100, null, 'user', 'action', resource: "r\0"),
            static fn () => new AuditEvent(100, "a\nb", 'user', 'action'),
            static fn () => new AuditEvent(100, null, 'user', 'action', resource: "r\r\ninjected"),
            static fn () => new AuditEvent(100, null, 'user', 'action', ip: "1.2.3.4\n"),
            static fn () => new AuditEvent(100, null, 'user', 'action', requestId: "req\t1"),
            static fn () => new AuditEvent(100, null, 'user', 'action', metadata: ["bad\nkey" => 'x']),
            static fn () => new AuditEvent(100, null, 'user', 'action', resource: str_repeat('r', 1025)),
        ];

        foreach ($invalidCases as $case) {
            try {
                $case();
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function masksSecretsInUrlsAndTextAndEscapesControlCharacters(): void
    {
        $event = new AuditEvent(
            timestamp: 100,
            actorId: 'u-1',
            actorType: 'user',
            action: 'test.event',
            metadata: [
                'reset_link' => 'https://example.com/reset?token=secret-reset-token&lang=en',
                'signed_url' => 'https://example.com/file?X-Amz-Signature=abc123&expires=10',
                'message' => "Authorization: Bearer abc.def.ghi\nline2 eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.sig",
                'control' => "a\r\nb\tc",
                'long' => str_repeat('x', 5000),
            ],
        );

        $resetLink = $event->metadata['reset_link'] ?? null;
        self::assertIsString($resetLink);
        self::assertStringNotContainsString('secret-reset-token', $resetLink);
        self::assertStringContainsString('token=' . SensitiveDataMasker::REDACTED, $resetLink);
        self::assertStringContainsString('lang=en', $resetLink);

        $signedUrl = $event->metadata['signed_url'] ?? null;
        self::assertIsString($signedUrl);
        self::assertStringNotContainsString('abc123', $signedUrl);
        self::assertStringContainsString('Signatur' . 'e=' . SensitiveDataMasker::REDACTED, $signedUrl);

        $message = $event->metadata['message'] ?? null;
        self::assertIsString($message);
        self::assertStringNotContainsString('abc.def.ghi', $message);
        self::assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $message);
        self::assertStringNotContainsString("\n", $message);
        self::assertStringContainsString('\\x0A', $message);

        $control = $event->metadata['control'] ?? null;
        self::assertIsString($control);
        self::assertStringNotContainsString("\r", $control);
        self::assertStringNotContainsString("\n", $control);
        self::assertStringNotContainsString("\t", $control);

        $long = $event->metadata['long'] ?? null;
        self::assertIsString($long);
        self::assertLessThanOrEqual(4096 + 20, strlen($long));
        self::assertStringContainsString('truncated', $long);
    }

    #[Test]
    public function auditTrailUsesTrustedProxyResolverAndSanitizesRequestId(): void
    {
        $log = new InMemoryAuditLog();
        $resolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']));
        $trail = new AuditTrail($log, static fn (): int => 100, $resolver);

        $request = (new ServerRequest(
            'GET',
            'https://example.com/',
            ['X-Forwarded-For' => '203.0.113.7'],
            null,
            '1.1',
            ['REMOTE_ADDR' => '10.0.0.2'],
        ))->withAttribute('requestId', "bad\r\ninjected");
        $event = $trail->record('auth.login.success', actorId: 'u-1', request: $request);
        self::assertSame('203.0.113.7', $event->ip);
        self::assertNull($event->requestId);
        self::assertTrue($trail->hasLog());

        $spoofed = new ServerRequest(
            'GET',
            'https://example.com/',
            [
                'Forwarded' => 'for=198.51.100.1',
                'X-Forwarded-For' => '203.0.113.7',
                'X-Request-Id' => str_repeat('a', 200),
            ],
            null,
            '1.1',
            ['REMOTE_ADDR' => '10.0.0.2'],
        );
        $event2 = $trail->record('auth.login.success', actorId: 'u-1', request: $spoofed);
        self::assertSame('10.0.0.2', $event2->ip);
        self::assertSame(128, strlen($event2->requestId ?? ''));

        $rawTrail = new AuditTrail(new NullAuditLog(), static fn (): int => 100);
        $raw = new ServerRequest(
            'GET',
            'https://example.com/',
            ['X-Request-Id' => 'req-1'],
            null,
            '1.1',
            ['REMOTE_ADDR' => '203.0.113.5'],
        );
        $event3 = $rawTrail->record('test', request: $raw, metadata: ['newline' => "value\n"]);
        self::assertSame('203.0.113.5', $event3->ip);
        self::assertSame('req-1', $event3->requestId);
        self::assertSame('value\\x0A', $event3->metadata['newline'] ?? null);
        self::assertFalse($rawTrail->hasLog());
    }

    #[Test]
    public function inMemoryAuditLogQueriesAndStreamsEvents(): void
    {
        $log = new InMemoryAuditLog();
        $events = [
            new AuditEvent(100, 'u-1', 'user', 'auth.login.success', 'user:u-1', outcome: AuditOutcome::SUCCESS),
            new AuditEvent(200, 'u-2', 'user', 'auth.login.failed', 'user:u-2', outcome: AuditOutcome::FAILURE),
            new AuditEvent(300, 'u-1', 'user', 'auth.logout', 'user:u-1', outcome: AuditOutcome::SUCCESS),
        ];

        foreach ($events as $event) {
            $log->record($event);
        }

        self::assertSame(3, $log->count());
        self::assertSame($events, $log->all());
        self::assertSame([$events[0], $events[2]], $log->find(new AuditQuery(actorId: 'u-1')));
        self::assertSame([$events[1]], $log->find(new AuditQuery(outcome: AuditOutcome::FAILURE)));
        self::assertSame([$events[2]], $log->find(new AuditQuery(action: 'auth.logout')));
        self::assertSame([$events[1]], $log->find(new AuditQuery(resource: 'user:u-2')));
        self::assertSame([$events[1], $events[2]], $log->find(new AuditQuery(since: 200)));
        self::assertSame([$events[0], $events[1]], $log->find(new AuditQuery(until: 200)));
        self::assertSame([$events[1]], $log->find(new AuditQuery(limit: 1, offset: 1)));
        self::assertSame($events, iterator_to_array($log->stream(), false));

        $log->clear();
        self::assertSame(0, $log->count());
        self::assertSame([], $log->find());

        foreach ([
            static fn () => new AuditQuery(since: -1),
            static fn () => new AuditQuery(until: -1),
            static fn () => new AuditQuery(since: 10, until: 5),
            static fn () => new AuditQuery(limit: -1),
            static fn () => new AuditQuery(offset: -1),
        ] as $case) {
            try {
                $case();
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function psrAuditLoggerForwardsMaskedEventWithSeverity(): void
    {
        $logger = new CapturingLogger();
        $audit = new PsrAuditLogger($logger);
        $success = new AuditEvent(100, 'u-1', 'user', 'auth.login.success', 'user:u-1');
        $failed = new AuditEvent(
            101,
            null,
            'anonymous',
            'auth.login.failed',
            outcome: AuditOutcome::FAILURE,
            metadata: ['password' => 'Hidden123'],
        );

        $audit->record($success);
        $audit->record($failed);

        self::assertCount(2, $logger->records);
        self::assertSame(LogLevel::INFO, $logger->records[0]['level']);
        self::assertSame(LogLevel::WARNING, $logger->records[1]['level']);
        self::assertSame('auth.audit {action} {outcome}', $logger->records[0]['message']);
        self::assertSame('auth.login.failed', $logger->records[1]['context']['action']);
        self::assertSame('failure', $logger->records[1]['context']['outcome']);
        $encoded = json_encode($logger->records, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('Hidden123', $encoded);
        self::assertStringContainsString(SensitiveDataMasker::REDACTED, $encoded);

        $custom = new PsrAuditLogger($logger, LogLevel::DEBUG, LogLevel::ERROR);
        $custom->record($failed);
        self::assertSame(LogLevel::ERROR, $logger->records[2]['level']);

        foreach ([
            static fn () => new PsrAuditLogger($logger, 'invalid'),
            static fn () => new PsrAuditLogger($logger, LogLevel::INFO, 'invalid'),
        ] as $case) {
            try {
                $case();
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function callableSinkAndNullAuditLogWork(): void
    {
        $recorded = [];
        $callable = new CallableAuditLog(static function (AuditEvent $event) use (&$recorded): void {
            $recorded[] = $event;
        });
        $event = new AuditEvent(100, null, 'system', 'test.event');
        $callable->record($event);
        self::assertSame([$event], $recorded);

        $null = new NullAuditLog();
        $null->record($event);
        self::assertSame([], $null->find());
        self::assertSame([], $null->stream(new AuditQuery(action: 'test.event')));
    }

    #[Test]
    public function authManagerRecordsLoginLogoutSessionInvalidationAndRememberEvents(): void
    {
        $now = 1000;
        $clock = $this->clock($now);
        $log = new InMemoryAuditLog();
        $trail = new AuditTrail($log, $clock);
        $hasher = $this->fastHasher();
        $provider = new InMemoryUserProvider();
        $provider->add(
            new GenericUser('u-1', $hasher->hash('Secret123'), ['editor'], ['posts.update']),
            ['email' => 'alice@example.com'],
        );
        $sessionGuard = new SessionGuard($provider);
        $rememberStore = new InMemoryRememberTokenStore();
        $rememberMe = new RememberMeManager(
            $rememberStore,
            $provider,
            new RememberMeOptions(secure: false, lifetime: 3600),
            $clock,
        );
        $manager = new AuthManager(
            $sessionGuard,
            new PasswordAuthenticator($provider, $hasher),
            null,
            $rememberMe,
            new Gate(),
            null,
            null,
            null,
            $trail,
        );
        self::assertSame($trail, $manager->auditTrail());

        $session = new Session('sess');
        $jar = new CookieJar();
        $request = (new ServerRequest('POST', 'https://example.com/login', serverParams: ['REMOTE_ADDR' => '203.0.113.5']))
            ->withAttribute(Session::class, $session)
            ->withAttribute(CookieJar::class, $jar)
            ->withHeader('X-Request-Id', 'req-42');

        self::assertNull($manager->attempt($request, ['email' => 'alice@example.com', 'password' => 'Wrong123']));
        $failed = $log->all()[0];
        self::assertSame(AuditAction::AUTH_LOGIN_FAILED, $failed->action);
        self::assertSame(AuditOutcome::FAILURE, $failed->outcome);
        self::assertSame('anonymous', $failed->actorType);
        self::assertNull($failed->actorId);
        self::assertSame('203.0.113.5', $failed->ip);
        self::assertSame('req-42', $failed->requestId);
        self::assertSame(1000, $failed->timestamp);

        $user = $manager->attempt($request, ['email' => 'alice@example.com', 'password' => 'Secret123'], true);
        self::assertNotNull($user);
        $success = $log->all()[1];
        self::assertSame(AuditAction::AUTH_LOGIN_SUCCESS, $success->action);
        self::assertSame('u-1', $success->actorId);
        self::assertSame('user', $success->actorType);
        self::assertSame('user:u-1', $success->resource);
        self::assertSame('password', $success->metadata['method'] ?? null);
        self::assertSame(true, $success->metadata['remember'] ?? null);

        $manager->logout($request);
        $actions = array_map(static fn (AuditEvent $event): string => $event->action, $log->all());
        self::assertSame([
            AuditAction::AUTH_LOGIN_FAILED,
            AuditAction::AUTH_LOGIN_SUCCESS,
            AuditAction::AUTH_LOGOUT,
            AuditAction::SESSION_INVALIDATED,
        ], $actions);
        $logout = $log->all()[2];
        self::assertSame('u-1', $logout->actorId);
        self::assertSame('logout', $log->all()[3]->metadata['reason'] ?? null);

        $encoded = json_encode(array_map(static fn (AuditEvent $event): array => $event->toArray(), $log->all()), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('Secret123', $encoded);
        self::assertStringNotContainsString('Wrong123', $encoded);
        self::assertStringNotContainsString('password_hash', $encoded);

        $rememberCookie = $rememberMe->login(new ServerRequest('GET', 'https://example.com/'), $user);
        $rememberRequest = (new ServerRequest('GET', 'https://example.com/'))
            ->withCookieParams(['renesans_remember' => $rememberCookie->value])
            ->withAttribute(CookieJar::class, new CookieJar());
        $rememberContext = $manager->authenticate($rememberRequest);
        self::assertTrue($rememberContext->viaRemember());
        self::assertSame('session', $rememberContext->guard());
        $rememberEvent = $log->all()[count($log->all()) - 1];
        self::assertSame(AuditAction::AUTH_LOGIN_SUCCESS, $rememberEvent->action);
        self::assertSame('remember', $rememberEvent->metadata['method'] ?? null);
        self::assertSame('u-1', $rememberEvent->actorId);
    }

    #[Test]
    public function apiTokenLifecycleIsAuditedWithoutSecrets(): void
    {
        $now = 1000;
        $clock = $this->clock($now);
        $log = new InMemoryAuditLog();
        $audit = new AuditTrail($log, $clock);
        $manager = new ApiTokenManager(new InMemoryApiTokenStore(), new ApiTokenOptions(), $clock, $audit);

        $issued = $manager->issue('u-1', 'CLI', ['posts.read'], 2000, ['env' => 'ci']);
        $plain = $issued->plainToken;
        $tokenId = $issued->token->id;

        self::assertSame(1, $log->count());
        $created = $log->all()[0];
        self::assertSame(AuditAction::API_TOKEN_ISSUED, $created->action);
        self::assertSame('u-1', $created->actorId);
        self::assertSame('api_token:' . $tokenId, $created->resource);
        self::assertSame('CLI', $created->metadata['name'] ?? null);
        self::assertSame(['posts.read'], $created->metadata['permissions'] ?? null);
        self::assertArrayNotHasKey('plainToken', $created->metadata);
        self::assertArrayNotHasKey('tokenHash', $created->metadata);
        self::assertStringNotContainsString($plain, json_encode($created->toArray(), JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($issued->token->tokenHash, json_encode($created->toArray(), JSON_THROW_ON_ERROR));

        self::assertNotNull($manager->revoke($tokenId));
        self::assertNull($manager->revoke('missing-selector'));
        self::assertSame(0, $manager->revokeAllForUser('u-1'));
        $second = $manager->issue('u-1', 'Second');
        $rotated = $manager->rotate($second->token);

        $events = $log->all();
        self::assertSame(AuditAction::API_TOKEN_ISSUED, $events[0]->action);
        self::assertSame(AuditAction::API_TOKEN_REVOKED, $events[1]->action);
        self::assertSame(AuditOutcome::SUCCESS, $events[1]->outcome);
        self::assertSame(AuditAction::API_TOKEN_REVOKED, $events[2]->action);
        self::assertSame(AuditOutcome::FAILURE, $events[2]->outcome);
        self::assertSame(AuditAction::API_TOKEN_REVOKED_ALL, $events[3]->action);
        self::assertSame(AuditAction::API_TOKEN_ISSUED, $events[4]->action);
        self::assertSame(AuditAction::API_TOKEN_ISSUED, $events[5]->action);
        self::assertSame(AuditAction::API_TOKEN_ROTATED, $events[6]->action);
        self::assertSame($rotated->token->id, $events[6]->metadata['new_token_id'] ?? null);
        self::assertSame($second->token->id, $events[6]->metadata['old_token_id'] ?? null);
        self::assertSame($tokenId, $events[0]->metadata['token_id'] ?? null);
        $secondId = $second->token->id;
        self::assertSame($secondId, $events[4]->metadata['token_id'] ?? null);

        foreach ([$issued, $second, $rotated] as $token) {
            $encoded = json_encode(array_map(static fn (AuditEvent $event): array => $event->toArray(), $events), JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString($token->plainToken, $encoded);
            self::assertStringNotContainsString($token->token->tokenHash, $encoded);
        }
    }

    #[Test]
    public function apiTokenAuthenticationRecordsSuccessAndFailureWithoutSecrets(): void
    {
        $now = 1000;
        $clock = $this->clock($now);
        $log = new InMemoryAuditLog();
        $trail = new AuditTrail($log, $clock);
        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('u-1', null, ['admin'], ['*']), ['email' => 'alice@example.com']);
        $tokenManager = new ApiTokenManager(new InMemoryApiTokenStore(), new ApiTokenOptions(defaultTtl: 3600), $clock);
        $apiGuard = new ApiTokenGuard($tokenManager, $provider);
        $manager = new AuthManager(
            new SessionGuard($provider),
            new PasswordAuthenticator($provider, $this->fastHasher()),
            null,
            null,
            new Gate(),
            $apiGuard,
            null,
            null,
            $trail,
        );
        $issued = $tokenManager->issue('u-1', 'CLI', ['posts.read']);
        $log->clear();

        $successRequest = new ServerRequest(
            'GET',
            'https://example.com/',
            ['Authorization' => 'Bearer ' . $issued->plainToken],
            null,
            '1.1',
            ['REMOTE_ADDR' => '203.0.113.5'],
        );
        $context = $manager->authenticate($successRequest);
        self::assertTrue($context->isApiToken());
        self::assertSame('api_token', $log->all()[0]->metadata['method'] ?? null);
        self::assertSame($issued->token->id, $log->all()[0]->metadata['token_id'] ?? null);
        self::assertSame('u-1', $log->all()[0]->actorId);

        $invalidRequest = new ServerRequest(
            'GET',
            'https://example.com/',
            ['Authorization' => 'Bearer rnsp_invalid'],
            null,
            '1.1',
            ['REMOTE_ADDR' => '203.0.113.5'],
        );
        self::assertFalse($manager->authenticate($invalidRequest)->isAuthenticated());
        $failed = $log->all()[1];
        self::assertSame(AuditAction::AUTH_LOGIN_FAILED, $failed->action);
        self::assertSame('api_token', $failed->metadata['method'] ?? null);
        $encoded = json_encode(array_map(static fn (AuditEvent $event): array => $event->toArray(), $log->all()), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($issued->plainToken, $encoded);
    }

    #[Test]
    public function passwordResetAndRehashAreAuditedWithoutSecrets(): void
    {
        $now = 1000;
        $clock = $this->clock($now);
        $log = new InMemoryAuditLog();
        $audit = new AuditTrail($log, $clock);
        $hasher = $this->fastHasher();
        $provider = new InMemoryUserProvider();
        $provider->add(
            new GenericUser('u-1', $hasher->hash('OldPass123'), ['user']),
            ['email' => 'alice@example.com'],
        );
        $reset = new PasswordResetManager(
            new InMemoryPasswordResetStore(),
            $provider,
            $hasher,
            new PasswordPolicy(minLength: 8),
            new PasswordResetOptions(ttl: 600),
            $clock,
            $audit,
        );

        $requested = $reset->request('u-1');
        self::assertSame(AuditAction::PASSWORD_RESET_REQUESTED, $log->all()[0]->action);
        self::assertSame('u-1', $log->all()[0]->actorId);

        self::assertNull($reset->resetPassword('invalid-token', 'ValidPass123'));
        self::assertSame(AuditAction::PASSWORD_RESET_FAILED, $log->all()[1]->action);
        self::assertSame('invalid_token', $log->all()[1]->metadata['reason'] ?? null);

        try {
            $reset->resetPassword($requested->plainToken, 'weak');
            self::fail('Expected PasswordPolicyException.');
        } catch (PasswordPolicyException) {
            self::addToAssertionCount(1);
        }

        self::assertSame(AuditAction::PASSWORD_RESET_FAILED, $log->all()[2]->action);
        self::assertSame('policy_violation', $log->all()[2]->metadata['reason'] ?? null);

        $updated = $reset->resetPassword($requested->plainToken, 'ValidPass123');
        self::assertNotNull($updated);
        self::assertSame(AuditAction::PASSWORD_RESET_COMPLETED, $log->all()[3]->action);
        self::assertSame('u-1', $log->all()[3]->actorId);

        $encoded = json_encode(array_map(static fn (AuditEvent $event): array => $event->toArray(), $log->all()), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($requested->plainToken, $encoded);
        self::assertStringNotContainsString('ValidPass123', $encoded);
        self::assertStringNotContainsString('OldPass123', $encoded);
        self::assertStringNotContainsString('weak', $encoded);

        $oldHasher = new PasswordHasher(new PasswordHasherOptions(
            algorithm: \Renesans\Password\PasswordAlgorithm::Bcrypt,
            bcryptCost: 4,
        ));
        $provider2 = new InMemoryUserProvider();
        $provider2->add(new GenericUser('u-2', $oldHasher->hash('OldPass123')), ['email' => 'bob@example.com']);
        $rehashLog = new InMemoryAuditLog();
        $authenticator = new PasswordAuthenticator($provider2, $hasher, new AuditTrail($rehashLog, $clock));
        self::assertNotNull($authenticator->validate(['email' => 'bob@example.com', 'password' => 'OldPass123']));
        self::assertSame(AuditAction::PASSWORD_CHANGED, $rehashLog->all()[0]->action);
        self::assertSame('rehash', $rehashLog->all()[0]->metadata['reason'] ?? null);
        self::assertStringNotContainsString('OldPass123', json_encode($rehashLog->all()[0]->toArray(), JSON_THROW_ON_ERROR));
    }
}

final class CapturingLogger extends AbstractLogger
{
    /**
     * @var list<array{level: mixed, message: string, context: array<array-key, mixed>}>
     */
    public array $records = [];

    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [
            'level' => $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}
