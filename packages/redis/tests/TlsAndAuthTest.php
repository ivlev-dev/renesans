<?php

declare(strict_types=1);

namespace Renesans\Redis\Tests;

require_once __DIR__ . '/RedisTestCase.php';
require_once __DIR__ . '/Support/FakeRedisServer.php';
require_once __DIR__ . '/Support/TlsCertificate.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Redis\Exception\ConnectionException;
use Renesans\Redis\Exception\TlsException;
use Renesans\Redis\RedisConnection;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\Tests\Support\FakeRedisServer;
use Renesans\Redis\Tests\Support\TlsCertificate;

final class TlsAndAuthTest extends RedisTestCase
{
    protected bool $requiresRedis = false;

    /** @var list<FakeRedisServer> */
    private array $servers = [];

    /** @var list<TlsCertificate> */
    private array $certificates = [];

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->stop();
        }

        $this->servers = [];

        foreach ($this->certificates as $certificate) {
            $certificate->cleanup();
        }

        $this->certificates = [];

        foreach ($this->tempFiles as $file) {
            @\unlink($file);
        }

        $this->tempFiles = [];

        parent::tearDown();
    }

    #[Test]
    public function authenticatesWithPasswordOnly(): void
    {
        $log = $this->logFile();
        $server = $this->startServer(['password' => 'redis-secret', 'log_file' => $log]);
        $connection = $this->connect(new RedisOptions(
            host: '127.0.0.1',
            port: $server->port(),
            password: 'redis-secret',
            connectTimeout: 2.0,
            commandTimeout: 2.0,
        ));

        self::assertSame('PONG', $this->runInCoroutine(static fn (): mixed => $connection->command('PING')));
        $commands = $this->loggedCommands($log);
        self::assertSame('AUTH', $commands[0] ?? null);
        self::assertSame('HELLO', $commands[1] ?? null);
        self::assertStringNotContainsString('redis-secret', (string) \file_get_contents($log));
    }

    #[Test]
    public function authenticatesWithAclUsernameAndPassword(): void
    {
        $server = $this->startServer(['username' => 'app', 'password' => 'acl-secret']);
        $connection = $this->connect(new RedisOptions(
            host: '127.0.0.1',
            port: $server->port(),
            username: 'app',
            password: 'acl-secret',
            connectTimeout: 2.0,
            commandTimeout: 2.0,
        ));

        self::assertSame('PONG', $this->runInCoroutine(static fn (): mixed => $connection->command('PING')));
    }

    #[Test]
    public function acceptsAuthAliasForPassword(): void
    {
        $server = $this->startServer(['password' => 'alias-secret']);
        $connection = $this->connect(new RedisOptions(
            host: '127.0.0.1',
            port: $server->port(),
            auth: 'alias-secret',
            connectTimeout: 2.0,
            commandTimeout: 2.0,
        ));

        self::assertSame('PONG', $this->runInCoroutine(static fn (): mixed => $connection->command('PING')));
    }

    #[Test]
    public function rejectsWrongCredentialsWithoutLeakingPassword(): void
    {
        $server = $this->startServer(['username' => 'app', 'password' => 'correct-secret']);

        try {
            $this->connect(new RedisOptions(
                host: '127.0.0.1',
                port: $server->port(),
                username: 'app',
                password: 'wrong-secret-value',
                connectTimeout: 2.0,
                commandTimeout: 2.0,
            ));
            self::fail('Expected ConnectionException for invalid credentials');
        } catch (ConnectionException $error) {
            self::assertStringContainsString('authentication failed', \strtolower($error->getMessage()));
            self::assertStringNotContainsString('wrong-secret-value', $error->getMessage());
            self::assertStringNotContainsString('correct-secret', $error->getMessage());
        }
    }

    #[Test]
    public function doesNotSendAuthWhenCredentialsAreAbsent(): void
    {
        $log = $this->logFile();
        $server = $this->startServer(['log_file' => $log]);
        $connection = $this->connect(new RedisOptions(
            host: '127.0.0.1',
            port: $server->port(),
            connectTimeout: 2.0,
            commandTimeout: 2.0,
        ));

        self::assertSame('PONG', $this->runInCoroutine(static fn (): mixed => $connection->command('PING')));
        self::assertNotContains('AUTH', $this->loggedCommands($log));
    }

    #[Test]
    public function fallsBackToResp2WhenHelloIsUnsupported(): void
    {
        $server = $this->startServer(['hello_fail' => true]);
        $connection = $this->connect(new RedisOptions(
            host: '127.0.0.1',
            port: $server->port(),
            connectTimeout: 2.0,
            commandTimeout: 2.0,
        ));

        self::assertSame(2, $connection->getProtocolVersion());
        self::assertNotSame([], $connection->getHandshakeWarnings());
        self::assertStringContainsString('HELLO 3 failed', $connection->getHandshakeWarnings()[0]);
        self::assertSame('PONG', $this->runInCoroutine(static fn (): mixed => $connection->command('PING')));
    }

    #[Test]
    public function connectsOverTlsWithCustomCaAndPeerName(): void
    {
        $certificate = $this->certificate();
        $server = $this->startServer([
            'cert' => $certificate->certPath,
            'key' => $certificate->keyPath,
            'username' => 'tls-user',
            'password' => 'tls-secret',
        ]);
        $connection = $this->connect(new RedisOptions(
            host: '127.0.0.1',
            port: $server->port(),
            username: 'tls-user',
            password: 'tls-secret',
            tls: true,
            tlsCaFile: $certificate->certPath,
            tlsPeerName: 'localhost',
            tlsMinVersion: '1.3',
            connectTimeout: 2.0,
            commandTimeout: 2.0,
        ));

        self::assertSame('PONG', $this->runInCoroutine(static fn (): mixed => $connection->command('PING')));
        self::assertSame('ECHOED', $this->runInCoroutine(static fn (): mixed => $connection->command('ECHO', 'ECHOED')));
    }

    #[Test]
    public function rejectsUntrustedSelfSignedTlsCertificateByDefault(): void
    {
        $certificate = $this->certificate();
        $server = $this->startServer([
            'cert' => $certificate->certPath,
            'key' => $certificate->keyPath,
        ]);

        try {
            $this->connect(new RedisOptions(
                host: '127.0.0.1',
                port: $server->port(),
                tls: true,
                tlsPeerName: 'localhost',
                connectTimeout: 2.0,
                commandTimeout: 2.0,
            ));
            self::fail('Expected TlsException for untrusted certificate');
        } catch (TlsException $error) {
            self::assertInstanceOf(ConnectionException::class, $error);
            self::assertStringContainsString('TLS', $error->getMessage());
        }
    }

    #[Test]
    public function rejectsTlsCertificateWithMismatchedHostname(): void
    {
        $certificate = $this->certificate();
        $server = $this->startServer([
            'cert' => $certificate->certPath,
            'key' => $certificate->keyPath,
        ]);

        try {
            $this->connect(new RedisOptions(
                host: '127.0.0.1',
                port: $server->port(),
                tls: true,
                tlsCaFile: $certificate->certPath,
                tlsPeerName: 'wrong.example.net',
                connectTimeout: 2.0,
                commandTimeout: 2.0,
            ));
            self::fail('Expected TlsException for hostname mismatch');
        } catch (TlsException $error) {
            self::assertStringContainsString('TLS', $error->getMessage());
        }
    }

    #[Test]
    public function connectsThroughUnixSocket(): void
    {
        $socket = \sys_get_temp_dir() . '/renesans-redis-' . \bin2hex(\random_bytes(6)) . '.sock';
        $server = $this->startServer(['unix_socket' => $socket]);
        $connection = $this->connect(new RedisOptions(
            host: $socket,
            connectTimeout: 2.0,
            commandTimeout: 2.0,
        ));

        self::assertSame('PONG', $this->runInCoroutine(static fn (): mixed => $connection->command('PING')));
    }

    #[Test]
    public function failsHandshakeWhenServerRequiresAuthentication(): void
    {
        $server = $this->startServer(['password' => 'required-secret']);

        try {
            $this->connect(new RedisOptions(
                host: '127.0.0.1',
                port: $server->port(),
                connectTimeout: 2.0,
                commandTimeout: 2.0,
            ));
            self::fail('Expected ConnectionException for missing credentials');
        } catch (ConnectionException $error) {
            self::assertStringContainsString('authentication failed', \strtolower($error->getMessage()));
            self::assertStringNotContainsString('required-secret', $error->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function startServer(array $config): FakeRedisServer
    {
        $server = new FakeRedisServer($config);
        $this->servers[] = $server;

        return $server;
    }

    private function certificate(): TlsCertificate
    {
        $certificate = new TlsCertificate();
        $this->certificates[] = $certificate;

        return $certificate;
    }

    private function logFile(): string
    {
        $path = \tempnam(\sys_get_temp_dir(), 'renesans-redis-log-');

        if ($path === false) {
            self::fail('Unable to create temporary log file');
        }

        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * @return list<string>
     */
    private function loggedCommands(string $path): array
    {
        $content = (string) \file_get_contents($path);

        if ($content === '') {
            return [];
        }

        return \array_values(\array_filter(\explode("\n", $content), static fn (string $line): bool => $line !== ''));
    }

    private function connect(RedisOptions $options): RedisConnection
    {
        return $this->runInCoroutine(function () use ($options): RedisConnection {
            $connection = RedisConnection::connect($options, $this->loop);
            $this->connections[] = $connection;

            return $connection;
        }, 4.0);
    }
}
