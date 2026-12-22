<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Tests;

require_once __DIR__ . '/Support/FakeMongoServer.php';
require_once __DIR__ . '/Support/TlsCertificate.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\MongoDb\Exception\ConnectionException;
use Renesans\MongoDb\Exception\TlsException;
use Renesans\MongoDb\MongoClient;
use Renesans\MongoDb\MongoClientOptions;
use Renesans\MongoDb\Tests\Support\FakeMongoServer;
use Renesans\MongoDb\Tests\Support\TlsCertificate;
use Time\Duration;

use function Renesans\Coroutine\async;

final class MongoTlsAndScramTest extends TestCase
{
    private EventLoop $loop;

    /** @var list<FakeMongoServer> */
    private array $servers = [];

    /** @var list<TlsCertificate> */
    private array $certificates = [];

    /** @var list<MongoClient> */
    private array $clients = [];

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            try {
                $client->close();
            } catch (\Throwable) {
            }
        }

        $this->clients = [];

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
        Loop::reset();
    }

    #[Test]
    public function authenticatesWithScramSha256AndPings(): void
    {
        $log = $this->logFile();
        $server = $this->startServer([
            'username' => 'app',
            'password' => 'scram-secret',
            'log_file' => $log,
        ]);
        $client = $this->client(new MongoClientOptions(
            host: '127.0.0.1',
            port: $server->port(),
            username: 'app',
            password: 'scram-secret',
            authSource: 'admin',
            connectTimeout: 2.0,
            requestTimeout: 2.0,
        ));

        $result = $this->runCoroutine(static fn (): array => $client->command('admin', ['ping' => 1]));

        self::assertSame(1.0, $result['ok'] ?? null);
        self::assertTrue($client->isConnected());
        $commands = $this->loggedCommands($log);
        self::assertContains('SASLSTART', $commands);
        self::assertContains('SASLCONTINUE', $commands);
        self::assertContains('PING', $commands);
        self::assertStringNotContainsString('scram-secret', (string) \file_get_contents($log));
    }

    #[Test]
    public function rejectsWrongPasswordWithoutLeakingIt(): void
    {
        $server = $this->startServer(['username' => 'app', 'password' => 'correct-secret']);
        $client = $this->client(new MongoClientOptions(
            host: '127.0.0.1',
            port: $server->port(),
            username: 'app',
            password: 'wrong-secret-value',
            connectTimeout: 2.0,
            requestTimeout: 2.0,
        ));

        try {
            $this->runCoroutine(static fn (): array => $client->command('admin', ['ping' => 1]));
            self::fail('Expected ConnectionException for invalid SCRAM proof');
        } catch (ConnectionException $error) {
            self::assertStringContainsString('authentication failed', \strtolower($error->getMessage()));
            self::assertStringNotContainsString('wrong-secret-value', $error->getMessage());
            self::assertStringNotContainsString('correct-secret', $error->getMessage());
            self::assertFalse($client->isConnected());
        }
    }

    #[Test]
    public function authenticatesAndPingsOverTlsWithCustomCa(): void
    {
        $certificate = $this->certificate();
        $log = $this->logFile();
        $server = $this->startServer([
            'cert' => $certificate->certPath,
            'key' => $certificate->keyPath,
            'username' => 'tls-app',
            'password' => 'tls-scram-secret',
            'log_file' => $log,
        ]);
        $client = $this->client(new MongoClientOptions(
            host: '127.0.0.1',
            port: $server->port(),
            username: 'tls-app',
            password: 'tls-scram-secret',
            tls: true,
            tlsCaFile: $certificate->certPath,
            connectTimeout: 2.0,
            requestTimeout: 2.0,
        ));

        $result = $this->runCoroutine(static fn (): array => $client->command('admin', ['ping' => 1]));

        self::assertSame(1.0, $result['ok'] ?? null);
        self::assertContains('SASLSTART', $this->loggedCommands($log));
    }

    #[Test]
    public function rejectsUntrustedCertificateByDefault(): void
    {
        $certificate = $this->certificate();
        $server = $this->startServer([
            'cert' => $certificate->certPath,
            'key' => $certificate->keyPath,
        ]);
        $client = $this->client(new MongoClientOptions(
            host: '127.0.0.1',
            port: $server->port(),
            tls: true,
            connectTimeout: 2.0,
            requestTimeout: 2.0,
        ));

        try {
            $this->runCoroutine(static fn (): array => $client->command('admin', ['ping' => 1]));
            self::fail('Expected TlsException for untrusted certificate');
        } catch (TlsException $error) {
            self::assertInstanceOf(ConnectionException::class, $error);
            self::assertStringContainsString('TLS', $error->getMessage());
        }
    }

    #[Test]
    public function rejectsCertificateWithMismatchedHostname(): void
    {
        $certificate = $this->certificate('other.example', null);
        $server = $this->startServer([
            'cert' => $certificate->certPath,
            'key' => $certificate->keyPath,
        ]);
        $client = $this->client(new MongoClientOptions(
            host: '127.0.0.1',
            port: $server->port(),
            tls: true,
            tlsCaFile: $certificate->certPath,
            connectTimeout: 2.0,
            requestTimeout: 2.0,
        ));

        try {
            $this->runCoroutine(static fn (): array => $client->command('admin', ['ping' => 1]));
            self::fail('Expected TlsException for hostname mismatch');
        } catch (TlsException $error) {
            self::assertStringContainsString('TLS', $error->getMessage());
        }
    }

    #[Test]
    public function allowsUntrustedCertificateOnlyWhenExplicitlyEnabled(): void
    {
        $certificate = $this->certificate();
        $server = $this->startServer([
            'cert' => $certificate->certPath,
            'key' => $certificate->keyPath,
        ]);
        $client = $this->client(new MongoClientOptions(
            host: '127.0.0.1',
            port: $server->port(),
            tls: true,
            tlsAllowInvalidCertificates: true,
            connectTimeout: 2.0,
            requestTimeout: 2.0,
        ));

        $result = $this->runCoroutine(static fn (): array => $client->command('admin', ['ping' => 1]));

        self::assertSame(1.0, $result['ok'] ?? null);
    }

    #[Test]
    public function allowInvalidCertificatesStillRejectsHostnameMismatch(): void
    {
        $certificate = $this->certificate('other.example', null);
        $server = $this->startServer([
            'cert' => $certificate->certPath,
            'key' => $certificate->keyPath,
        ]);
        $client = $this->client(new MongoClientOptions(
            host: '127.0.0.1',
            port: $server->port(),
            tls: true,
            tlsAllowInvalidCertificates: true,
            connectTimeout: 2.0,
            requestTimeout: 2.0,
        ));

        try {
            $this->runCoroutine(static fn (): array => $client->command('admin', ['ping' => 1]));
            self::fail('Expected TlsException for hostname mismatch');
        } catch (TlsException $error) {
            self::assertStringContainsString('TLS', $error->getMessage());
        }
    }

    #[Test]
    public function tlsInsecureSkipsCertificateAndHostnameVerification(): void
    {
        $certificate = $this->certificate('other.example', null);
        $server = $this->startServer([
            'cert' => $certificate->certPath,
            'key' => $certificate->keyPath,
        ]);
        $client = $this->client(new MongoClientOptions(
            host: '127.0.0.1',
            port: $server->port(),
            tls: true,
            tlsInsecure: true,
            connectTimeout: 2.0,
            requestTimeout: 2.0,
        ));

        $result = $this->runCoroutine(static fn (): array => $client->command('admin', ['ping' => 1]));

        self::assertSame(1.0, $result['ok'] ?? null);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function startServer(array $config): FakeMongoServer
    {
        $server = new FakeMongoServer($config);
        $this->servers[] = $server;

        return $server;
    }

    private function certificate(string $dnsName = 'localhost', ?string $ipAddress = '127.0.0.1'): TlsCertificate
    {
        $certificate = new TlsCertificate($dnsName, $ipAddress);
        $this->certificates[] = $certificate;

        return $certificate;
    }

    private function client(MongoClientOptions $options): MongoClient
    {
        $client = new MongoClient($options, $this->loop);
        $this->clients[] = $client;

        return $client;
    }

    private function logFile(): string
    {
        $path = \tempnam(\sys_get_temp_dir(), 'renesans-mongo-log-');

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

    private function runCoroutine(callable $callback, float $timeout = 5.0): mixed
    {
        $future = async($callback);

        return $this->awaitFuture($future, $timeout);
    }

    /**
     * @param Future<mixed> $future
     */
    private function awaitFuture(Future $future, float $timeout): mixed
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                self::fail('MongoDB test future did not settle in time');
            }

            $remaining = \min(20_000_000, \max(1, $deadline - $now));
            $this->loop->runOnce(Duration::fromNanoseconds($remaining));
        }

        return $future->await();
    }
}
