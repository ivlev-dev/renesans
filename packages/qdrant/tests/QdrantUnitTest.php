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
        $client = new QdrantClient('http://example.test:6333///');

        try {
            $baseUrl = new ReflectionProperty(QdrantClient::class, 'baseUrl');
            $this->assertSame('http://example.test:6333', $baseUrl->getValue($client));
        } finally {
            $client->close();
        }
    }

    #[Test]
    public function closeDoesNotCloseInjectedClient(): void
    {
        $http = new \Renesans\Http\Client\HttpClient();
        $client = new QdrantClient('http://example.test:6333', null, $http);

        $owns = new ReflectionProperty(QdrantClient::class, 'ownsHttp');
        $this->assertFalse($owns->getValue($client));

        $baseUrl = new ReflectionProperty(QdrantClient::class, 'baseUrl');
        $this->assertSame('http://example.test:6333', $baseUrl->getValue($client));

        $client->close();
        $http->close();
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
