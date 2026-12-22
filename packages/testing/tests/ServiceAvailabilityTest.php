<?php

declare(strict_types=1);

namespace Renesans\Testing\Tests;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\SkippedWithMessageException;
use PHPUnit\Framework\TestCase;
use Renesans\Testing\ServiceAvailability;

final class ServiceAvailabilityTest extends TestCase
{
    protected function setUp(): void
    {
        ServiceAvailability::clearProbeCache();
    }

    protected function tearDown(): void
    {
        $this->setEnv('RENESANS_TEST_SKIP_SERVICES', null);
        $this->setEnv('RENESANS_TEST_REQUIRE_SERVICES', null);
        ServiceAvailability::clearProbeCache();
    }

    #[Test]
    public function tcpProbeDetectsOpenAndClosedPorts(): void
    {
        $listener = \stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $address = \stream_socket_get_name($listener, false);
        self::assertIsString($address);
        $port = (int) \substr($address, \strrpos($address, ':') + 1);

        self::assertTrue(ServiceAvailability::isTcpAvailable('127.0.0.1', $port, 0.5));

        \fclose($listener);
        ServiceAvailability::clearProbeCache();

        self::assertFalse(ServiceAvailability::isTcpAvailable('127.0.0.1', $port, 0.2));
        self::assertFalse(ServiceAvailability::isTcpAvailable('', $port));
        self::assertFalse(ServiceAvailability::isTcpAvailable('127.0.0.1', 0));
    }

    #[Test]
    public function probeResultIsCachedUntilCleared(): void
    {
        $listener = \stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $address = \stream_socket_get_name($listener, false);
        self::assertIsString($address);
        $port = (int) \substr($address, \strrpos($address, ':') + 1);

        self::assertTrue(ServiceAvailability::isTcpAvailable('127.0.0.1', $port, 0.5));

        \fclose($listener);

        // Без сброса кэша результат остаётся прежним, чтобы не делать TCP-пробу на каждый тест.
        self::assertTrue(ServiceAvailability::isTcpAvailable('127.0.0.1', $port, 0.5));

        ServiceAvailability::clearProbeCache();
        self::assertFalse(ServiceAvailability::isTcpAvailable('127.0.0.1', $port, 0.2));
    }

    #[Test]
    public function parsesUrlEndpointsForQdrantAndManticore(): void
    {
        self::assertSame(['qdrant', 6333], ServiceAvailability::parseUrlEndpoint('http://qdrant:6333///', 6333));
        self::assertSame(['manticore', 9308], ServiceAvailability::parseUrlEndpoint('http://manticore:9308', 9308));
        self::assertSame(['example.test', 443], ServiceAvailability::parseUrlEndpoint('https://example.test/path', 6333));
        self::assertSame(['example.test', 80], ServiceAvailability::parseUrlEndpoint('http://example.test/path', 9308));
        self::assertSame(['example.test', 1234], ServiceAvailability::parseUrlEndpoint('example.test:1234', 9308));
    }

    #[Test]
    public function skipAndRequireEnvFlagsSupportListsAndAliases(): void
    {
        $this->setEnv('RENESANS_TEST_SKIP_SERVICES', 'redis,mongo');
        self::assertTrue(ServiceAvailability::skipRequested('redis'));
        self::assertTrue(ServiceAvailability::skipRequested('mongodb'));
        self::assertFalse(ServiceAvailability::skipRequested('qdrant'));
        self::assertFalse(ServiceAvailability::skipRequested());

        $this->setEnv('RENESANS_TEST_SKIP_SERVICES', '1');
        self::assertTrue(ServiceAvailability::skipRequested('qdrant'));

        $this->setEnv('RENESANS_TEST_SKIP_SERVICES', '0');
        self::assertFalse(ServiceAvailability::skipRequested('redis'));

        $this->setEnv('RENESANS_TEST_REQUIRE_SERVICES', 'manticore');
        self::assertTrue(ServiceAvailability::requirementRequested('manticore'));
        self::assertFalse(ServiceAvailability::requirementRequested('redis'));
    }

    #[Test]
    public function requireTcpServiceSkipsWhenUnavailableAndAllowed(): void
    {
        $listener = \stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $address = \stream_socket_get_name($listener, false);
        self::assertIsString($address);
        $port = (int) \substr($address, \strrpos($address, ':') + 1);
        \fclose($listener);

        $this->setEnv('RENESANS_TEST_SKIP_SERVICES', null);
        $this->setEnv('RENESANS_TEST_REQUIRE_SERVICES', null);

        try {
            ServiceAvailability::requireTcpService($this, 'redis', '127.0.0.1', $port, true, 0.2);
            self::fail('Expected test to be skipped');
        } catch (SkippedWithMessageException $exception) {
            self::assertStringContainsString('redis', $exception->getMessage());
            self::assertStringContainsString('RENESANS_TEST_SKIP_SERVICES', $exception->getMessage());
        }
    }

    #[Test]
    public function requireTcpServiceContinuesWhenServiceIsAvailable(): void
    {
        $listener = \stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $address = \stream_socket_get_name($listener, false);
        self::assertIsString($address);
        $port = (int) \substr($address, \strrpos($address, ':') + 1);

        $this->setEnv('RENESANS_TEST_SKIP_SERVICES', '1');
        $this->setEnv('RENESANS_TEST_REQUIRE_SERVICES', '1');

        try {
            ServiceAvailability::requireTcpService($this, 'redis', '127.0.0.1', $port, true, 0.5);
            $this->addToAssertionCount(1);
        } finally {
            \fclose($listener);
        }
    }

    #[Test]
    public function requireTcpServiceRespectsExplicitSkipFlag(): void
    {
        $this->setEnv('RENESANS_TEST_SKIP_SERVICES', 'redis');
        $this->setEnv('RENESANS_TEST_REQUIRE_SERVICES', null);

        try {
            ServiceAvailability::requireTcpService($this, 'redis', '127.0.0.1', 1, true, 0.2);
            self::fail('Expected test to be skipped');
        } catch (SkippedWithMessageException $exception) {
            self::assertStringContainsString('RENESANS_TEST_SKIP_SERVICES', $exception->getMessage());
        }
    }

    #[Test]
    public function requireTcpServiceFailsWhenServiceIsRequired(): void
    {
        $listener = \stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $address = \stream_socket_get_name($listener, false);
        self::assertIsString($address);
        $port = (int) \substr($address, \strrpos($address, ':') + 1);
        \fclose($listener);

        $this->setEnv('RENESANS_TEST_SKIP_SERVICES', '1');
        $this->setEnv('RENESANS_TEST_REQUIRE_SERVICES', '1');

        try {
            ServiceAvailability::requireTcpService($this, 'qdrant', '127.0.0.1', $port, true, 0.2);
            self::fail('Expected assertion failure');
        } catch (AssertionFailedError $exception) {
            self::assertStringContainsString('RENESANS_TEST_REQUIRE_SERVICES', $exception->getMessage());
            self::assertStringNotContainsString('пропущены принудительно', $exception->getMessage());
        }
    }

    private function setEnv(string $name, ?string $value): void
    {
        if ($value === null) {
            \putenv($name);

            return;
        }

        \putenv($name . '=' . $value);
    }
}
