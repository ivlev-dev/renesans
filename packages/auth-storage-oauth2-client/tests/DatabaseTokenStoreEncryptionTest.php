<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\OAuth2\Client\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\AuthStorage\OAuth2\Client\DatabaseTokenStore;
use Renesans\AuthStorage\TableNames;
use Renesans\AuthStorage\Tests\AbstractDatabaseTestCase;
use Renesans\Encryption\Encrypter;
use Renesans\OAuth2\Client\Exception\OAuth2ClientException;
use Renesans\OAuth2\Client\OAuth2Token;

final class DatabaseTokenStoreEncryptionTest extends AbstractDatabaseTestCase
{
    protected const string DRIVER = 'sqlite';

    private const string SECRET = 'renesans-oauth2-client-test-secret-0123456789abcdef';

    private function encrypter(string $secret = self::SECRET): Encrypter
    {
        return Encrypter::fromSecret($secret, 'test-key');
    }

    #[Test]
    public function encryptsTokensAndRawResponseAtRestAndReadsLegacyPlaintext(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $legacy = new DatabaseTokenStore($this->connection, $this->tablePrefix, $clock, allowPlaintext: true);
            $legacy->save(new OAuth2Token(
                'legacy-access',
                'Bearer',
                'legacy-refresh',
                null,
                ['openid'],
                ['legacy' => 'legacy-raw-response'],
            ), 'legacy');
            $encrypter = $this->encrypter();
            $store = new DatabaseTokenStore(
                $this->connection,
                $this->tablePrefix,
                $clock,
                static fn (string $plaintext, string $aad): string => $encrypter->encrypt($plaintext, $aad),
                static fn (string $ciphertext, string $aad): string => $encrypter->decrypt($ciphertext, $aad),
            );
            $loadedLegacy = $store->get('legacy');
            self::assertNotNull($loadedLegacy);
            self::assertSame('legacy-access', $loadedLegacy->accessToken);
            self::assertSame('legacy-refresh', $loadedLegacy->refreshToken);
            self::assertSame(['legacy' => 'legacy-raw-response'], $loadedLegacy->rawResponse);

            $token = new OAuth2Token(
                'secret-access-token',
                'Bearer',
                'secret-refresh-token',
                $now + 3600,
                ['openid', 'profile'],
                ['access_token' => 'secret-access-token', 'nested' => ['value' => 'secret-raw-value']],
            );
            $store->save($token, 'encrypted');

            $row = $this->connection->query(
                'SELECT payload FROM ' . $this->quotedTable(TableNames::OAUTH2_CLIENT_TOKENS)
                . ' WHERE token_key = ?',
                ['encrypted'],
            )->first();
            self::assertNotNull($row);
            $payload = $row['payload'] ?? null;
            self::assertIsString($payload);
            self::assertStringNotContainsString('secret-access-token', $payload);
            self::assertStringNotContainsString('secret-refresh-token', $payload);
            self::assertStringNotContainsString('secret-raw-value', $payload);
            self::assertStringNotContainsString('openid', $payload);

            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertSame(2, $decoded['version'] ?? null);
            $ciphertext = $decoded['ciphertext'] ?? null;
            self::assertIsString($ciphertext);
            self::assertStringStartsWith('v1:test-key:', $ciphertext);

            $loaded = $store->get('encrypted');
            self::assertNotNull($loaded);
            self::assertSame('secret-access-token', $loaded->accessToken);
            self::assertSame('Bearer', $loaded->tokenType);
            self::assertSame('secret-refresh-token', $loaded->refreshToken);
            self::assertSame($now + 3600, $loaded->expiresAt);
            self::assertSame(['openid', 'profile'], $loaded->scopes);
            self::assertSame(
                ['access_token' => 'secret-access-token', 'nested' => ['value' => 'secret-raw-value']],
                $loaded->rawResponse,
            );
            self::assertTrue($store->has('encrypted'));

            $legacy->save(new OAuth2Token('updated-access', 'Bearer', 'updated-refresh', null), 'legacy');
            $migrated = $store->get('legacy');
            self::assertNotNull($migrated);
            self::assertSame('updated-access', $migrated->accessToken);

            try {
                $legacy->get('encrypted');
                self::fail('Expected missing decryption configuration failure');
            } catch (OAuth2ClientException $error) {
                self::assertStringContainsString('decryption is not configured', $error->getMessage());
            }
        });
    }

    #[Test]
    public function rejectsPartialCallbacksWrongKeyAndBoundTokenKey(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $encrypter = $this->encrypter();
            $encrypt = static fn (string $plaintext, string $aad): string => $encrypter->encrypt($plaintext, $aad);
            $decrypt = static fn (string $ciphertext, string $aad): string => $encrypter->decrypt($ciphertext, $aad);

            try {
                new DatabaseTokenStore($this->connection, $this->tablePrefix, $clock, $encrypt);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            $store = new DatabaseTokenStore($this->connection, $this->tablePrefix, $clock, $encrypt, $decrypt);
            $store->save(new OAuth2Token('access-token', 'Bearer', 'refresh-token'), 'a');
            self::assertSame('access-token', $store->get('a')?->accessToken);

            $wrongEncrypter = $this->encrypter('another-oauth2-client-secret-0123456789abcdef');
            $wrong = new DatabaseTokenStore(
                $this->connection,
                $this->tablePrefix,
                $clock,
                static fn (string $plaintext, string $aad): string => $wrongEncrypter->encrypt($plaintext, $aad),
                static fn (string $ciphertext, string $aad): string => $wrongEncrypter->decrypt($ciphertext, $aad),
            );

            try {
                $wrong->get('a');
                self::fail('Expected wrong key failure');
            } catch (OAuth2ClientException $error) {
                self::assertStringContainsString('decrypt', $error->getMessage());
            }

            $row = $this->connection->query(
                'SELECT payload FROM ' . $this->quotedTable(TableNames::OAUTH2_CLIENT_TOKENS)
                . ' WHERE token_key = ?',
                ['a'],
            )->first();
            self::assertNotNull($row);
            $payload = $row['payload'] ?? null;
            self::assertIsString($payload);
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::OAUTH2_CLIENT_TOKENS)
                . ' SET token_key = ? WHERE token_key = ?',
                ['b', 'a'],
            );

            try {
                $store->get('b');
                self::fail('Expected AAD key binding failure');
            } catch (OAuth2ClientException $error) {
                self::assertStringContainsString('decrypt', $error->getMessage());
            }
            self::assertNotSame('', $payload);
        });
    }

    #[Test]
    public function rejectsMissingCallbacksByDefaultAndAllowsExplicitPlaintextOptIn(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;

            try {
                new DatabaseTokenStore($this->connection, $this->tablePrefix, $clock);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('callbacks', $error->getMessage());
                self::assertStringContainsString('allowPlaintext', $error->getMessage());
            }

            $encrypter = $this->encrypter();
            $encrypt = static fn (string $plaintext, string $aad): string => $encrypter->encrypt($plaintext, $aad);

            try {
                new DatabaseTokenStore($this->connection, $this->tablePrefix, $clock, $encrypt, null, true);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('both encrypt and decrypt', $error->getMessage());
            }

            $plaintextStore = new DatabaseTokenStore(
                $this->connection,
                $this->tablePrefix,
                $clock,
                allowPlaintext: true,
            );
            $plaintextStore->save(new OAuth2Token(
                'plain-access',
                'Bearer',
                'plain-refresh',
                null,
                ['openid'],
                ['raw' => 'plain-raw-value'],
            ), 'plain');

            $row = $this->connection->query(
                'SELECT payload FROM ' . $this->quotedTable(TableNames::OAUTH2_CLIENT_TOKENS)
                . ' WHERE token_key = ?',
                ['plain'],
            )->first();
            self::assertNotNull($row);
            $payload = $row['payload'] ?? null;
            self::assertIsString($payload);
            self::assertStringContainsString('plain-access', $payload);
            self::assertStringContainsString('plain-refresh', $payload);
            self::assertStringContainsString('plain-raw-value', $payload);

            $loaded = $plaintextStore->get('plain');
            self::assertNotNull($loaded);
            self::assertSame('plain-access', $loaded->accessToken);
            self::assertSame('plain-refresh', $loaded->refreshToken);
            self::assertSame(['raw' => 'plain-raw-value'], $loaded->rawResponse);

            $encryptedStore = new DatabaseTokenStore(
                $this->connection,
                $this->tablePrefix,
                $clock,
                $encrypt,
                static fn (string $ciphertext, string $aad): string => $encrypter->decrypt($ciphertext, $aad),
            );
            self::assertSame('plain-access', $encryptedStore->get('plain')?->accessToken);
        });
    }

    #[Test]
    public function hasMatchesGetForCorruptAndUndecryptablePayloads(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $encrypter = $this->encrypter();
            $store = new DatabaseTokenStore(
                $this->connection,
                $this->tablePrefix,
                $clock,
                static fn (string $plaintext, string $aad): string => $encrypter->encrypt($plaintext, $aad),
                static fn (string $ciphertext, string $aad): string => $encrypter->decrypt($ciphertext, $aad),
            );
            $store->save(new OAuth2Token('access', 'Bearer', 'refresh'), 'ok');
            $store->save(new OAuth2Token('corrupt', 'Bearer', 'refresh'), 'corrupt');
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::OAUTH2_CLIENT_TOKENS)
                . ' SET payload = ? WHERE token_key = ?',
                ['{"version":2,"ciphertext":""}', 'corrupt'],
            );

            self::assertTrue($store->has('ok'));
            self::assertFalse($store->has('corrupt'));
            self::assertNull($store->get('corrupt'));
            self::assertFalse($store->has('missing'));

            $store->save(new OAuth2Token('invalid', 'Bearer', null), 'invalid');
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::OAUTH2_CLIENT_TOKENS)
                . ' SET payload = ? WHERE token_key = ?',
                ['not-json', 'invalid'],
            );
            self::assertFalse($store->has('invalid'));
            self::assertNull($store->get('invalid'));
        });
    }

    #[Test]
    public function cleanupKeepsEncryptedAndLegacyTokensAndRemovesCorruptRows(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $legacy = new DatabaseTokenStore($this->connection, $this->tablePrefix, $clock, allowPlaintext: true);
            $legacy->save(new OAuth2Token('legacy-access', 'Bearer', null, 3000), 'legacy');
            $encrypter = $this->encrypter();
            $store = new DatabaseTokenStore(
                $this->connection,
                $this->tablePrefix,
                $clock,
                static fn (string $plaintext, string $aad): string => $encrypter->encrypt($plaintext, $aad),
                static fn (string $ciphertext, string $aad): string => $encrypter->decrypt($ciphertext, $aad),
            );
            $store->save(new OAuth2Token('encrypted-access', 'Bearer', null, 3000), 'encrypted');
            $store->save(new OAuth2Token('corrupt-access', 'Bearer', null, 3000), 'corrupt');
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::OAUTH2_CLIENT_TOKENS)
                . ' SET payload = ? WHERE token_key = ?',
                ['{"version":2,"ciphertext":""}', 'corrupt'],
            );

            self::assertSame(1, $store->cleanup(1000));
            self::assertSame(2, $store->count());
            self::assertSame('legacy-access', $store->get('legacy')?->accessToken);
            self::assertSame('encrypted-access', $store->get('encrypted')?->accessToken);
        });
    }
}
