<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Uri;
use Renesans\WebDav\DavServer;
use Renesans\WebDav\DavServerOptions;
use Renesans\WebDav\Lock;
use Renesans\WebDav\LockManager;
use Renesans\WebDav\LockScope;
use Renesans\WebDav\Tests\Support\CountingLockStore;
use Renesans\WebDav\Tests\Support\CountingPropertyStore;
use Renesans\WebDav\Tests\Support\InMemoryDavBackend;

final class DavServerPerformanceTest extends TestCase
{
    #[Test]
    public function propfindDepthInfinityLargeTreeUsesSingleLockSnapshot(): void
    {
        $backend = new InMemoryDavBackend();
        $backend->seedCollection('/big');

        for ($i = 0; $i < 130; $i++) {
            $backend->seedFile('/big/d' . ($i % 5) . '/file-' . $i . '.txt', 'payload-' . $i);
        }

        $lockStore = new CountingLockStore();
        $manager = new LockManager($lockStore);
        $deep = $manager->create('/big/d0', LockScope::Shared, Lock::DEPTH_INFINITY, '');
        $exact = $manager->create('/big/d1/file-1.txt', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $lockStore->reset();
        $propertyStore = new CountingPropertyStore();
        $server = new DavServer(
            $backend,
            $propertyStore,
            $lockStore,
            new DavServerOptions(allowInfinitePropfind: true),
        );

        $response = $server->handle($this->request('PROPFIND', '/big', ['Depth' => 'infinity']));

        $this->assertSame(207, $response->getStatusCode());
        $xpath = $this->xpath((string) $response->getBody());
        $responses = $xpath->query('//d:response');
        $this->assertNotFalse($responses);
        $this->assertCount(136, $responses);
        $this->assertSame(1, $lockStore->allCalls);
        $this->assertSame(136, $propertyStore->getCalls);
        $this->assertSame([1], \array_values(\array_unique($propertyStore->getCallsByPath)));

        $body = (string) $response->getBody();
        $this->assertStringContainsString($deep->token, $body);
        $this->assertStringContainsString($exact->token, $body);
    }

    #[Test]
    public function propfindDepthOneLargeCollectionDoesNotRescanLocksPerProperty(): void
    {
        $backend = new InMemoryDavBackend();
        $backend->seedCollection('/many');

        for ($i = 0; $i < 150; $i++) {
            $backend->seedFile('/many/file-' . $i . '.txt', 'x');
        }

        $lockStore = new CountingLockStore();
        $manager = new LockManager($lockStore);
        $lock = $manager->create('/many/file-7.txt', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $lockStore->reset();
        $propertyStore = new CountingPropertyStore();
        $server = new DavServer($backend, $propertyStore, $lockStore);

        $response = $server->handle($this->request('PROPFIND', '/many', ['Depth' => '1']));

        $this->assertSame(207, $response->getStatusCode());
        $xpath = $this->xpath((string) $response->getBody());
        $responses = $xpath->query('//d:response');
        $this->assertNotFalse($responses);
        $this->assertCount(151, $responses);
        $this->assertSame(1, $lockStore->allCalls);
        $this->assertSame(151, $propertyStore->getCalls);
        $this->assertSame([1], \array_values(\array_unique($propertyStore->getCallsByPath)));
        $this->assertStringContainsString($lock->token, (string) $response->getBody());
    }

    #[Test]
    public function lockAndUnlockUpdateSnapshotAndLockUsesSingleStoreScan(): void
    {
        $backend = new InMemoryDavBackend();
        $backend->seedFile('/locked.txt', 'data');
        $lockStore = new CountingLockStore();
        $server = new DavServer($backend, null, $lockStore);
        $lockBody = '<d:lockinfo xmlns:d="DAV:"><d:lockscope><d:exclusive/></d:lockscope>'
            . '<d:locktype><d:write/></d:locktype></d:lockinfo>';

        $lockResponse = $server->handle($this->request('LOCK', '/locked.txt', [], $lockBody));
        $this->assertSame(200, $lockResponse->getStatusCode());
        $this->assertSame(1, $lockStore->allCalls);
        $token = \trim($lockResponse->getHeaderLine('Lock-Token'), '<>');

        $lockStore->reset();
        $propfind = $server->handle($this->request('PROPFIND', '/locked.txt', ['Depth' => '0']));
        $this->assertStringContainsString($token, (string) $propfind->getBody());
        $this->assertSame(1, $lockStore->allCalls);

        $lockStore->reset();
        $unlock = $server->handle($this->request('UNLOCK', '/locked.txt', ['Lock-Token' => '<' . $token . '>']));
        $this->assertSame(204, $unlock->getStatusCode());
        $this->assertSame(0, $lockStore->allCalls);

        $propfindAfter = $server->handle($this->request('PROPFIND', '/locked.txt', ['Depth' => '0']));
        $this->assertStringNotContainsString($token, (string) $propfindAfter->getBody());
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(string $method, string $uri, array $headers = [], string $body = ''): ServerRequestInterface
    {
        return new ServerRequest($method, new Uri($uri), ['Host' => 'localhost'] + $headers, $body);
    }

    private function xpath(string $xml): DOMXPath
    {
        $document = new DOMDocument();
        $previous = \libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml);
        \libxml_clear_errors();
        \libxml_use_internal_errors($previous);
        $this->assertTrue($loaded, 'Response body must be valid XML: ' . $xml);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('d', 'DAV:');

        return $xpath;
    }
}
