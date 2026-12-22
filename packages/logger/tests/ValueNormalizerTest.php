<?php

declare(strict_types=1);

namespace Renesans\Logger\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Logger\Internal\ValueNormalizer;

final class ValueNormalizerTest extends TestCase
{
    #[Test]
    public function masksSensitiveKeysRecursivelyAndCaseInsensitively(): void
    {
        $value = [
            'user' => 'alice',
            'Password' => 'hunter2',
            'password' => 'hunter2',
            'access_token' => 'access-secret',
            'refreshToken' => 'refresh-secret',
            'Authorization' => 'Bearer secret',
            'Cookie' => 'session=abc',
            'api_key' => 'api-key-value',
            'x-api-key' => 'x-key-value',
            'client_secret' => 'client-secret-value',
            'credentials' => 'cred-value',
            'nested' => [
                'secret' => 'nested-secret',
                'safe' => 'visible',
                'items' => [
                    ['token' => 't1', 'name' => 'item-1'],
                ],
            ],
            'object' => (object) ['password' => 'obj-password', 'label' => 'obj-label'],
            'json' => new class () implements \JsonSerializable {
                /** @return array<string, string> */
                public function jsonSerialize(): array
                {
                    return ['apiKey' => 'json-key', 'ok' => 'json-ok'];
                }
            },
            'monkey' => 'not-secret',
            'key_id' => 'kid-1',
        ];

        $encoded = ValueNormalizer::encode($value);
        $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('alice', $decoded['user']);
        self::assertSame('[REDACTED]', $decoded['Password']);
        self::assertSame('[REDACTED]', $decoded['password']);
        self::assertSame('[REDACTED]', $decoded['access_token']);
        self::assertSame('[REDACTED]', $decoded['refreshToken']);
        self::assertSame('[REDACTED]', $decoded['Authorization']);
        self::assertSame('[REDACTED]', $decoded['Cookie']);
        self::assertSame('[REDACTED]', $decoded['api_key']);
        self::assertSame('[REDACTED]', $decoded['x-api-key']);
        self::assertSame('[REDACTED]', $decoded['client_secret']);
        self::assertSame('[REDACTED]', $decoded['credentials']);
        self::assertSame('[REDACTED]', $decoded['nested']['secret']);
        self::assertSame('visible', $decoded['nested']['safe']);
        self::assertSame('[REDACTED]', $decoded['nested']['items'][0]['token']);
        self::assertSame('item-1', $decoded['nested']['items'][0]['name']);
        self::assertSame('[REDACTED]', $decoded['object']['password']);
        self::assertSame('obj-label', $decoded['object']['label']);
        self::assertSame('[REDACTED]', $decoded['json']['apiKey']);
        self::assertSame('json-ok', $decoded['json']['ok']);
        self::assertSame('not-secret', $decoded['monkey']);
        self::assertSame('kid-1', $decoded['key_id']);
        self::assertStringNotContainsString('hunter2', $encoded);
        self::assertStringNotContainsString('access-secret', $encoded);
        self::assertStringNotContainsString('client-secret-value', $encoded);
    }

    #[Test]
    public function encodeMasksDirectlyEncodableArraysAndScalars(): void
    {
        self::assertSame(
            '{"password":"[REDACTED]","safe":"ok"}',
            ValueNormalizer::encode(['password' => 'plain', 'safe' => 'ok']),
        );
        self::assertSame('"plain"', ValueNormalizer::encode('plain'));
        self::assertTrue(ValueNormalizer::isSensitiveKey('X-Api-Key'));
        self::assertTrue(ValueNormalizer::isSensitiveKey('refresh_token'));
        self::assertTrue(ValueNormalizer::isSensitiveKey('db_pwd'));
        self::assertTrue(ValueNormalizer::isSensitiveKey('basic_auth'));
        self::assertFalse(ValueNormalizer::isSensitiveKey('monkey'));
        self::assertFalse(ValueNormalizer::isSensitiveKey('bypass'));
        self::assertFalse(ValueNormalizer::isSensitiveKey('key_id'));
    }
}
