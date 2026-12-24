<?php

declare(strict_types=1);

namespace Renesans\Redis\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Redis\RedisOptions;

final class TlsOptionsTest extends TestCase
{
    #[Test]
    public function exposesSecureTlsDefaults(): void
    {
        $options = new RedisOptions();

        self::assertFalse($options->tls);
        self::assertNull($options->tlsCaFile);
        self::assertNull($options->tlsCert);
        self::assertNull($options->tlsKey);
        self::assertNull($options->tlsPassphrase);
        self::assertNull($options->tlsPeerName);
        self::assertTrue($options->tlsVerifyPeer);
        self::assertTrue($options->tlsVerifyPeerName);
        self::assertSame('1.2', $options->tlsMinVersion);

        $remote = new RedisOptions(host: 'redis.internal');
        self::assertTrue($remote->tls);

        $explicitPlaintext = new RedisOptions(host: 'redis.internal', tls: false);
        self::assertFalse($explicitPlaintext->tls);

        self::assertFalse(RedisOptions::fromDsn('redis://127.0.0.1/0')->tls);
        self::assertTrue(RedisOptions::fromDsn('redis://redis.internal/0')->tls);
        self::assertFalse(RedisOptions::fromDsn('redis://redis.internal/0?tls=false')->tls);
    }

    #[Test]
    public function parsesTlsOptionsAndAliasesFromArray(): void
    {
        $options = RedisOptions::fromArray([
            'host' => 'redis.internal',
            'tls' => true,
            'tls_ca_file' => '/etc/ssl/redis-ca.pem',
            'tls_cert' => '/etc/ssl/redis-cert.pem',
            'tls_key' => '/etc/ssl/redis-key.pem',
            'tls_passphrase' => 'key-secret',
            'tls_peer_name' => 'redis.internal',
            'tls_verify_peer' => 'false',
            'tls_verify_peer_name' => '0',
            'tls_min_version' => '1.3',
        ]);

        self::assertTrue($options->tls);
        self::assertSame('/etc/ssl/redis-ca.pem', $options->tlsCaFile);
        self::assertSame('/etc/ssl/redis-cert.pem', $options->tlsCert);
        self::assertSame('/etc/ssl/redis-key.pem', $options->tlsKey);
        self::assertSame('key-secret', $options->tlsPassphrase);
        self::assertSame('redis.internal', $options->tlsPeerName);
        self::assertFalse($options->tlsVerifyPeer);
        self::assertFalse($options->tlsVerifyPeerName);
        self::assertSame('1.3', $options->tlsMinVersion);

        $caAlias = RedisOptions::fromArray(['ssl' => 'true', 'ca' => '/etc/ssl/ca.pem']);

        self::assertTrue($caAlias->tls);
        self::assertSame('/etc/ssl/ca.pem', $caAlias->tlsCaFile);

        $implied = RedisOptions::fromArray(['ca' => '/etc/ssl/ca.pem']);

        self::assertTrue($implied->tls);
        self::assertSame('/etc/ssl/ca.pem', $implied->tlsCaFile);
    }

    #[Test]
    public function parsesAuthAlias(): void
    {
        $string = RedisOptions::fromArray(['auth' => 'secret']);
        self::assertSame('secret', $string->password);
        self::assertNull($string->username);

        $list = RedisOptions::fromArray(['auth' => ['app', 'secret']]);
        self::assertSame('app', $list->username);
        self::assertSame('secret', $list->password);

        $map = RedisOptions::fromArray(['auth' => ['username' => 'app', 'password' => 'secret']]);
        self::assertSame('app', $map->username);
        self::assertSame('secret', $map->password);

        $constructor = new RedisOptions(auth: 'secret');
        self::assertSame('secret', $constructor->password);
    }

    #[Test]
    public function parsesRedisDsnWithTlsAndCredentials(): void
    {
        $options = RedisOptions::fromDsn(
            'rediss://app:p%40ss@redis.example:6380/3'
            . '?tls_ca_file=%2Fetc%2Fssl%2Fca.pem'
            . '&tls_peer_name=redis.internal'
            . '&tls_verify_peer=true'
            . '&tls_verify_peer_name=1'
            . '&tls_min_version=1.3'
            . '&connect_timeout=2.5'
            . '&command_timeout=4'
            . '&subscribe_reconnect_timeout=6'
            . '&subscribe_reconnect_initial_delay=0.2'
            . '&subscribe_reconnect_max_delay=1.5'
            . '&client_name=dsn-client',
        );

        self::assertSame('redis.example', $options->host);
        self::assertSame(6380, $options->port);
        self::assertSame(3, $options->database);
        self::assertSame('app', $options->username);
        self::assertSame('p@ss', $options->password);
        self::assertTrue($options->tls);
        self::assertSame('/etc/ssl/ca.pem', $options->tlsCaFile);
        self::assertSame('redis.internal', $options->tlsPeerName);
        self::assertTrue($options->tlsVerifyPeer);
        self::assertTrue($options->tlsVerifyPeerName);
        self::assertSame('1.3', $options->tlsMinVersion);
        self::assertSame(2.5, $options->connectTimeout);
        self::assertSame(4.0, $options->commandTimeout);
        self::assertSame(6.0, $options->subscribeReconnectTimeout);
        self::assertSame(0.2, $options->subscribeReconnectInitialDelay);
        self::assertSame(1.5, $options->subscribeReconnectMaxDelay);
        self::assertSame('dsn-client', $options->clientName);
    }

