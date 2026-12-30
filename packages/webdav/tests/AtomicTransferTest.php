<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Uri;
use Renesans\WebDav\DavResource;
use Renesans\WebDav\DavServer;
use Renesans\WebDav\InMemoryPropertyStore;
use Renesans\WebDav\Tests\Support\AtomicFaultyDavBackend;
use Renesans\WebDav\Tests\Support\InMemoryDavBackend;
use RuntimeException;

final class AtomicTransferTest extends TestCase
{
    #[Test]
    public function copyOverwriteUsesAtomicReplaceWithoutBackupMove(): void
    {
        $inner = new InMemoryDavBackend();
        $inner->seedFile('/source.txt', 'new');
        $inner->seedFile('/dest.txt', 'old');
        $backend = new AtomicFaultyDavBackend($inner);
        $server = new DavServer($backend);

        $response = $server->handle($this->request('COPY', '/source.txt', ['Destination' => '/dest.txt']));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('new', (string) $inner->read('/dest.txt'));
        $this->assertSame('new', (string) $inner->read('/source.txt'));
        $this->assertSame(1, $backend->replaceCalls);
        $this->assertSame(0, $backend->moveCalls);
        $this->assertSame(['/dest.txt', '/source.txt'], $this->rootPaths($inner));
    }

    #[Test]
    public function atomicCopyReplaceFailureKeepsDestinationAndCleansStaging(): void
    {
        $inner = new InMemoryDavBackend();
        $inner->seedFile('/source.txt', 'new');
        $inner->seedFile('/dest.txt', 'old');
        $backend = new AtomicFaultyDavBackend($inner);
        $backend->beforeReplace = static function (string $source, string $destination): void {
            throw new RuntimeException('replace failed');
        };
        $server = new DavServer($backend);

        $response = $server->handle($this->request('COPY', '/source.txt', ['Destination' => '/dest.txt']));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('new', (string) $inner->read('/source.txt'));
        $this->assertSame('old', (string) $inner->read('/dest.txt'));
        $this->assertSame(1, $backend->replaceCalls);
        $this->assertSame(0, $backend->moveCalls);
        $this->assertSame(['/dest.txt', '/source.txt'], $this->rootPaths($inner));
    }

    #[Test]
    public function moveOverwriteUsesAtomicReplace(): void
    {
        $inner = new InMemoryDavBackend();
        $inner->seedFile('/source.txt', 'new');
        $inner->seedFile('/dest.txt', 'old');
        $backend = new AtomicFaultyDavBackend($inner);
        $server = new DavServer($backend);

        $response = $server->handle($this->request('MOVE', '/source.txt', ['Destination' => '/dest.txt']));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertNull($inner->stat('/source.txt'));
        $this->assertSame('new', (string) $inner->read('/dest.txt'));
        $this->assertSame(1, $backend->replaceCalls);
        $this->assertSame(0, $backend->moveCalls);
        $this->assertSame(['/dest.txt'], $this->rootPaths($inner));
    }

    #[Test]
    public function atomicMoveDeleteFailureRestoresSourceAndKeepsDestination(): void
    {
        $inner = new InMemoryDavBackend();
        $inner->seedFile('/source.txt', 'new');
        $inner->seedFile('/dest.txt', 'old');
        $backend = new AtomicFaultyDavBackend($inner);
        $failed = false;
        $backend->beforeDelete = static function (string $path, string $unused) use (&$failed, $inner): void {
            if ($path === '/source.txt' && !$failed) {
                $failed = true;
                $inner->delete('/source.txt');
                throw new RuntimeException('delete failed');
            }
        };
        $server = new DavServer($backend);

        $response = $server->handle($this->request('MOVE', '/source.txt', ['Destination' => '/dest.txt']));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('new', (string) $inner->read('/source.txt'));
        $this->assertSame('old', (string) $inner->read('/dest.txt'));
        $this->assertSame(2, $backend->replaceCalls);
        $this->assertSame(['/dest.txt', '/source.txt'], $this->rootPaths($inner));
    }

    #[Test]
    public function atomicMoveReplaceFailureRestoresSourceAndKeepsDestination(): void
    {
        $inner = new InMemoryDavBackend();
        $inner->seedFile('/source.txt', 'new');
        $inner->seedFile('/dest.txt', 'old');
        $backend = new AtomicFaultyDavBackend($inner);
        $backend->beforeReplace = static function (string $source, string $destination): void {
            throw new RuntimeException('replace failed');
        };
        $server = new DavServer($backend);

        $response = $server->handle($this->request('MOVE', '/source.txt', ['Destination' => '/dest.txt']));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('new', (string) $inner->read('/source.txt'));
        $this->assertSame('old', (string) $inner->read('/dest.txt'));
        $this->assertSame(1, $backend->replaceCalls);
        $this->assertSame(['/dest.txt', '/source.txt'], $this->rootPaths($inner));
    }

    #[Test]
    public function atomicCopyOverwriteRemovesDestinationPropertiesAndLocks(): void
    {
        $inner = new InMemoryDavBackend();
        $inner->seedFile('/source.txt', 'new');
        $inner->seedFile('/dest.txt', 'old');
        $properties = new InMemoryPropertyStore();
        $server = new DavServer($inner, $properties);
        $set = '<d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:test">'
            . '<d:set><d:prop><x:title>old</x:title></d:prop></d:set></d:propertyupdate>';
        $server->handle($this->request('PROPPATCH', '/dest.txt', [], $set));
        $lockBody = '<d:lockinfo xmlns:d="DAV:"><d:lockscope><d:exclusive/></d:lockscope>'
            . '<d:locktype><d:write/></d:locktype></d:lockinfo>';
        $lock = $server->handle($this->request('LOCK', '/dest.txt', [], $lockBody));
        $token = \trim($lock->getHeaderLine('Lock-Token'), '<>');

        $response = $server->handle($this->request(
            'COPY',
            '/source.txt',
            ['Destination' => '/dest.txt', 'If' => '</dest.txt> (<' . $token . '>)'],
        ));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('new', (string) $inner->read('/dest.txt'));
        $this->assertSame([], $properties->get('/dest.txt'));
        $this->assertStringNotContainsString($token, (string) $server->handle($this->request('PROPFIND', '/dest.txt', ['Depth' => '0']))->getBody());
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(
        string $method,
        string $uri,
        array $headers = [],
        string $body = '',
    ): ServerRequestInterface {
        return new ServerRequest($method, new Uri($uri), ['Host' => 'localhost'] + $headers, $body);
    }

    /**
     * @return list<string>
     */
    private function rootPaths(InMemoryDavBackend $backend): array
    {
        $paths = \array_map(
            static fn (DavResource $resource): string => $resource->path,
            $backend->list('/'),
        );
        \sort($paths);

        return $paths;
    }
}
