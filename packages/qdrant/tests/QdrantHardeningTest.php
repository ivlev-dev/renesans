<?php

declare(strict_types=1);

namespace Renesans\Qdrant\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Response;
use Renesans\Qdrant\Exception\QdrantException;
use Renesans\Qdrant\QdrantClient;

final class FakeHttpClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<ResponseInterface> */
    private array $responses;

    public function __construct(ResponseInterface ...$responses)
    {
        $this->responses = array_values($responses);
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        return array_shift($this->responses) ?? new Response(200, [], '{"result":[]}');
    }
}

final class QdrantHardeningTest extends TestCase
{
    private function fakeClient(ResponseInterface ...$responses): FakeHttpClient
    {
        return new FakeHttpClient(...$responses);
    }

    #[Test]
    public function debugInfoRedactsApiKeyAndHeaders(): void
    {
        $client = new QdrantClient('https://qdrant.example:6333', 'secret-api-key');
        $debug = $client->__debugInfo();

        self::assertSame('[redacted]', $debug['apiKey']);
        self::assertSame('[redacted]', $debug['headers']['api-key']);
        self::assertSame('[redacted]', $debug['jsonHeaders']['api-key']);
        self::assertStringNotContainsString('secret-api-key', var_export($debug, true));
        $client->close();
    }

    #[Test]
    public function ownedHttpClientDisablesRedirects(): void
    {
        $client = new QdrantClient('https://qdrant.example:6333');
        $property = new \ReflectionProperty(QdrantClient::class, 'http');
        $http = $property->getValue($client);
        self::assertFalse($http->getOptions()->followRedirects);
        self::assertSame(0, $http->getOptions()->maxRedirects);
        $client->close();
    }

    #[Test]
    public function upsertNormalizesPayloadNullInWrapperAndListForms(): void
    {
        $fake = $this->fakeClient(new Response(200, [], '{"result":{"status":"ok"}}'), new Response(200, [], '{"result":{"status":"ok"}}'));
        $client = new QdrantClient('https://qdrant.example:6333', null, $fake);

        $client->upsert('docs', ['points' => [['id' => 1, 'vector' => [1.0], 'payload' => null]]]);
        $client->upsert('docs', [['id' => 2, 'vector' => [1.0], 'payload' => null]]);

        $first = json_decode((string) $fake->requests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $second = json_decode((string) $fake->requests[1]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($first);
        self::assertIsArray($second);
        self::assertArrayNotHasKey('payload', $first['points'][0]);
        self::assertArrayNotHasKey('payload', $second['points'][0]);
    }

    #[Test]
    public function optionsCannotOverrideProtectedQueryFields(): void
    {
        $fake = $this->fakeClient(new Response(200, [], '{"result":[]}'), new Response(200, [], '{"result":[]}'));
        $client = new QdrantClient('https://qdrant.example:6333', null, $fake);

        $client->retrieve('docs', [1, 2], ['ids' => [9], 'with_vector' => false]);
        $client->search('docs', [1.0], 1, [], ['limit' => 99, 'vector' => [9.0]]);

        $retrieveBody = json_decode((string) $fake->requests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $searchBody = json_decode((string) $fake->requests[1]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($retrieveBody);
        self::assertIsArray($searchBody);
        self::assertSame([1, 2], $retrieveBody['ids']);
        self::assertFalse($retrieveBody['with_vector']);
        self::assertSame(1, $searchBody['limit']);
        self::assertEquals([1.0], $searchBody['vector']);
    }

    #[Test]
    public function errorResponseBodyIsTruncated(): void
    {
        $fake = $this->fakeClient(new Response(500, [], str_repeat('x', 2000)));
        $client = new QdrantClient('https://qdrant.example:6333', null, $fake);

        try {
            $client->listCollections();
            self::fail('Expected QdrantException');
        } catch (QdrantException $error) {
            self::assertSame(500, $error->getStatusCode());
            $body = (string) $error->getResponseBody();
            self::assertSame(512, strlen($body));
            self::assertStringEndsWith('...', $body);
            self::assertLessThan(600, strlen($error->getMessage()));
        }
    }
}
