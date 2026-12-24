<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Uri;
use Renesans\WebDav\DavBackendInterface;
use Renesans\WebDav\DavResource;
use Renesans\WebDav\DavServer;
use Renesans\WebDav\DavServerOptions;
use Renesans\WebDav\Exceptions\ConflictException;
use Renesans\WebDav\InMemoryLockStore;
use Renesans\WebDav\InMemoryPropertyStore;
use Renesans\WebDav\Tests\Support\FaultyDavBackend;
use Renesans\WebDav\Tests\Support\InMemoryDavBackend;
use RuntimeException;

final class DavServerTest extends TestCase
{
    private InMemoryDavBackend $backend;

    private InMemoryPropertyStore $properties;

    private InMemoryLockStore $locks;

    private DavServer $server;

    protected function setUp(): void
    {
        $this->backend = new InMemoryDavBackend();
        $this->properties = new InMemoryPropertyStore();
        $this->locks = new InMemoryLockStore();
        $this->server = new DavServer($this->backend, $this->properties, $this->locks);
    }

    public function testOptionsAdvertisesClassTwoCapabilities(): void
    {
        $response = $this->handle('OPTIONS', '/');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('1, 2', $response->getHeaderLine('DAV'));
        $this->assertStringContainsString('PROPFIND', $response->getHeaderLine('Allow'));
        $this->assertStringContainsString('LOCK', $response->getHeaderLine('Allow'));
    }

    public function testPropfindDepthOneReturnsCollectionAndChildren(): void
    {
        $this->backend->seedFile('/hello.txt', 'hello');
        $this->backend->seedCollection('/folder');

        $response = $this->handle('PROPFIND', '/', ['Depth' => '1']);
        $this->assertSame(207, $response->getStatusCode());
        $this->assertStringContainsString('application/xml', $response->getHeaderLine('Content-Type'));

        $xpath = $this->xpath($response);
        $hrefs = $this->xpathValues($xpath, '//d:response/d:href');
        $this->assertContains('/', $hrefs);
        $this->assertContains('/hello.txt', $hrefs);
        $this->assertContains('/folder', $hrefs);

        $this->assertSame('collection', $this->responseProperty($xpath, '/folder', 'resourcetype', true));
        $this->assertSame('5', $this->responseProperty($xpath, '/hello.txt', 'getcontentlength'));
    }

    public function testPropfindExplicitPropertiesAndMissingProperty(): void
    {
        $this->backend->seedFile('/hello.txt', 'abc');
        $body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:x="urn:test">'
            . '<d:prop><d:getcontentlength/><d:getetag/><x:unknown/></d:prop></d:propfind>';

        $response = $this->handle('PROPFIND', '/hello.txt', ['Depth' => '0'], $body);
        $this->assertSame(207, $response->getStatusCode());

        $xpath = $this->xpath($response);
        $found = $this->xpathLocalNames($xpath, '//d:propstat[d:status[contains(., "200")]]/d:prop/*');
        $missing = $this->xpathLocalNames($xpath, '//d:propstat[d:status[contains(., "404")]]/d:prop/*');
        $this->assertContains('getcontentlength', $found);
        $this->assertContains('getetag', $found);
        $this->assertContains('unknown', $missing);
    }

