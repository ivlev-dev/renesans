<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\MongoDb\MongoClientOptions;

final class MongoClientUriTest extends TestCase
{
    #[Test]
    public function exposesTlsDefaults(): void
    {
        $options = new MongoClientOptions();

        self::assertFalse($options->tls);
        self::assertNull($options->tlsCaFile);
        self::assertNull($options->tlsCertificateKeyFile);
        self::assertNull($options->tlsCertificateKeyFilePassword);
        self::assertFalse($options->tlsAllowInvalidCertificates);
        self::assertFalse($options->tlsInsecure);
        self::assertFalse($options->tlsDisableOcspEndpointCheck);
        self::assertSame(30.0, $options->serverSelectionTimeout);

        self::assertTrue((new MongoClientOptions(host: 'mongo.internal'))->tls);
        self::assertFalse((new MongoClientOptions(host: 'mongo.internal', tls: false))->tls);
        self::assertTrue(MongoClientOptions::fromUri('mongodb://mongo.internal/app')->tls);
        self::assertFalse(MongoClientOptions::fromUri('mongodb://mongo.internal/app?tls=false')->tls);
    }

    #[Test]
    public function parsesMongoUriWithTlsAndAuthOptions(): void
    {
        $options = MongoClientOptions::fromUri(
            'mongodb://app:p%40ss@mongo.internal:27018/appdb'
            . '?tls=true'
            . '&tlsCAFile=%2Fetc%2Fssl%2Fmongo-ca.pem'
            . '&tlsCertificateKeyFile=%2Fetc%2Fssl%2Fclient.pem'
            . '&tlsCertificateKeyFilePassword=key-pass'
            . '&tlsAllowInvalidCertificates=false'
            . '&tlsInsecure=false'
            . '&tlsDisableOCSPEndpointCheck=true'
            . '&serverSelectionTimeoutMS=2500'
            . '&connectTimeoutMS=1500'
            . '&socketTimeoutMS=4000'
            . '&authMechanism=SCRAM-SHA-256'
            . '&appName=atlas-app',
        );

        self::assertSame('mongo.internal', $options->host);
        self::assertSame(27018, $options->port);
        self::assertSame('app', $options->username);
        self::assertSame('p@ss', $options->password);
        self::assertSame('appdb', $options->defaultDatabase);
        self::assertSame('appdb', $options->authSource);
        self::assertTrue($options->tls);
        self::assertSame('/etc/ssl/mongo-ca.pem', $options->tlsCaFile);
        self::assertSame('/etc/ssl/client.pem', $options->tlsCertificateKeyFile);
        self::assertSame('key-pass', $options->tlsCertificateKeyFilePassword);
        self::assertFalse($options->tlsAllowInvalidCertificates);
        self::assertFalse($options->tlsInsecure);
        self::assertTrue($options->tlsDisableOcspEndpointCheck);
        self::assertSame(2.5, $options->serverSelectionTimeout);
        self::assertSame(1.5, $options->connectTimeout);
        self::assertSame(4.0, $options->requestTimeout);
        self::assertSame('atlas-app', $options->appName);

        $debug = \print_r($options, true);
        self::assertStringNotContainsString('p@ss', $debug);
        self::assertStringNotContainsString('key-pass', $debug);
        self::assertStringContainsString('[redacted]', $debug);
    }

