<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebDav\DavProperty;
use Renesans\WebDav\DavResource;
use Renesans\WebDav\InMemoryLockStore;
use Renesans\WebDav\InMemoryPropertyStore;
use Renesans\WebDav\Lock;
use Renesans\WebDav\LockScope;
use Renesans\WebDav\PropertyName;
use Renesans\WebDav\ResourceType;

final class ValueObjectsTest extends TestCase
{
    #[Test]
    public function davResourceDetectsCollectionAndFile(): void
    {
        $collection = new DavResource('/dir', ResourceType::Collection);
        $file = new DavResource('/dir/file.txt', ResourceType::File);

        $this->assertTrue($collection->isCollection());
        $this->assertFalse($file->isCollection());
    }

    #[Test]
    public function davResourceRejectsInvalidPathAndNegativeLength(): void
    {
        try {
            new DavResource('', ResourceType::File);
            $this->fail('Expected exception for empty path');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        new DavResource('relative', ResourceType::File);
    }

    #[Test]
    public function davResourceRejectsNegativeContentLength(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DavResource('/a', ResourceType::File, -1);
    }

    #[Test]
    public function davResourceQuotesEtagVariants(): void
    {
        $base = new DavResource('/a', ResourceType::File);
        $this->assertNull($base->getQuotedEtag());

        $this->assertNull((new DavResource('/a', ResourceType::File, etag: ''))->getQuotedEtag());
        $this->assertSame('"abc"', (new DavResource('/a', ResourceType::File, etag: 'abc'))->getQuotedEtag());
        $this->assertSame('"abc"', (new DavResource('/a', ResourceType::File, etag: '"abc"'))->getQuotedEtag());
        $this->assertSame('W/"abc"', (new DavResource('/a', ResourceType::File, etag: 'W/"abc"'))->getQuotedEtag());
        $this->assertSame('"abcdef"', (new DavResource('/a', ResourceType::File, etag: "ab\r\ncd\"ef"))->getQuotedEtag());
    }

    #[Test]
    public function davResourceGetNameUsesDisplayNameOrBasename(): void
    {
        $this->assertSame('', (new DavResource('/', ResourceType::Collection))->getName());
        $this->assertSame('file.txt', (new DavResource('/a/file.txt', ResourceType::File))->getName());
        $this->assertSame('Custom', (new DavResource('/a/file.txt', ResourceType::File, displayName: 'Custom'))->getName());
        $this->assertSame('file.txt', (new DavResource('/a/file.txt', ResourceType::File, displayName: ''))->getName());
    }

    #[Test]
    public function davResourceWithPathKeepsAllOtherFields(): void
    {
        $modified = new DateTimeImmutable('2026-01-02T03:04:05+00:00');
        $original = new DavResource('/a.txt', ResourceType::File, 5, 'text/plain', 'etag', $modified, 'a.txt');
        $moved = $original->withPath('/b/a.txt');

        $this->assertSame('/b/a.txt', $moved->path);
        $this->assertSame($original->type, $moved->type);
        $this->assertSame($original->contentLength, $moved->contentLength);
        $this->assertSame($original->contentType, $moved->contentType);
        $this->assertSame($original->etag, $moved->etag);
        $this->assertSame($original->lastModified, $moved->lastModified);
        $this->assertSame($original->displayName, $moved->displayName);
        $this->assertNotSame($original, $moved);
    }

    #[Test]
    public function propertyNameKeyAndEquals(): void
    {
        $first = new PropertyName('DAV:', 'displayname');
        $second = new PropertyName('DAV:', 'displayname');
        $other = new PropertyName('urn:test', 'displayname');

        $this->assertSame("DAV:\0displayname", $first->key());
        $this->assertTrue($first->equals($second));
        $this->assertFalse($first->equals($other));
    }

    #[Test]
    public function propertyNameRejectsEmptyName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PropertyName('DAV:', '');
    }

    #[Test]
    public function davPropertyTextEscapesXmlSpecialCharacters(): void
    {
        $property = DavProperty::text('DAV:', 'displayname', '<a & "b" \'c\'>');

        $this->assertSame('DAV:', $property->namespace());
        $this->assertSame('displayname', $property->localName());
        $this->assertSame('&lt;a &amp; &quot;b&quot; &apos;c&apos;&gt;', $property->xmlValue);
    }

    #[Test]
    public function davPropertyAllowsRawXmlValue(): void
    {
        $property = new DavProperty(new PropertyName('DAV:', 'resourcetype'), '<collection/>');

        $this->assertSame('<collection/>', $property->xmlValue);
        $this->assertSame('resourcetype', $property->localName());
    }

    #[Test]
    public function propertyStoreSetGetRemoveAndDeduplicate(): void
    {
        $store = new InMemoryPropertyStore();
        $display = new PropertyName('DAV:', 'displayname');
        $first = new DavProperty($display, 'first');
        $second = new DavProperty($display, 'second');

        $this->assertSame([], $store->get('/a'));

        $store->set('/a', [$first, $second]);
        $properties = $store->get('/a');

        $this->assertCount(1, $properties);
        $this->assertSame('second', $properties[0]->xmlValue);

        $store->remove('/a');
        $this->assertSame([], $store->get('/a'));
    }

    #[Test]
    public function propertyStoreSetEmptyClearsProperties(): void
    {
        $store = new InMemoryPropertyStore();
        $store->set('/a', [DavProperty::text('DAV:', 'displayname', 'value')]);
        $store->set('/a', []);

        $this->assertSame([], $store->get('/a'));
    }