    public function testPropfindPropnameReturnsEmptyValues(): void
    {
        $this->backend->seedFile('/hello.txt', 'abc');
        $body = '<d:propfind xmlns:d="DAV:"><d:propname/></d:propfind>';
        $response = $this->handle('PROPFIND', '/hello.txt', ['Depth' => '0'], $body);

        $this->assertSame(207, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $this->assertSame('', $this->responseProperty($xpath, '/hello.txt', 'getcontentlength'));
    }

    public function testPropfindInfiniteDepthIsRejectedByDefaultAndAllowedByOption(): void
    {
        $this->backend->seedFile('/folder/child.txt', 'data');

        $response = $this->handle('PROPFIND', '/', ['Depth' => 'infinity']);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('propfind-finite-depth', (string) $response->getBody());

        $server = new DavServer(
            $this->backend,
            $this->properties,
            $this->locks,
            new DavServerOptions(allowInfinitePropfind: true),
        );
        $response = $server->handle($this->request('PROPFIND', '/', ['Depth' => 'infinity']));
        $this->assertSame(207, $response->getStatusCode());
        $this->assertContains('/folder/child.txt', $this->xpathValues($this->xpath($response), '//d:response/d:href'));
    }

    public function testPropfindMissingResourceReturns404(): void
    {
        $this->assertSame(404, $this->handle('PROPFIND', '/missing', ['Depth' => '0'])->getStatusCode());
    }

    public function testProppatchStoresDeadPropertiesAndReturnsInPropfind(): void
    {
        $this->backend->seedFile('/doc.txt', 'data');
        $update = '<?xml version="1.0"?><d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:test">'
            . '<d:set><d:prop><x:author>Jane &amp; Co</x:author></d:prop></d:set></d:propertyupdate>';

        $response = $this->handle('PROPPATCH', '/doc.txt', [], $update);
        $this->assertSame(207, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $this->assertSame('200', $this->statusForProperty($xpath, 'author'));

        $propfind = $this->handle('PROPFIND', '/doc.txt', ['Depth' => '0']);
        $propfindXpath = $this->xpath($propfind);
        $this->assertSame('Jane & Co', $this->responseProperty($propfindXpath, '/doc.txt', 'author'));
        $this->assertSame('urn:test', $this->responseProperty($propfindXpath, '/doc.txt', 'author', false, true));
    }

    public function testProppatchProtectedPropertyIsAtomicAndForbidden(): void
    {
        $this->backend->seedFile('/doc.txt', 'data');
        $update = '<d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:test">'
            . '<d:set><d:prop><d:getetag>fake</d:getetag><x:title>new</x:title></d:prop></d:set></d:propertyupdate>';

        $response = $this->handle('PROPPATCH', '/doc.txt', [], $update);
        $this->assertSame(207, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $this->assertSame('403', $this->statusForProperty($xpath, 'getetag'));
        $this->assertSame('424', $this->statusForProperty($xpath, 'title'));
        $this->assertSame([], $this->properties->get('/doc.txt'));
    }

    public function testProppatchRemoveProperty(): void
    {
        $this->backend->seedFile('/doc.txt', 'data');
        $set = '<d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:test">'
            . '<d:set><d:prop><x:title>old</x:title></d:prop></d:set></d:propertyupdate>';
        $this->handle('PROPPATCH', '/doc.txt', [], $set);
        $remove = '<d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:test">'
            . '<d:remove><d:prop><x:title/></d:prop></d:remove></d:propertyupdate>';

        $response = $this->handle('PROPPATCH', '/doc.txt', [], $remove);
        $this->assertSame(207, $response->getStatusCode());
        $this->assertSame([], $this->properties->get('/doc.txt'));
    }

    public function testMkcolCreatesCollectionAndValidatesBodyAndParent(): void
    {
        $this->assertSame(201, $this->handle('MKCOL', '/new')->getStatusCode());
        $this->assertSame(405, $this->handle('MKCOL', '/new')->getStatusCode());
        $this->assertSame(409, $this->handle('MKCOL', '/missing/child')->getStatusCode());
        $this->assertSame(415, $this->handle('MKCOL', '/other', [], '<x/>')->getStatusCode());
    }

    public function testPutGetAndHead(): void
    {
        $response = $this->handle('PUT', '/file.txt', ['Content-Type' => 'text/plain'], 'hello');
        $this->assertSame(201, $response->getStatusCode());
        $this->assertNotSame('', $response->getHeaderLine('ETag'));

        $replace = $this->handle('PUT', '/file.txt', [], 'world');
        $this->assertSame(204, $replace->getStatusCode());

        $get = $this->handle('GET', '/file.txt');
        $this->assertSame(200, $get->getStatusCode());
        $this->assertSame('world', (string) $get->getBody());
        $this->assertSame('5', $get->getHeaderLine('Content-Length'));

        $head = $this->handle('HEAD', '/file.txt');
        $this->assertSame(200, $head->getStatusCode());
        $this->assertSame('', (string) $head->getBody());
        $this->assertSame($get->getHeaderLine('ETag'), $head->getHeaderLine('ETag'));

        $notModified = $this->handle('GET', '/file.txt', ['If-None-Match' => $get->getHeaderLine('ETag')]);
        $this->assertSame(304, $notModified->getStatusCode());
        $this->assertSame(405, $this->handle('GET', '/')->getStatusCode());
        $this->assertSame(409, $this->handle('PUT', '/missing/file.txt', [], 'x')->getStatusCode());
        $this->assertSame(405, $this->handle('PUT', '/', [], 'x')->getStatusCode());
    }

    public function testGetMissingResourceReturns404(): void
    {
        $this->assertSame(404, $this->handle('GET', '/missing.txt')->getStatusCode());
        $this->assertSame(404, $this->handle('HEAD', '/missing.txt')->getStatusCode());
    }

    public function testDeleteRemovesCollectionTreeAndProperties(): void
    {
        $this->backend->seedFile('/folder/child.txt', 'data');
        $this->properties->set('/folder/child.txt', []);
        $this->handle('PROPPATCH', '/folder/child.txt', [], '<d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:test">'
            . '<d:set><d:prop><x:title>child</x:title></d:prop></d:set></d:propertyupdate>');

        $response = $this->handle('DELETE', '/folder');
        $this->assertSame(204, $response->getStatusCode());
        $this->assertNull($this->backend->stat('/folder'));
        $this->assertNull($this->backend->stat('/folder/child.txt'));
        $this->assertSame([], $this->properties->get('/folder/child.txt'));
        $this->assertSame(404, $this->handle('DELETE', '/folder')->getStatusCode());
    }

    public function testCopyFileAndOverwriteSemantics(): void
    {
        $this->backend->seedFile('/source.txt', 'source');
        $this->backend->seedFile('/existing.txt', 'old');

        $response = $this->handle('COPY', '/source.txt', ['Destination' => '/copy.txt']);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('source', (string) $this->backend->read('/copy.txt'));

        $overwriteForbidden = $this->handle('COPY', '/source.txt', [
            'Destination' => '/existing.txt',
            'Overwrite' => 'F',
        ]);
        $this->assertSame(412, $overwriteForbidden->getStatusCode());
        $this->assertSame('old', (string) $this->backend->read('/existing.txt'));

        $overwrite = $this->handle('COPY', '/source.txt', ['Destination' => '/existing.txt']);
        $this->assertSame(204, $overwrite->getStatusCode());
        $this->assertSame('source', (string) $this->backend->read('/existing.txt'));
        $this->assertSame(409, $this->handle('COPY', '/source.txt', ['Destination' => '/missing/a.txt'])->getStatusCode());
        $this->assertSame(403, $this->handle('COPY', '/source.txt', ['Destination' => '/source.txt'])->getStatusCode());
    }

    public function testCopyCollectionDeepAndShallowWithProperties(): void
    {
        $this->backend->seedFile('/dir/a.txt', 'a');
        $this->backend->seedFile('/dir/sub/b.txt', 'b');
        $this->handle('PROPPATCH', '/dir', [], '<d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:test">'
            . '<d:set><d:prop><x:title>root</x:title></d:prop></d:set></d:propertyupdate>');
        $this->handle('PROPPATCH', '/dir/a.txt', [], '<d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:test">'
            . '<d:set><d:prop><x:title>file</x:title></d:prop></d:set></d:propertyupdate>');

        $deep = $this->handle('COPY', '/dir', ['Destination' => '/copy', 'Depth' => 'infinity']);
        $this->assertSame(201, $deep->getStatusCode());
        $this->assertSame('b', (string) $this->backend->read('/copy/sub/b.txt'));
        $this->assertSame('root', $this->properties->get('/copy')[0]->xmlValue);
        $this->assertSame('file', $this->properties->get('/copy/a.txt')[0]->xmlValue);

        $shallow = $this->handle('COPY', '/dir', ['Destination' => '/shallow', 'Depth' => '0']);
        $this->assertSame(201, $shallow->getStatusCode());
        $this->assertNotNull($this->backend->stat('/shallow'));
        $this->assertNull($this->backend->stat('/shallow/a.txt'));
        $this->assertSame('root', $this->properties->get('/shallow')[0]->xmlValue);

        $inside = $this->handle('COPY', '/dir', ['Destination' => '/dir/inside']);
        $this->assertSame(403, $inside->getStatusCode());
    }

    public function testCopyFailureKeepsDestinationAndSource(): void
    {
        $inner = new InMemoryDavBackend();
        $inner->seedFile('/source.txt', 'new');
        $inner->seedFile('/dest.txt', 'old');
        $backend = new FaultyDavBackend($inner);
        $backend->beforeCopy = static function (string $source, string $destination): void {
            throw new RuntimeException('copy failed');
        };
        $server = new DavServer($backend);

        $response = $server->handle($this->request('COPY', '/source.txt', ['Destination' => '/dest.txt']));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('new', (string) $inner->read('/source.txt'));
        $this->assertSame('old', (string) $inner->read('/dest.txt'));
        $this->assertSame(['/dest.txt', '/source.txt'], $this->rootPaths($inner));
    }

    public function testMoveFailureKeepsDestinationAndSource(): void
    {
        $inner = new InMemoryDavBackend();
        $inner->seedFile('/source.txt', 'new');
        $inner->seedFile('/dest.txt', 'old');
        $backend = new FaultyDavBackend($inner);
        $failed = false;
        $backend->beforeMove = static function (string $source, string $destination) use (&$failed): void {
            if ($destination === '/dest.txt' && !$failed) {
                $failed = true;
                throw new RuntimeException('move failed');
            }
        };
        $server = new DavServer($backend);

        $response = $server->handle($this->request('MOVE', '/source.txt', ['Destination' => '/dest.txt']));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('new', (string) $inner->read('/source.txt'));
        $this->assertSame('old', (string) $inner->read('/dest.txt'));
        $this->assertSame(['/dest.txt', '/source.txt'], $this->rootPaths($inner));
    }

    public function testMovePartialSourceDeleteFailureRestoresSourceAndDestination(): void
    {
        $inner = new InMemoryDavBackend();
        $inner->seedFile('/dir/a.txt', 'a');
        $inner->seedFile('/dir/b.txt', 'b');
        $inner->seedFile('/dest/a.txt', 'old');
        $backend = new FaultyDavBackend($inner);
        $failed = false;
        $backend->beforeDelete = static function (string $path, string $unused) use (&$failed, $inner): void {
            if ($path === '/dir' && !$failed) {
                $failed = true;
                $inner->delete('/dir/b.txt');
                throw new RuntimeException('delete failed');
            }
        };
        $server = new DavServer($backend);

        $response = $server->handle($this->request('MOVE', '/dir', ['Destination' => '/dest']));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('a', (string) $inner->read('/dir/a.txt'));
        $this->assertSame('b', (string) $inner->read('/dir/b.txt'));
        $this->assertSame('old', (string) $inner->read('/dest/a.txt'));
        $this->assertSame(['/dest', '/dir'], $this->rootPaths($inner));
    }

    public function testMoveFileAndCollectionWithProperties(): void
    {
        $this->backend->seedFile('/dir/a.txt', 'a');
        $this->handle('PROPPATCH', '/dir/a.txt', [], '<d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:test">'
            . '<d:set><d:prop><x:title>a</x:title></d:prop></d:set></d:propertyupdate>');

        $response = $this->handle('MOVE', '/dir', ['Destination' => '/moved']);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertNull($this->backend->stat('/dir'));
        $this->assertNotNull($this->backend->stat('/moved/a.txt'));
        $this->assertSame([], $this->properties->get('/dir/a.txt'));
        $this->assertSame('a', $this->properties->get('/moved/a.txt')[0]->xmlValue);

        $this->assertSame(400, $this->handle('MOVE', '/moved', ['Destination' => '/moved2', 'Depth' => '0'])->getStatusCode());
        $this->assertSame(403, $this->handle('MOVE', '/moved', ['Destination' => '/moved/inside'])->getStatusCode());
    }

    public function testLockPreventsWriteWithoutTokenAndUnlockRestoresAccess(): void
    {
        $this->backend->seedFile('/locked.txt', 'data');
        $lockBody = '<d:lockinfo xmlns:d="DAV:"><d:lockscope><d:exclusive/></d:lockscope>'
            . '<d:locktype><d:write/></d:locktype><d:owner><d:href>tester</d:href></d:owner></d:lockinfo>';

        $lockResponse = $this->handle('LOCK', '/locked.txt', ['Timeout' => 'Second-600'], $lockBody);
        $this->assertSame(200, $lockResponse->getStatusCode());
        $lockToken = \trim($lockResponse->getHeaderLine('Lock-Token'), '<>');
        $this->assertStringStartsWith('opaquelocktoken:', $lockToken);
        $this->assertSame('Second-600', $lockResponse->getHeaderLine('Timeout'));
        $this->assertStringContainsString('lockdiscovery', (string) $lockResponse->getBody());

        $secondLock = $this->handle('LOCK', '/locked.txt', [], $lockBody);
        $this->assertSame(423, $secondLock->getStatusCode());
        $this->assertStringContainsString('no-conflicting-lock', (string) $secondLock->getBody());

        $deniedPut = $this->handle('PUT', '/locked.txt', [], 'changed');
        $this->assertSame(423, $deniedPut->getStatusCode());
        $this->assertStringContainsString('lock-token-submitted', (string) $deniedPut->getBody());

        $allowedPut = $this->handle('PUT', '/locked.txt', ['If' => '(<' . $lockToken . '>)'], 'changed');
        $this->assertSame(204, $allowedPut->getStatusCode());
        $this->assertSame('changed', (string) $this->backend->read('/locked.txt'));

        $deniedDelete = $this->handle('DELETE', '/locked.txt');
        $this->assertSame(423, $deniedDelete->getStatusCode());

        $wrongUnlock = $this->handle('UNLOCK', '/locked.txt', ['Lock-Token' => '<opaquelocktoken:wrong>']);
        $this->assertSame(409, $wrongUnlock->getStatusCode());

        $unlock = $this->handle('UNLOCK', '/locked.txt', ['Lock-Token' => '<' . $lockToken . '>']);
        $this->assertSame(204, $unlock->getStatusCode());
        $this->assertSame(204, $this->handle('DELETE', '/locked.txt')->getStatusCode());
    }

    public function testSharedLocksAndLockRefresh(): void
    {
        $this->backend->seedFile('/shared.txt', 'data');
        $exclusiveBody = '<d:lockinfo xmlns:d="DAV:"><d:lockscope><d:exclusive/></d:lockscope>'
            . '<d:locktype><d:write/></d:locktype></d:lockinfo>';
        $sharedBody = '<d:lockinfo xmlns:d="DAV:"><d:lockscope><d:shared/></d:lockscope>'
            . '<d:locktype><d:write/></d:locktype></d:lockinfo>';

        $first = $this->handle('LOCK', '/shared.txt', [], $sharedBody);
        $second = $this->handle('LOCK', '/shared.txt', [], $sharedBody);
        $this->assertSame(200, $first->getStatusCode());
        $this->assertSame(200, $second->getStatusCode());
        $this->assertSame(423, $this->handle('LOCK', '/shared.txt', [], $exclusiveBody)->getStatusCode());
        $firstToken = \trim($first->getHeaderLine('Lock-Token'), '<>');

        $this->assertSame(204, $this->handle('PUT', '/shared.txt', ['If' => '(<' . $firstToken . '>)'], 'one')->getStatusCode());

        $refresh = $this->handle('LOCK', '/shared.txt', [
            'If' => '(<' . $firstToken . '>)',
            'Timeout' => 'Second-120',
        ]);
        $this->assertSame(200, $refresh->getStatusCode());
        $this->assertSame('Second-120', $refresh->getHeaderLine('Timeout'));
    }

    public function testCollectionLockWithDepthInfinityProtectsChildren(): void
    {
        $this->backend->seedCollection('/docs');
        $this->backend->seedFile('/docs/a.txt', 'a');
        $body = '<d:lockinfo xmlns:d="DAV:"><d:lockscope><d:exclusive/></d:lockscope>'
            . '<d:locktype><d:write/></d:locktype></d:lockinfo>';

        $lock = $this->handle('LOCK', '/docs', ['Depth' => 'infinity'], $body);
        $this->assertSame(200, $lock->getStatusCode());
        $token = \trim($lock->getHeaderLine('Lock-Token'), '<>');

        $this->assertSame(423, $this->handle('PUT', '/docs/a.txt', [], 'new')->getStatusCode());
        $this->assertSame(204, $this->handle('PUT', '/docs/a.txt', ['If' => '(<' . $token . '>)'], 'new')->getStatusCode());
        $this->assertSame(423, $this->handle('DELETE', '/docs')->getStatusCode());
        $this->assertSame(204, $this->handle('DELETE', '/docs', ['If' => '(<' . $token . '>)'])->getStatusCode());
    }

    public function testLockNullResourceIsCreatedOnLock(): void
    {
        $body = '<d:lockinfo xmlns:d="DAV:"><d:lockscope><d:exclusive/></d:lockscope>'
            . '<d:locktype><d:write/></d:locktype></d:lockinfo>';

        $response = $this->handle('LOCK', '/new.txt', [], $body);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($this->backend->stat('/new.txt'));
    }

    public function testIfHeaderConditionsWithEtag(): void
    {
        $this->backend->seedFile('/etag.txt', 'data');
        $resource = $this->backend->stat('/etag.txt');
        $this->assertNotNull($resource);
        $etag = (string) $resource->getQuotedEtag();

        $mismatch = $this->handle('PUT', '/etag.txt', ['If' => '(["wrong"])'], 'new');
        $this->assertSame(412, $mismatch->getStatusCode());

        $match = $this->handle('PUT', '/etag.txt', ['If' => '([' . $etag . '])'], 'new');
        $this->assertSame(204, $match->getStatusCode());
    }

    public function testIfHeaderTaggedDestinationCondition(): void
    {
        $this->backend->seedFile('/source.txt', 'source');
        $this->backend->seedFile('/dest.txt', 'dest');
        $dest = $this->backend->stat('/dest.txt');
        $this->assertNotNull($dest);
        $etag = (string) $dest->getQuotedEtag();

        $invalid = $this->handle('COPY', '/source.txt', [
            'Destination' => '/dest.txt',
            'If' => '</dest.txt> (["wrong"])',
        ]);
        $this->assertSame(412, $invalid->getStatusCode());

        $valid = $this->handle('COPY', '/source.txt', [
            'Destination' => '/dest.txt',
            'If' => '</dest.txt> ([' . $etag . '])',
        ]);
        $this->assertSame(204, $valid->getStatusCode());
    }

    public function testBasePathMountingAndHrefs(): void
    {
        $this->backend->seedFile('/hello.txt', 'hello');
        $server = new DavServer(
            $this->backend,
            $this->properties,
            $this->locks,
            new DavServerOptions(basePath: '/dav'),
        );

        $response = $server->handle($this->request('PROPFIND', '/dav/', ['Depth' => '1']));
        $this->assertSame(207, $response->getStatusCode());
        $hrefs = $this->xpathValues($this->xpath($response), '//d:response/d:href');
        $this->assertContains('/dav', $hrefs);
        $this->assertContains('/dav/hello.txt', $hrefs);

        $outside = $server->handle($this->request('PROPFIND', '/other/hello.txt', ['Depth' => '0']));
        $this->assertSame(400, $outside->getStatusCode());

        $copy = $server->handle($this->request('COPY', '/dav/hello.txt', ['Destination' => '/dav/copy.txt']));
        $this->assertSame(201, $copy->getStatusCode());
        $this->assertNotNull($this->backend->stat('/copy.txt'));
    }

    public function testPathTraversalIsRejected(): void
    {
        $response = $this->handle('GET', '/%2e%2e/secret.txt');
        $this->assertSame(403, $response->getStatusCode());
    }

    public function testBackendResolverPerRequestAndExceptionMapping(): void
    {
        $other = new InMemoryDavBackend();
        $other->seedFile('/tenant.txt', 'tenant');
        $server = new DavServer(
            static fn (ServerRequestInterface $request): DavBackendInterface => $request->getUri()->getPath() === '/tenant.txt'
                ? $other
                : throw new ConflictException('no backend'),
        );

        $response = $server->handle($this->request('GET', '/tenant.txt'));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('tenant', (string) $response->getBody());

        $failed = $server->handle($this->request('GET', '/other.txt'));
        $this->assertSame(409, $failed->getStatusCode());
        $this->assertSame('no backend', (string) $failed->getBody());
    }

    public function testUnknownMethodReturns405WithAllowHeader(): void
    {
        $response = $this->handle('PATCH', '/file.txt');
        $this->assertSame(405, $response->getStatusCode());
        $this->assertStringContainsString('PROPFIND', $response->getHeaderLine('Allow'));
    }

    public function testMalformedXmlReturns400(): void
    {
        $this->assertSame(400, $this->handle('PROPFIND', '/', ['Depth' => '0'], '<broken')->getStatusCode());
        $this->backend->seedFile('/file.txt', 'x');
        $this->assertSame(400, $this->handle('PROPPATCH', '/file.txt', [], '<broken')->getStatusCode());
        $this->assertSame(400, $this->handle('PROPFIND', '/', ['Depth' => '2'])->getStatusCode());
    }

    /**
     * @param array<string, string> $headers
     */
    private function handle(
        string $method,
        string $uri,
        array $headers = [],
        string $body = '',
    ): ResponseInterface {
        return $this->server->handle($this->request($method, $uri, $headers, $body));
    }

    /**
     * @param array<string, string> $headers
     */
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

    private function xpath(ResponseInterface $response): DOMXPath
    {
        $document = new DOMDocument();
        $previous = \libxml_use_internal_errors(true);
        $loaded = $document->loadXML((string) $response->getBody());
        \libxml_clear_errors();
        \libxml_use_internal_errors($previous);
        $this->assertTrue($loaded, 'Response body must be valid XML: ' . (string) $response->getBody());
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('d', 'DAV:');

        return $xpath;
    }

    /**
     * @return list<string>
     */
    private function xpathLocalNames(DOMXPath $xpath, string $expression): array
    {
        $nodes = $xpath->query($expression);
        $this->assertNotFalse($nodes);
        $values = [];

        foreach ($nodes as $node) {
            $this->assertNotNull($node->localName);
            $values[] = $node->localName;
        }

        return $values;
    }

    /**
     * @return list<string>
     */
    private function xpathValues(DOMXPath $xpath, string $expression): array
    {
        $nodes = $xpath->query($expression);
        $this->assertNotFalse($nodes);
        $values = [];

        foreach ($nodes as $node) {
            $this->assertInstanceOf(\DOMNode::class, $node);
            $values[] = \trim($node->textContent);
        }

        return $values;
    }

    private function responseProperty(
        DOMXPath $xpath,
        string $href,
        string $localName,
        bool $resourcetype = false,
        bool $namespace = false,
    ): string {
        $query = '//d:response[d:href="' . $href . '"]//d:propstat[d:status[contains(., "200")]]/d:prop/*[local-name()="' . $localName . '"]';
        $nodes = $xpath->query($query);
        $this->assertNotFalse($nodes);
        $this->assertGreaterThan(0, $nodes->length, 'Property not found: ' . $localName);
        $node = $nodes->item(0);
        $this->assertInstanceOf(\DOMNode::class, $node);

        if ($resourcetype) {
            $children = $xpath->query('./*[local-name()="collection"]', $node);
            $this->assertNotFalse($children);
            $this->assertGreaterThan(0, $children->length);

            return 'collection';
        }

        if ($namespace) {
            return (string) $node->namespaceURI;
        }

        return \trim($node->textContent);
    }

    private function statusForProperty(DOMXPath $xpath, string $localName): string
    {
        $nodes = $xpath->query('//d:propstat[./d:prop/*[local-name()="' . $localName . '"]]/d:status');
        $this->assertNotFalse($nodes);
        $node = $nodes->item(0);
        $this->assertInstanceOf(\DOMNode::class, $node);

        if (\preg_match('/\s(\d{3})\s/', $node->textContent, $matches) !== 1) {
            return '';
        }

        return $matches[1];
    }
}
