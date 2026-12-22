<?php

declare(strict_types=1);

namespace Renesans\Qdrant\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Qdrant\Exception\ConnectionException;
use Renesans\Qdrant\Exception\QdrantException;
use Renesans\Qdrant\QdrantClient;
use ReflectionProperty;

final class QdrantUnitTest extends TestCase
{
    #[Test]
    public function normalizesBaseUrlAndOwnsClient(): void
    {
        $client = new QdrantClient('https://example.test:6333///');

        try {
            $baseUrl = new ReflectionProperty(QdrantClient::class, 'baseUrl');
            $this->assertSame('https://example.test:6333', $baseUrl->getValue($client));
        } finally {
            $client->close();
        }
    }

    #[Test]
    public function closeDoesNotCloseInjectedClient(): void
    {
        $http = new \Renesans\Http\Client\HttpClient();
        $client = new QdrantClient('https://example.test:6333', null, $http);

        $owns = new ReflectionProperty(QdrantClient::class, 'ownsHttp');
        $this->assertFalse($owns->getValue($client));

        $baseUrl = new ReflectionProperty(QdrantClient::class, 'baseUrl');
        $this->assertSame('https://example.test:6333', $baseUrl->getValue($client));

        $client->close();
        $http->close();
    }

    #[Test]
    public function validatesBaseUrlSchemeHostAndComponents(): void
    {
        $client = new QdrantClient('http://127.0.0.1:6333', null, null, null, true);

        try {
            $baseUrl = new ReflectionProperty(QdrantClient::class, 'baseUrl');
            $this->assertSame('http://127.0.0.1:6333', $baseUrl->getValue($client));
        } finally {
            $client->close();
        }

        $invalid = [
            'http://qdrant:6333',
            'ftp://qdrant:6333',
            'qdrant:6333',
            'https://user:pass@qdrant:6333',
            'https://qdrant:6333/?x=1',
            'https://qdrant:6333/#fragment',
            'https://',
            '',
        ];

        foreach ($invalid as $baseUrl) {
            try {
                new QdrantClient($baseUrl);
                $this->fail('Expected InvalidArgumentException for ' . $baseUrl);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function exceptionStoresStatusAndBody(): void
    {
        $error = new QdrantException('failed', 500, '{"status":"error"}');

        $this->assertSame('failed', $error->getMessage());
        $this->assertSame(500, $error->getStatusCode());
        $this->assertSame(500, $error->getCode());
        $this->assertSame('{"status":"error"}', $error->getResponseBody());
        $this->assertNull($error->getPrevious());

        $connection = new ConnectionException('offline', null, null, $error);
        $this->assertInstanceOf(QdrantException::class, $connection);
        $this->assertSame($error, $connection->getPrevious());
        $this->assertNull($connection->getStatusCode());
    }
}
