<?php

declare(strict_types=1);

namespace Renesans\Logger\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Logger\Internal\ValueNormalizer;
use Renesans\Logger\Tests\Fixtures\CountedDagNode;
use Renesans\Logger\Tests\Fixtures\DagNode;
use Renesans\Logger\Tests\Fixtures\JsonValue;
use Renesans\Logger\Tests\Fixtures\RecursiveValue;
use Renesans\Logger\Tests\Fixtures\StringableValue;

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
        self::assertTrue(ValueNormalizer::isSensitiveKey('key'));
    }

    #[Test]
    public function sharedSubgraphIsExpandedOnceInsteadOfOncePerBranch(): void
    {
        $leaf = new DagNode();
        $leaf->name = 'leaf';

        $node = $leaf;

        for ($level = 0; $level < 20; $level++) {
            $parent = new DagNode();
            $parent->first = $node;
            $parent->second = $node;
            $parent->name = 'level-' . $level;
            $node = $parent;
        }

        $startedAt = microtime(true);
        $encoded = ValueNormalizer::encode(['root' => $node]);
        $elapsed = microtime(true) - $startedAt;

        self::assertLessThan(1.0, $elapsed);
        self::assertSame(0, substr_count($encoded, '"[recursion]"'));
        self::assertGreaterThanOrEqual(1, substr_count($encoded, '"leaf"'));

        $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        $cursor = $decoded['root'];

        for ($level = 19; $level >= 0; $level--) {
            self::assertSame('level-' . $level, $cursor['name']);
            self::assertNotSame('[recursion]', $cursor['second']);
            $cursor = $cursor['first'];
        }

        self::assertSame('leaf', $cursor['name']);
    }

    #[Test]
    public function sharedJsonSerializableNodeIsSerializedOnce(): void
    {
        CountedDagNode::$expansions = 0;

        $leaf = new CountedDagNode();
        $leaf->name = 'leaf';

        $node = $leaf;

        for ($level = 0; $level < 12; $level++) {
            $parent = new CountedDagNode();
            $parent->child = $node;
            $parent->name = 'level-' . $level;
            $node = $parent;
        }

        $encoded = ValueNormalizer::encode($node);

        self::assertSame(13, CountedDagNode::$expansions);
        self::assertSame(0, substr_count($encoded, '"[recursion]"'));
        self::assertGreaterThanOrEqual(1, substr_count($encoded, '"leaf"'));
    }

    #[Test]
    public function cyclesKeepReturningTheRecursionMarker(): void
    {
        $recursive = new RecursiveValue();
        $recursive->self = $recursive;

        self::assertSame('{"self":"[recursion]","name":"root"}', ValueNormalizer::encode($recursive));

        $first = new \stdClass();
        $second = new \stdClass();
        $first->other = $second;
        $second->other = $first;

        self::assertSame('{"a":{"other":{"other":"[recursion]"}}}', ValueNormalizer::encode(['a' => $first]));
    }

    #[Test]
    public function sharedFirstLevelNodeIsExpandedOnceAndStaysStableAcrossCalls(): void
    {
        $dto = new JsonValue(['id' => '1', 'name' => 'user']);

        $encoded = ValueNormalizer::encode(['a' => $dto, 'b' => $dto]);

        self::assertSame('{"a":{"id":"1","name":"user"},"b":{"id":"1","name":"user"}}', $encoded);
        self::assertSame($encoded, ValueNormalizer::encode(['a' => $dto, 'b' => $dto]));
        self::assertSame('{"id":"1","name":"user"}', ValueNormalizer::encode($dto));
    }

    #[Test]
    public function sensitiveKeyMatchingAvoidsSubstringFalsePositivesAndCoversCamelAndHeaderKeys(): void
    {
        self::assertFalse(ValueNormalizer::isSensitiveKey('compass'));
        self::assertFalse(ValueNormalizer::isSensitiveKey('bypass'));
        self::assertFalse(ValueNormalizer::isSensitiveKey('tokenizer'));
        self::assertFalse(ValueNormalizer::isSensitiveKey('secretary'));
        self::assertTrue(ValueNormalizer::isSensitiveKey('x-auth'));
        self::assertTrue(ValueNormalizer::isSensitiveKey('X-Auth'));
        self::assertTrue(ValueNormalizer::isSensitiveKey('clientSecret'));
        self::assertTrue(ValueNormalizer::isSensitiveKey('refreshToken'));
        self::assertTrue(ValueNormalizer::isSensitiveKey('apiKey'));
        self::assertTrue(ValueNormalizer::isSensitiveKey('oauth_token'));
    }

    #[Test]
    public function scalarLikeObjectsAreStillExpandedOnEveryEncounter(): void
    {
        $date = new \DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $stringable = new StringableValue('dup');

        self::assertSame(
            '{"a":"2026-01-01T00:00:00+00:00","b":"2026-01-01T00:00:00+00:00"}',
            ValueNormalizer::encode(['a' => $date, 'b' => $date]),
        );
        self::assertSame(
            '{"a":"dup","b":"dup"}',
            ValueNormalizer::encode(['a' => $stringable, 'b' => $stringable]),
        );
    }
}
