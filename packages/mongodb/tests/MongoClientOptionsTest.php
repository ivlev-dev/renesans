<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\MongoDb\MongoClientOptions;

final class MongoClientOptionsTest extends TestCase
{
    #[Test]
    public function hasExpectedDefaults(): void
    {
        $options = new MongoClientOptions();

        $this->assertSame('127.0.0.1', $options->host);
        $this->assertSame(27017, $options->port);
        $this->assertSame('', $options->username);
        $this->assertSame('', $options->password);
        $this->assertSame('admin', $options->authSource);
        $this->assertSame('test', $options->defaultDatabase);
        $this->assertSame(5.0, $options->connectTimeout);
        $this->assertSame(30.0, $options->requestTimeout);
        $this->assertSame('renesans-mongodb', $options->appName);
    }

    #[Test]
    public function acceptsCustomValues(): void
    {
        $options = new MongoClientOptions(
            host: 'mongo',
            port: 27018,
            username: 'user',
            password: 'secret',
            authSource: 'authdb',
            defaultDatabase: 'app',
            connectTimeout: 2.0,
            requestTimeout: 3.0,
            appName: 'my-app',
        );

        $this->assertSame('mongo', $options->host);
        $this->assertSame(27018, $options->port);
        $this->assertSame('user', $options->username);
        $this->assertSame('secret', $options->password);
        $this->assertSame('authdb', $options->authSource);
        $this->assertSame('app', $options->defaultDatabase);
        $this->assertSame(2.0, $options->connectTimeout);
        $this->assertSame(3.0, $options->requestTimeout);
        $this->assertSame('my-app', $options->appName);
    }

    #[Test]
    public function rejectsEmptyHost(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MongoClientOptions(host: '  ');
    }

    #[Test]
    public function rejectsInvalidPort(): void
    {
        foreach ([0, -1, 65536] as $port) {
            try {
                new MongoClientOptions(port: $port);
                $this->fail('Expected InvalidArgumentException for port ' . $port);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function rejectsEmptyNames(): void
    {
        foreach (['authSource', 'defaultDatabase', 'appName'] as $field) {
            try {
                new MongoClientOptions(...[$field => '']);
                $this->fail('Expected InvalidArgumentException for ' . $field);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function rejectsInvalidTimeouts(): void
    {
        $cases = [
            ['connectTimeout' => 0.0],
            ['connectTimeout' => -1.0],
            ['connectTimeout' => INF],
            ['connectTimeout' => NAN],
            ['requestTimeout' => 0.0],
            ['requestTimeout' => -0.5],
            ['requestTimeout' => INF],
        ];

        foreach ($cases as $arguments) {
            try {
                (new \ReflectionClass(MongoClientOptions::class))->newInstanceArgs($arguments);
                $this->fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function doesNotRequireOpensslButSuggestsIt(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('ext-openssl', $composer['require'] ?? []);
        self::assertArrayHasKey('ext-openssl', $composer['suggest'] ?? []);
    }

}
