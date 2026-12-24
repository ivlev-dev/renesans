<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\AuthStorage\OAuth2\Client\DatabaseAuthorizationStateStore;
use Renesans\AuthStorage\OAuth2\Client\DatabaseTokenStore;
use Renesans\AuthStorage\TableNames;
use Renesans\OAuth2\Client\AuthorizationState;
use Renesans\OAuth2\Client\Exception\OAuth2ClientException;
use Renesans\OAuth2\Client\OAuth2Client;
use Renesans\OAuth2\Client\OAuth2ClientOptions;
use Renesans\OAuth2\Client\OAuth2Token;

use function Renesans\Coroutine\all;
use function Renesans\Coroutine\async;

abstract class AbstractOAuth2ClientStoreTestCase extends AbstractDatabaseTestCase
{
    #[Test]
    public function authorizationStateStorePersistsConsumesExpiresAndCollects(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseAuthorizationStateStore($this->connection, $this->tablePrefix, $clock, 3600);
            $state = new AuthorizationState(
                'state-1',
                'verifier-1',
                'https://app.example.com/callback',
                ['openid', 'profile'],
                'nonce-1',
                1000,
                5000,
            );
            $store->save($state);
            $consumed = $store->consume('state-1', 1000);
            self::assertNotNull($consumed);
            self::assertSame('state-1', $consumed->state);
            self::assertSame('verifier-1', $consumed->codeVerifier);
            self::assertSame('https://app.example.com/callback', $consumed->redirectUri);
            self::assertSame(['openid', 'profile'], $consumed->scopes);
            self::assertSame('nonce-1', $consumed->nonce);
            self::assertSame(1000, $consumed->createdAt);
            self::assertSame(5000, $consumed->expiresAt);
            self::assertNull($store->consume('state-1', 1000));
            self::assertNull($store->consume('missing', 1000));

            $store->save(new AuthorizationState('state-ttl', null, null, [], null, 1000, 9000));
            self::assertNotNull($store->consume('state-ttl', 4599));
            $store->save(new AuthorizationState('state-ttl', null, null, [], null, 1000, 9000));
            self::assertNull($store->consume('state-ttl', 4600));
            $store->save(new AuthorizationState('state-ttl', null, null, [], null, 1000, 9000));
            self::assertSame(1, $store->cleanup(4600));

            $store->save(new AuthorizationState('state-expired', null, null, [], null, 1000, 1020));
            self::assertNull($store->consume('state-expired', 1020));

            $store->save(new AuthorizationState('state-fresh', null, null, [], null, 1000, 2000));
            $store->save(new AuthorizationState('state-old', null, null, [], null, 1000, 1100));
            $store->save(new AuthorizationState('state-expired-right-now', null, null, [], null, 1000, 1000));
            $store->save(new AuthorizationState('state-corrupt', null, null, [], null, 1000, 2000));
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::OAUTH2_CLIENT_STATES)
                . ' SET payload = ? WHERE state_hash = ?',
                ['not-json', hash('sha256', 'state-corrupt')],
            );
            self::assertSame(2, $store->cleanup(1500));
            self::assertSame(1, $store->count(1500));

            $store->save(new AuthorizationState('state-corrupt', null, null, [], null, 1000, 2000));
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::OAUTH2_CLIENT_STATES)
                . ' SET payload = ? WHERE state_hash = ?',
                ['{"state":"","scopes":"bad"}', hash('sha256', 'state-corrupt')],
            );
            self::assertNull($store->consume('state-corrupt', 1000));
            self::assertSame(1, $store->count(1000));
        });
    }

    #[Test]
    public function authorizationStateStoreIsolatesPrefixesAndWrapsErrors(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $store = new DatabaseAuthorizationStateStore($this->connection, $this->tablePrefix, $clock);
            $otherSchema = $this->createExtraSchema();
            $other = new DatabaseAuthorizationStateStore($this->connection, $otherSchema->tablePrefix(), $clock);
            $store->save(new AuthorizationState('shared', 'primary-verifier', null, [], null, 1000, 2000));
            $other->save(new AuthorizationState('shared', 'other-verifier', null, [], null, 1000, 2000));
            self::assertSame('primary-verifier', $store->consume('shared', 1000)?->codeVerifier);
            self::assertSame('other-verifier', $other->consume('shared', 1000)?->codeVerifier);

            try {
                new DatabaseAuthorizationStateStore($this->connection, $this->tablePrefix, $clock, 0);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            $this->expectException(OAuth2ClientException::class);
            (new DatabaseAuthorizationStateStore($this->connection, 'missing_tables_', $clock))->consume('state');
        });
    }

    #[Test]
    public function authorizationStateConsumeIsAtomicUnderConcurrency(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $store = new DatabaseAuthorizationStateStore($this->connection, $this->tablePrefix, $clock);
            $secondConnection = $this->connectAnother(static::DRIVER);
            $secondStore = new DatabaseAuthorizationStateStore($secondConnection, $this->tablePrefix, $clock);
            $store->save(new AuthorizationState('concurrent-state', 'verifier', null, [], null, 1000, 2000));
            $results = all([
                async(static fn () => $store->consume('concurrent-state', 1000)),
                async(static fn () => $secondStore->consume('concurrent-state', 1000)),
            ])->await();
            $consumed = array_values(array_filter($results, static fn ($value): bool => $value !== null));
            self::assertCount(1, $consumed);
            self::assertSame('concurrent-state', $consumed[0]->state);
        });
    }

    #[Test]
    public function authorizationStateStoreIntegratesWithOAuth2Client(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $store = new DatabaseAuthorizationStateStore($this->connection, $this->tablePrefix, $clock);
            $options = new OAuth2ClientOptions(
                clientId: 'client-id',
                clientSecret: 'client-secret',
                redirectUri: 'https://app.example.com/callback',
                authorizationEndpoint: 'https://idp.example.com/authorize',
                tokenEndpoint: 'https://idp.example.com/token',
                scopes: ['openid', 'profile'],
                clock: $clock,
            );
            $http = new class () implements ClientInterface {
                public function sendRequest(RequestInterface $request): ResponseInterface
                {
                    throw new \LogicException('No HTTP request expected');
                }
            };
            $client = new OAuth2Client($options, $http, $store);
            $request = $client->createAuthorizationUrl(state: 'flow-state');
            self::assertSame('flow-state', $request->state);
            $stored = $store->consume('flow-state', 1000);
            self::assertNotNull($stored);
            self::assertSame($request->codeVerifier, $stored->codeVerifier);
            self::assertSame(['openid', 'profile'], $stored->scopes);
            self::assertNull($store->consume('flow-state', 1000));
        });
    }

    #[Test]
    public function tokenStorePersistsOverwritesAndKeepsRefreshTokens(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseTokenStore($this->connection, $this->tablePrefix, $clock, allowPlaintext: true);
            self::assertNull($store->get());
            self::assertFalse($store->has());

            $withRefresh = new OAuth2Token(
                'access-1',
                'Bearer',
                'refresh-1',
                1100,
                ['openid', 'profile'],
                ['expires_in' => 100, 'custom' => ['nested' => true]],
            );
            $store->save($withRefresh);
            self::assertTrue($store->has());
            $loaded = $store->get();
            self::assertNotNull($loaded);
            self::assertSame('access-1', $loaded->accessToken);
            self::assertSame('Bearer', $loaded->tokenType);
            self::assertSame('refresh-1', $loaded->refreshToken);
            self::assertSame(1100, $loaded->expiresAt);
            self::assertSame(['openid', 'profile'], $loaded->scopes);
            self::assertSame(['expires_in' => 100, 'custom' => ['nested' => true]], $loaded->rawResponse);

            $now = 5000;
            $stillThere = $store->get();
            self::assertNotNull($stillThere);
            self::assertSame('refresh-1', $stillThere->refreshToken);
            self::assertTrue($stillThere->isExpired(5000));

            $now = 1000;
            $store->save(new OAuth2Token('access-only', expiresAt: 1050), 'access-only');
            self::assertTrue($store->has('access-only'));
            $now = 1049;
            self::assertSame('access-only', $store->get('access-only')?->accessToken);
            $now = 1050;
            self::assertNull($store->get('access-only'));
            self::assertFalse($store->has('access-only'));

            $store->save(new OAuth2Token('expired-save', expiresAt: 1050), 'expired-save');
            self::assertFalse($store->has('expired-save'));

            $store->save(new OAuth2Token('new-access', expiresAt: 2000), 'access-only');
            self::assertSame('new-access', $store->get('access-only')?->accessToken);
            $store->clear('access-only');
            self::assertNull($store->get('access-only'));
            $store->clear('access-only');
            self::assertNull($store->get(''));

            try {
                $store->save(new OAuth2Token('x'), '');
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            try {
                $store->save(new OAuth2Token('x'), '   ');
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    #[Test]
    public function tokenStoreHandlesCorruptionCleanupAndPrefixIsolation(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseTokenStore($this->connection, $this->tablePrefix, $clock, allowPlaintext: true);
            $store->save(new OAuth2Token('keep', expiresAt: 3000), 'keep');
            $store->save(new OAuth2Token('expired', expiresAt: 1200), 'expired');
            $store->save(new OAuth2Token('corrupt', expiresAt: 3000), 'corrupt');
            $store->save(new OAuth2Token('refresh', refreshToken: 'r', expiresAt: 1000), 'refresh');
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::OAUTH2_CLIENT_TOKENS)
                . ' SET payload = ? WHERE token_key = ?',
                ['broken-json', 'corrupt'],
            );
            self::assertNull($store->get('corrupt'));
            $store->save(new OAuth2Token('corrupt', expiresAt: 3000), 'corrupt');
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::OAUTH2_CLIENT_TOKENS)
                . ' SET payload = ? WHERE token_key = ?',
                ['{"access_token":""}', 'corrupt'],
            );
            $now = 1500;
            self::assertSame(2, $store->cleanup(1500));
            self::assertSame(2, $store->count());
            $refreshed = $store->get('refresh');
            self::assertNotNull($refreshed);
            self::assertSame('refresh', $refreshed->accessToken);

            $otherSchema = $this->createExtraSchema();
            $other = new DatabaseTokenStore($this->connection, $otherSchema->tablePrefix(), $clock, allowPlaintext: true);
            $other->save(new OAuth2Token('other-token'), 'keep');
            $kept = $store->get('keep');
            self::assertNotNull($kept);
            self::assertSame('keep', $kept->accessToken);
            $otherToken = $other->get('keep');
            self::assertNotNull($otherToken);
            self::assertSame('other-token', $otherToken->accessToken);

            $this->expectException(OAuth2ClientException::class);
            (new DatabaseTokenStore($this->connection, 'missing_tables_', $clock, allowPlaintext: true))->get();
        });
    }
}
