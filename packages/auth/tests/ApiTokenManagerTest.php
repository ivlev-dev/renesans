<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Auth\ApiTokenException;
use Renesans\Auth\ApiTokenManager;
use Renesans\Auth\ApiTokenOptions;
use Renesans\Auth\InMemoryApiTokenStore;
use Renesans\Auth\Tests\Support\AuthTestSupport;

final class ApiTokenManagerTest extends TestCase
{
    use AuthTestSupport;

    #[Test]
    public function itIssuesFindsAndVerifiesTokensWithHashedStorage(): void
    {
        $now = 1000;
        $store = new InMemoryApiTokenStore();
        $manager = new ApiTokenManager($store, new ApiTokenOptions(prefix: 'rnsp_', defaultTtl: 3600), $this->clock($now));

        $issued = $manager->issue('u-1', 'CI token', ['posts.update'], null, ['env' => 'ci']);

        self::assertStringStartsWith('rnsp_', $issued->plainToken);
        self::assertSame($issued->token, $issued->token());
        self::assertSame($issued->plainToken, $issued->plainToken());
        self::assertSame('u-1', $issued->token->userId);
        self::assertSame('CI token', $issued->token->name);
        self::assertSame(['posts.update'], $issued->token->permissions);
        self::assertSame(1000, $issued->token->createdAt);
        self::assertSame(4600, $issued->token->expiresAt);
        self::assertSame(['env' => 'ci'], $issued->token->metadata);
        self::assertStringStartsWith('rnsp_', $issued->fingerprint());
        self::assertNotSame($issued->plainToken, $issued->token->tokenHash);
        self::assertSame(hash('sha256', $issued->plainToken), $issued->token->tokenHash);

        $plainParts = explode('.', substr($issued->plainToken, strlen('rnsp_')));
        self::assertCount(2, $plainParts);
        self::assertSame($issued->token->id, $plainParts[0]);

        $found = $manager->find($issued->plainToken);
        self::assertNotNull($found);
        self::assertSame($issued->token->id, $found->id);
        self::assertSame($found, $manager->verify($issued->plainToken));
        self::assertNull($manager->find($issued->plainToken, 4600));
        self::assertNull($manager->find('rnsp_invalid'));
        self::assertNull($manager->find('other_' . $issued->plainToken));

        $stored = $store->all();
        self::assertCount(1, $stored);
        self::assertStringNotContainsString($issued->plainToken, json_encode($stored, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function defaultOptionsIssueExpiringTokensAndEmptyPermissionsRestrictAccess(): void
    {
        $now = 1000;
        $store = new InMemoryApiTokenStore();
        $options = new ApiTokenOptions();
        self::assertNotNull($options->defaultTtl);
        self::assertGreaterThan(0, $options->defaultTtl);

        $manager = new ApiTokenManager($store, $options, $this->clock($now));
        $issued = $manager->issue('u-1', 'Default TTL');

        self::assertSame($now + ApiTokenOptions::DEFAULT_TTL, $issued->token->expiresAt);
        self::assertTrue($issued->token->restrictsPermissions());
        self::assertFalse($issued->token->hasPermission('posts.read'));

        $wildcard = $manager->issue('u-1', 'Wildcard', ['*']);
        self::assertFalse($wildcard->token->restrictsPermissions());
        $scoped = $manager->issue('u-1', 'Scoped', ['posts.read']);
        self::assertTrue($scoped->token->restrictsPermissions());

        $unlimited = new ApiTokenManager($store, new ApiTokenOptions(defaultTtl: null), $this->clock($now));
        self::assertNull($unlimited->issue('u-1', 'Unlimited')->token->expiresAt);
    }

    #[Test]
    public function itRejectsTamperedTokensAndExpiryAndRevocation(): void
    {
        $now = 1000;
        $store = new InMemoryApiTokenStore();
        $manager = new ApiTokenManager($store, new ApiTokenOptions(), $this->clock($now));
        $issued = $manager->issue('u-1', 'Token', [], 1060);

        $tampered = $issued->plainToken;
        $last = substr($tampered, -1);
        $tampered = substr($tampered, 0, -1) . ($last === 'A' ? 'B' : 'A');

        self::assertNull($manager->find($tampered));
        self::assertNull($manager->find($issued->plainToken, 1060));

        $this->assertNotNull($manager->find($issued->plainToken));

        $revoked = $manager->revoke($issued->token->id);
        self::assertNotNull($revoked);
        self::assertTrue($revoked->isRevoked());
        self::assertSame($now, $revoked->revokedAt);
        self::assertNull($manager->find($issued->plainToken));
        self::assertNull($manager->revoke('missing'));
    }

    #[Test]
    public function itListsTouchesRevokesAllRotatesAndGarbageCollects(): void
    {
        $now = 1000;
        $store = new InMemoryApiTokenStore();
        $manager = new ApiTokenManager($store, new ApiTokenOptions(defaultTtl: 3600), $this->clock($now));

        $first = $manager->issue('u-1', 'First', ['posts.read']);
        $second = $manager->issue('u-1', 'Second', ['posts.update'], 2000);
        $other = $manager->issue('u-2', 'Other', null, 2100);

        self::assertCount(2, $manager->listForUser('u-1'));

        $now = 1100;
        $manager->touch($first->token->id);
        self::assertSame(1100, $manager->find($first->plainToken)?->lastUsedAt);

        $rotated = $manager->rotate($first->token, name: 'Rotated', permissions: ['posts.delete']);
        self::assertSame('Rotated', $rotated->token->name);
        self::assertSame(['posts.delete'], $rotated->token->permissions);
        self::assertSame('u-1', $rotated->token->userId);
        self::assertNull($manager->find($first->plainToken));
        self::assertNotNull($manager->find($rotated->plainToken));

        self::assertSame(2, $manager->revokeAllForUser('u-1'));
        self::assertNull($manager->find($rotated->plainToken));
        self::assertNull($manager->find($second->plainToken));
        self::assertNotNull($manager->find($other->plainToken));

        self::assertSame(0, $manager->revokeAllForUser('u-1'));

        $now = 2100;
        self::assertSame(2, $store->gc(2100));
        self::assertNull($manager->find($other->plainToken));
    }

    #[Test]
    public function itValidatesInputsAndOptions(): void
    {
        $store = new InMemoryApiTokenStore();
        $manager = new ApiTokenManager($store);

        foreach ([
            static fn () => new ApiTokenOptions(prefix: ''),
            static fn () => new ApiTokenOptions(prefix: 'bad prefix'),
            static fn () => new ApiTokenOptions(defaultTtl: 0),
            static fn () => new ApiTokenOptions(selectorBytes: 4),
            static fn () => new ApiTokenOptions(tokenBytes: 8),
            static fn () => $manager->issue('', 'name'),
            static fn () => $manager->issue('u-1', ''),
            static fn () => $manager->issue('u-1', 'name', ['']),
            static fn () => $manager->issue('u-1', 'name', null, 1),
        ] as $call) {
            try {
                $call();
                self::fail('Expected ApiTokenException or InvalidArgumentException.');
            } catch (ApiTokenException|InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertNull($manager->revoke(''));
        self::assertSame(0, $manager->revokeAllForUser(''));
        self::assertSame([], $manager->listForUser(''));
        self::assertNull($manager->verify(''));
    }
}
