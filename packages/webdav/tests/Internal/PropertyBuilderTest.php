<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests\Internal;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebDav\DavProperty;
use Renesans\WebDav\DavResource;
use Renesans\WebDav\Internal\DavXml;
use Renesans\WebDav\Internal\LockIndex;
use Renesans\WebDav\Internal\PropertyBuilder;
use Renesans\WebDav\Lock;
use Renesans\WebDav\LockManager;
use Renesans\WebDav\LockScope;
use Renesans\WebDav\PropertyName;
use Renesans\WebDav\PropertyResult;
use Renesans\WebDav\PropfindResponse;
use Renesans\WebDav\PropfindRequest;
use Renesans\WebDav\ResourceType;
use Renesans\WebDav\Tests\Support\CountingLockStore;
use Renesans\WebDav\Tests\Support\CountingPropertyStore;

final class PropertyBuilderTest extends TestCase
{
    #[Test]
    public function allpropCachesDeadPropertiesLiveNamesAndLockSnapshotPerResource(): void
    {
        $propertyStore = new CountingPropertyStore();
        $propertyStore->seed('/a.txt', [new DavProperty(new PropertyName('urn:test', 'title'), 'A')]);
        $propertyStore->seed('/b.txt', [new DavProperty(new PropertyName('urn:test', 'title'), 'B')]);
        $lockStore = new CountingLockStore();
        $manager = new LockManager($lockStore);
        $manager->create('/a.txt', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $manager->create('/dir', LockScope::Shared, Lock::DEPTH_INFINITY, '');
        $propertyStore->reset();
        $lockStore->reset();

        $builder = new PropertyBuilder($propertyStore, new LockIndex($manager));
        $resourceA = $this->resource('/a.txt');
        $resourceB = $this->resource('/b.txt');
        $request = new PropfindRequest();

        [$properties] = $builder->build($resourceA, $request);
        $builder->build($resourceA, $request);
        [$propsB] = $builder->build($resourceB, $request);

        $this->assertSame(1, $propertyStore->getCallsByPath['/a.txt']);
        $this->assertSame(1, $propertyStore->getCallsByPath['/b.txt']);
        $this->assertSame(1, $lockStore->allCalls);

        $names = \array_map(static fn (DavProperty $property): string => $property->name->name, $properties);
        $namesB = \array_map(static fn (DavProperty $property): string => $property->name->name, $propsB);
        $this->assertContains('lockdiscovery', $names);
        $this->assertContains('title', $names);
        $this->assertContains('title', $namesB);
    }

    #[Test]
    public function propnameDoesNotBuildLiveValuesOrScanLocks(): void
    {
        $propertyStore = new CountingPropertyStore();
        $propertyStore->seed('/a.txt', [new DavProperty(new PropertyName('urn:test', 'title'), 'A')]);
        $lockStore = new CountingLockStore();
        $manager = new LockManager($lockStore);
        $manager->create('/a.txt', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $propertyStore->reset();
        $lockStore->reset();

        $builder = new PropertyBuilder($propertyStore, new LockIndex($manager));
        [$properties] = $builder->build(
            $this->resource('/a.txt'),
            new PropfindRequest(PropfindRequest::MODE_PROPNAME),
        );
        $byName = [];

        foreach ($properties as $property) {
            $byName[$property->name->name] = $property;
        }

        $this->assertArrayHasKey('getetag', $byName);
        $this->assertArrayHasKey('title', $byName);
        $this->assertSame('', $byName['getetag']->xmlValue);
        $this->assertSame('', $byName['title']->xmlValue);
        $this->assertSame(0, $lockStore->allCalls);
    }

    #[Test]
    public function explicitPropertyReturnsMissingForUnknownAndDeadForStored(): void
    {
        $propertyStore = new CountingPropertyStore();
        $propertyStore->seed('/a.txt', [new DavProperty(new PropertyName('urn:test', 'title'), 'A')]);
        $builder = new PropertyBuilder($propertyStore, new LockIndex(new LockManager(new CountingLockStore())));

        [$properties, $missing] = $builder->build($this->resource('/a.txt'), new PropfindRequest(
            PropfindRequest::MODE_PROP,
            [
                new PropertyName('DAV:', 'getetag'),
                new PropertyName('urn:test', 'title'),
                new PropertyName('urn:test', 'unknown'),
            ],
        ));

        $this->assertCount(2, $properties);
        $this->assertCount(1, $missing);
        $this->assertSame('unknown', $missing[0]->name);

        [$properties, $missing] = $builder->build($this->resource('/a.txt'), new PropfindRequest(
            PropfindRequest::MODE_PROP,
            [new PropertyName('DAV:', 'getcontentlength'), new PropertyName('urn:test', 'unknown')],
        ));

        $this->assertCount(1, $properties);
        $this->assertSame('getcontentlength', $properties[0]->name->name);
        $this->assertSame('urn:test', $missing[0]->namespace);
        $this->assertSame('unknown', $missing[0]->name);
    }

    private function resource(string $path): DavResource
    {
        return new DavResource(
            $path,
            ResourceType::File,
            10,
            'text/plain',
            'abc',
            new DateTimeImmutable('@1700000000'),
        );
    }

    #[Test]
    public function renderResponseMatchesDavXmlBuilderForAllModes(): void
    {
        $propertyStore = new CountingPropertyStore();
        $propertyStore->seed('/a.txt', [new DavProperty(new PropertyName('urn:test', 'title'), 'A')]);
        $lockStore = new CountingLockStore();
        $manager = new LockManager($lockStore);
        $manager->create('/a.txt', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $builder = new PropertyBuilder($propertyStore, new LockIndex($manager));
        $resource = $this->resource('/a.txt');
        $requests = [
            new PropfindRequest(),
            new PropfindRequest(PropfindRequest::MODE_PROPNAME),
            new PropfindRequest(PropfindRequest::MODE_PROP, [
                new PropertyName('DAV:', 'getetag'),
                new PropertyName('urn:test', 'title'),
                new PropertyName('urn:missing', 'none'),
            ]),
        ];

        foreach ($requests as $request) {
            $prefixes = [];
            $counter = 0;
            $rendered = $builder->renderResponse($resource, $request, '/a.txt', $prefixes, $counter);
            $assembled = DavXml::assembleMultistatus($prefixes, $rendered);

            [$properties, $missing] = $builder->build($resource, $request);
            $expected = DavXml::buildPropfindResponses([
                new PropfindResponse('/a.txt', $properties, $missing, $request->isPropname()),
            ]);

            self::assertSame($expected, $assembled);
        }
    }

    #[Test]
    public function renderResponseHandlesEmptyAndMissingOnlyProperties(): void
    {
        $builder = new PropertyBuilder(
            new CountingPropertyStore(),
            new LockIndex(new LockManager(new CountingLockStore())),
        );
        $resource = $this->resource('/empty.txt');
        $prefixes = [];
        $counter = 0;
        $rendered = $builder->renderResponse(
            $resource,
            new PropfindRequest(PropfindRequest::MODE_PROP, [new PropertyName('urn:missing', 'only')]),
            '/empty.txt',
            $prefixes,
            $counter,
        );

        self::assertStringContainsString('<d:status>HTTP/1.1 404 Not Found</d:status>', $rendered);
        self::assertStringNotContainsString('HTTP/1.1 200 OK', $rendered);
        self::assertStringContainsString('ns1:only', $rendered);
    }
}