    #[Test]
    public function parsesSslAliasAndImpliedTls(): void
    {
        $ssl = MongoClientOptions::fromUri('mongodb://127.0.0.1/test?ssl=true&authSource=admin');
        self::assertTrue($ssl->tls);
        self::assertSame('admin', $ssl->authSource);
        self::assertSame('test', $ssl->defaultDatabase);

        $implied = MongoClientOptions::fromUri('mongodb://127.0.0.1/test?tlsCAFile=%2Fetc%2Fca.pem');
        self::assertTrue($implied->tls);
        self::assertSame('/etc/ca.pem', $implied->tlsCaFile);

        $defaults = MongoClientOptions::fromUri('mongodb://127.0.0.1');
        self::assertSame('admin', $defaults->authSource);
        self::assertSame('test', $defaults->defaultDatabase);
        self::assertFalse($defaults->tls);
        self::assertSame(27017, $defaults->port);

        $encoded = MongoClientOptions::fromUri('mongodb://%D0%BF%D0%BE%D0%BB%D1%8C%D0%B7:%D0%BF%D0%B0%D1%80%D0%BE%D0%BB%D1%8C@[::1]:27019/%D0%B1%D0%B0%D0%B7%D0%B0');
        self::assertSame('::1', $encoded->host);
        self::assertSame(27019, $encoded->port);
        self::assertSame('польз', $encoded->username);
        self::assertSame('пароль', $encoded->password);
        self::assertSame('база', $encoded->defaultDatabase);
        self::assertSame('база', $encoded->authSource);

        $dsn = MongoClientOptions::fromDsn('mongodb://127.0.0.1:27017/db?tlsInsecure=true');
        self::assertTrue($dsn->tls);
        self::assertTrue($dsn->tlsInsecure);
    }

    #[Test]
    public function rejectsInvalidMongoUrisAndTlsOptions(): void
    {
        $cases = [
            static fn (): MongoClientOptions => MongoClientOptions::fromUri(''),
            static fn (): MongoClientOptions => MongoClientOptions::fromUri('http://127.0.0.1'),
            static fn (): MongoClientOptions => MongoClientOptions::fromUri('mongodb+srv://cluster.example/app'),
            static fn (): MongoClientOptions => MongoClientOptions::fromUri('mongodb://host1,host2/app'),
            static fn (): MongoClientOptions => MongoClientOptions::fromUri('mongodb://127.0.0.1/app?unknown=1'),
            static fn (): MongoClientOptions => MongoClientOptions::fromUri('mongodb://127.0.0.1/app?authMechanism=SCRAM-SHA-1'),
            static fn (): MongoClientOptions => MongoClientOptions::fromUri('mongodb://127.0.0.1/app?tls=maybe'),
            static fn (): MongoClientOptions => MongoClientOptions::fromUri('mongodb://127.0.0.1/app?tls=true&ssl=false'),
            static fn (): MongoClientOptions => MongoClientOptions::fromUri('mongodb://127.0.0.1/app?tls=false&tlsCAFile=%2Fetc%2Fca.pem'),
            static fn (): MongoClientOptions => MongoClientOptions::fromUri('mongodb://127.0.0.1/app?serverSelectionTimeoutMS=0'),
            static fn (): MongoClientOptions => MongoClientOptions::fromUri('mongodb://127.0.0.1/app?connectTimeoutMS=abc'),
            static fn (): MongoClientOptions => MongoClientOptions::fromUri('mongodb://127.0.0.1/a/b'),
            static fn (): MongoClientOptions => MongoClientOptions::fromUri('mongodb://:very-secret-password@/app'),
            static fn (): MongoClientOptions => new MongoClientOptions(host: ''),
            static fn (): MongoClientOptions => new MongoClientOptions(port: 0),
            static fn (): MongoClientOptions => new MongoClientOptions(serverSelectionTimeout: 0.0),
            static fn (): MongoClientOptions => new MongoClientOptions(tls: false, tlsCaFile: '/etc/ca.pem'),
            static fn (): MongoClientOptions => new MongoClientOptions(tls: true, tlsCaFile: ''),
            static fn (): MongoClientOptions => new MongoClientOptions(tls: true, tlsCertificateKeyFile: "\0bad"),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected invalid MongoDB options to be rejected');
            } catch (InvalidArgumentException $error) {
                self::assertStringNotContainsString('very-secret-password', $error->getMessage());
                self::addToAssertionCount(1);
            }
        }
    }
}