    #[Test]
    public function lockValidatesConstructorArguments(): void
    {
        $cases = [
            static fn (): Lock => new Lock('', '/a', LockScope::Exclusive),
            static fn (): Lock => new Lock('token', 'a', LockScope::Exclusive),
            static fn (): Lock => new Lock('token', '/a', LockScope::Exclusive, 1),
            static fn (): Lock => new Lock('token', '/a', LockScope::Exclusive, Lock::DEPTH_ZERO, '', 0),
            static fn (): Lock => new Lock('token', '/a', LockScope::Exclusive, Lock::DEPTH_INFINITY, '', -5),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                $this->fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function lockDepthAndExpiration(): void
    {
        $deep = new Lock('token', '/a', LockScope::Exclusive);
        $shallow = new Lock('token', '/a', LockScope::Exclusive, Lock::DEPTH_ZERO);

        $this->assertTrue($deep->isDeep());
        $this->assertFalse($shallow->isDeep());
        $this->assertFalse($deep->isExpired(1000));

        $never = new Lock('token', '/a', LockScope::Exclusive, Lock::DEPTH_INFINITY, '', 3600, null);
        $this->assertFalse($never->isExpired(1000));

        $lock = new Lock('token', '/a', LockScope::Exclusive, Lock::DEPTH_INFINITY, '', 3600, 500);
        $this->assertFalse($lock->isExpired(499));
        $this->assertTrue($lock->isExpired(500));
        $this->assertTrue($lock->isExpired(501));
    }

    #[Test]
    public function lockWithTimeoutUpdatesTimeoutAndExpiry(): void
    {
        $lock = new Lock('token', '/a', LockScope::Shared, Lock::DEPTH_ZERO, '<owner/>', 100, 200, 50);
        $renewed = $lock->withTimeout(600, 1000);

        $this->assertSame('token', $renewed->token);
        $this->assertSame('/a', $renewed->path);
        $this->assertSame(LockScope::Shared, $renewed->scope);
        $this->assertSame(Lock::DEPTH_ZERO, $renewed->depth);
        $this->assertSame('<owner/>', $renewed->ownerXml);
        $this->assertSame(50, $renewed->createdAt);
        $this->assertSame(600, $renewed->timeout);
        $this->assertSame(1600, $renewed->expiresAt);
        $this->assertNotSame($lock, $renewed);
    }

    #[Test]
    public function lockCoversSamePathAndDescendantsOnlyForDeepLocks(): void
    {
        $deep = new Lock('token', '/a', LockScope::Exclusive);
        $shallow = new Lock('token', '/a', LockScope::Exclusive, Lock::DEPTH_ZERO);

        $this->assertTrue($deep->covers('/a'));
        $this->assertTrue($deep->covers('/a/b'));
        $this->assertTrue($deep->covers('/a/b/c'));
        $this->assertFalse($deep->covers('/ab'));
        $this->assertFalse($deep->covers('/'));

        $this->assertTrue($shallow->covers('/a'));
        $this->assertFalse($shallow->covers('/a/b'));
    }

    #[Test]
    public function lockOverlapsHandlesAncestorsAndDescendants(): void
    {
        $deep = new Lock('token', '/a', LockScope::Exclusive);
        $shallow = new Lock('token', '/a', LockScope::Exclusive, Lock::DEPTH_ZERO);

        $this->assertTrue($deep->overlaps('/a', Lock::DEPTH_ZERO));
        $this->assertTrue($deep->overlaps('/a/b', Lock::DEPTH_ZERO));
        $this->assertTrue($deep->overlaps('/a/b', Lock::DEPTH_INFINITY));
        $this->assertFalse($deep->overlaps('/ab', Lock::DEPTH_INFINITY));
        $this->assertFalse($deep->overlaps('/other', Lock::DEPTH_INFINITY));

        $this->assertTrue($shallow->overlaps('/a', Lock::DEPTH_ZERO));
        $this->assertFalse($shallow->overlaps('/a/b', Lock::DEPTH_ZERO));
    }

    #[Test]
    public function lockOverlapsDetectsParentOperationWithInfiniteDepth(): void
    {
        $nested = new Lock('token', '/a/b', LockScope::Exclusive);

        $this->assertTrue($nested->overlaps('/a', Lock::DEPTH_INFINITY));
        $this->assertFalse($nested->overlaps('/a', Lock::DEPTH_ZERO));
    }

    #[Test]
    public function lockStoreCrudAndAll(): void
    {
        $store = new InMemoryLockStore();
        $first = new Lock('one', '/a', LockScope::Exclusive);
        $second = new Lock('two', '/b', LockScope::Shared);

        $this->assertNull($store->get('one'));
        $this->assertSame([], $store->all());

        $store->save($first);
        $store->save($second);
        $this->assertSame($first, $store->get('one'));
        $this->assertSame($second, $store->get('two'));
        $this->assertSame([$first, $second], $store->all());

        $replacement = $first->withTimeout(120, 1000);
        $store->save($replacement);
        $this->assertSame($replacement, $store->get('one'));
        $this->assertCount(2, $store->all());

        $store->delete('one');
        $this->assertNull($store->get('one'));
        $this->assertSame([$second], $store->all());

        $store->delete('missing');
        $this->assertSame([$second], $store->all());
    }
}