    #[Test]
    public function parsesRedisDsnVariants(): void
    {
        $passwordOnly = RedisOptions::fromDsn('redis://:secret@127.0.0.1/0');
        self::assertNull($passwordOnly->username);
        self::assertSame('secret', $passwordOnly->password);
        self::assertFalse($passwordOnly->tls);

        $queryTls = RedisOptions::fromDsn('redis://redis.internal?tls=true&ca=%2Fetc%2Fca.pem&auth=query-secret');
        self::assertTrue($queryTls->tls);
        self::assertSame('/etc/ca.pem', $queryTls->tlsCaFile);
        self::assertSame('query-secret', $queryTls->password);

        $ipv6 = RedisOptions::fromDsn('rediss://[::1]:6380/15');
        self::assertSame('::1', $ipv6->host);
        self::assertSame(6380, $ipv6->port);
        self::assertSame(15, $ipv6->database);
        self::assertTrue($ipv6->tls);

        $unix = RedisOptions::fromDsn('redis+unix:///var/run/redis/redis.sock?db=2');
        self::assertSame('/var/run/redis/redis.sock', $unix->host);
        self::assertSame(2, $unix->database);

        $override = RedisOptions::fromDsn('redis://127.0.0.1', ['tls' => true, 'tls_peer_name' => 'localhost']);
        self::assertTrue($override->tls);
        self::assertSame('localhost', $override->tlsPeerName);
    }

    #[Test]
    public function rejectsInvalidTlsOptionsAndDsn(): void
    {
        $cases = [
            static fn (): RedisOptions => new RedisOptions(tls: false, tlsCaFile: '/tmp/ca.pem'),
            static fn (): RedisOptions => new RedisOptions(tls: true, tlsMinVersion: '1.1'),
            static fn (): RedisOptions => new RedisOptions(tls: true, tlsPeerName: '  '),
            static fn (): RedisOptions => new RedisOptions(tls: true, tlsCaFile: ''),
            static fn (): RedisOptions => RedisOptions::fromArray(['tls' => 'maybe']),
            static fn (): RedisOptions => RedisOptions::fromArray(['tls' => true, 'ssl' => false]),
            static fn (): RedisOptions => RedisOptions::fromArray(['auth' => ['only-user', 'pass', 'extra']]),
            static fn (): RedisOptions => RedisOptions::fromArray(['password' => 'one', 'auth' => 'two']),
            static fn (): RedisOptions => RedisOptions::fromDsn('http://127.0.0.1'),
            static fn (): RedisOptions => RedisOptions::fromDsn('redis:///0'),
            static fn (): RedisOptions => RedisOptions::fromDsn('redis://127.0.0.1/not-a-db'),
            static fn (): RedisOptions => RedisOptions::fromDsn('rediss://127.0.0.1?tls=false'),
            static fn (): RedisOptions => RedisOptions::fromDsn('redis://127.0.0.1?unknown=1'),
            static fn (): RedisOptions => RedisOptions::fromDsn('rediss://127.0.0.1', ['tls' => false]),
            static fn (): RedisOptions => RedisOptions::fromDsn('redis://:sup3r-secret@127.0.0.1?tls=maybe'),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected invalid Redis TLS/DSN options to be rejected');
            } catch (\InvalidArgumentException $error) {
                self::assertStringNotContainsString('sup3r-secret', $error->getMessage());
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function redactsSecretsInDebugInfo(): void
    {
        $options = new RedisOptions(
            username: 'app',
            password: 'super-secret-password',
            tls: true,
            tlsPassphrase: 'private-key-passphrase',
        );

        $debug = \print_r($options, true);

        self::assertStringNotContainsString('super-secret-password', $debug);
        self::assertStringNotContainsString('private-key-passphrase', $debug);
        self::assertStringContainsString('[redacted]', $debug);
    }
}
