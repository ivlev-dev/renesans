<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests\Internal;

use DOMDocument;
use DOMElement;
use DOMXPath;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Renesans\WebDav\DavProperty;
use Renesans\WebDav\Exceptions\BadRequestException;
use Renesans\WebDav\Exceptions\UnsupportedMediaTypeException;
use Renesans\WebDav\Internal\DavXml;
use Renesans\WebDav\Lock;
use Renesans\WebDav\LockScope;
use Renesans\WebDav\PropfindRequest;
use Renesans\WebDav\PropfindResponse;
use Renesans\WebDav\PropertyName;
use Renesans\WebDav\PropertyResult;

#[CoversClass(DavXml::class)]
final class DavXmlTest extends TestCase
{
    private function loadXml(string $xml): DOMXPath
    {
        $document = new DOMDocument();
        $previous = \libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml, \LIBXML_NONET);
        \libxml_clear_errors();
        \libxml_use_internal_errors($previous);
        self::assertTrue($loaded, 'Generated XML must be well-formed');
        self::assertStringStartsWith('<?xml version="1.0" encoding="utf-8"?>', $xml);

        return new DOMXPath($document);
    }

    /**
     * @return \DOMNodeList<\DOMNode|\DOMNameSpaceNode>
     */
    private function query(DOMXPath $xpath, string $expression): \DOMNodeList
    {
        $nodes = $xpath->query($expression);

        if ($nodes === false) {
            throw new \RuntimeException('Invalid XPath expression: ' . $expression);
        }

        return $nodes;
    }

    public function testParsePropfindEmptyBodyReturnsAllprop(): void
    {
        $request = DavXml::parsePropfind('');
        self::assertSame(PropfindRequest::MODE_ALLPROP, $request->mode);
        self::assertTrue($request->isAllprop());
        self::assertFalse($request->isPropname());
        self::assertSame([], $request->properties);
    }

    public function testParsePropfindWhitespaceBodyReturnsAllprop(): void
    {
        $request = DavXml::parsePropfind("  \n\t ");
        self::assertTrue($request->isAllprop());
    }

    public function testParsePropfindAllprop(): void
    {
        $body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:allprop/></d:propfind>';
        $request = DavXml::parsePropfind($body);
        self::assertSame(PropfindRequest::MODE_ALLPROP, $request->mode);
        self::assertSame([], $request->properties);
    }

    public function testParsePropfindPropname(): void
    {
        $body = '<propfind xmlns="DAV:"><propname/></propfind>';
        $request = DavXml::parsePropfind($body);
        self::assertSame(PropfindRequest::MODE_PROPNAME, $request->mode);
        self::assertTrue($request->isPropname());
        self::assertFalse($request->isAllprop());
    }

    public function testParsePropfindPropList(): void
    {
        $body = '<d:propfind xmlns:d="DAV:" xmlns:x="urn:example">'
            . '<d:prop><d:getcontentlength/><x:color/></d:prop>'
            . '</d:propfind>';
        $request = DavXml::parsePropfind($body);
        self::assertSame(PropfindRequest::MODE_PROP, $request->mode);
        self::assertCount(2, $request->properties);
        self::assertSame('DAV:', $request->properties[0]->namespace);
        self::assertSame('getcontentlength', $request->properties[0]->name);
        self::assertSame('urn:example', $request->properties[1]->namespace);
        self::assertSame('color', $request->properties[1]->name);
    }

    public function testParsePropfindEmptyProp(): void
    {
        $body = '<d:propfind xmlns:d="DAV:"><d:prop/></d:propfind>';
        $request = DavXml::parsePropfind($body);
        self::assertSame(PropfindRequest::MODE_PROP, $request->mode);
        self::assertSame([], $request->properties);
    }

    public function testParsePropfindInvalidXmlThrows(): void
    {
        $this->expectException(BadRequestException::class);
        DavXml::parsePropfind('<d:propfind xmlns:d="DAV:"><d:prop>');
    }

    public function testParsePropfindWrongRootThrows(): void
    {
        $this->expectException(BadRequestException::class);
        DavXml::parsePropfind('<d:lockinfo xmlns:d="DAV:"/>');
    }

    public function testParsePropfindWrongNamespaceRootThrows(): void
    {
        $this->expectException(BadRequestException::class);
        DavXml::parsePropfind('<propfind xmlns="urn:other"/>');
    }

    public function testParsePropfindIgnoresUnknownChildren(): void
    {
        $body = '<d:propfind xmlns:d="DAV:"><d:allprop/><d:include><d:getetag/></d:include><x:unknown xmlns:x="urn:x"/></d:propfind>';
        $request = DavXml::parsePropfind($body);
        self::assertSame(PropfindRequest::MODE_ALLPROP, $request->mode);
        self::assertSame([], $request->properties);
    }

    public function testParseProppatchSetAndRemove(): void
    {
        $body = '<d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:example">'
            . '<d:set><d:prop><x:author><x:first>Jane</x:first><x:last>Doe</x:last></x:author></d:prop></d:set>'
            . '<d:remove><d:prop><d:displayname/><x:author/></d:prop></d:remove>'
            . '</d:propertyupdate>';
        $update = DavXml::parseProppatch($body);
        self::assertCount(3, $update->items);

        $first = $update->items[0];
        self::assertTrue($first->set);
        self::assertSame('urn:example', $first->name->namespace);
        self::assertSame('author', $first->name->name);
        self::assertStringContainsString('first', $first->xmlValue);
        self::assertStringContainsString('Jane', $first->xmlValue);
        self::assertStringContainsString('Doe', $first->xmlValue);
        self::assertStringContainsString('urn:example', $first->xmlValue);

        $second = $update->items[1];
        self::assertFalse($second->set);
        self::assertSame('DAV:', $second->name->namespace);
        self::assertSame('displayname', $second->name->name);
        self::assertSame('', $second->xmlValue);

        $third = $update->items[2];
        self::assertFalse($third->set);
        self::assertSame('urn:example', $third->name->namespace);
        self::assertSame('', $third->xmlValue);
    }

    public function testParseProppatchSetPreservesTextAndEscaping(): void
    {
        $body = '<d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:example">'
            . '<d:set><d:prop><x:note>a &amp; b &lt;c&gt;</x:note></d:prop></d:set>'
            . '</d:propertyupdate>';
        $update = DavXml::parseProppatch($body);
        self::assertCount(1, $update->items);
        self::assertSame('a &amp; b &lt;c&gt;', $update->items[0]->xmlValue);
    }

    public function testParseProppatchEmptyBodyThrows(): void
    {
        $this->expectException(BadRequestException::class);
        DavXml::parseProppatch('');
    }

    public function testParseProppatchInvalidXmlThrows(): void
    {
        $this->expectException(BadRequestException::class);
        DavXml::parseProppatch('<d:propertyupdate xmlns:d="DAV:"><d:set>');
    }

    public function testParseProppatchWrongRootThrows(): void
    {
        $this->expectException(BadRequestException::class);
        DavXml::parseProppatch('<d:propfind xmlns:d="DAV:"/>');
    }

    public function testParseProppatchUnknownStructureThrows(): void
    {
        $this->expectException(BadRequestException::class);
        DavXml::parseProppatch('<d:propertyupdate xmlns:d="DAV:"><d:foo/></d:propertyupdate>');
    }

    public function testParseProppatchMissingPropThrows(): void
    {
        $this->expectException(BadRequestException::class);
        DavXml::parseProppatch('<d:propertyupdate xmlns:d="DAV:"><d:set/></d:propertyupdate>');
    }

    public function testParseProppatchUnknownChildInSetThrows(): void
    {
        $this->expectException(BadRequestException::class);
        DavXml::parseProppatch('<d:propertyupdate xmlns:d="DAV:"><d:set><d:other/></d:set></d:propertyupdate>');
    }

    public function testParseLockInfoExclusiveWithOwner(): void
    {
        $body = '<d:lockinfo xmlns:d="DAV:">'
            . '<d:lockscope><d:exclusive/></d:lockscope>'
            . '<d:locktype><d:write/></d:locktype>'
            . '<d:owner><d:href>mailto:jane@example.com</d:href></d:owner>'
            . '</d:lockinfo>';
        $info = DavXml::parseLockInfo($body);
        self::assertSame(LockScope::Exclusive, $info->scope);
        self::assertStringContainsString('mailto:jane@example.com', $info->ownerXml);
        self::assertStringContainsString('href', $info->ownerXml);
    }

    public function testParseLockInfoSharedWithoutOwner(): void
    {
        $body = '<d:lockinfo xmlns:d="DAV:">'
            . '<d:lockscope><d:shared/></d:lockscope>'
            . '<d:locktype><d:write/></d:locktype>'
            . '</d:lockinfo>';
        $info = DavXml::parseLockInfo($body);
        self::assertSame(LockScope::Shared, $info->scope);
        self::assertSame('', $info->ownerXml);
    }

    public function testParseLockInfoUnsupportedLockTypeThrows(): void
    {
        $body = '<d:lockinfo xmlns:d="DAV:">'
            . '<d:lockscope><d:exclusive/></d:lockscope>'
            . '<d:locktype><d:transaction/></d:locktype>'
            . '</d:lockinfo>';
        $this->expectException(UnsupportedMediaTypeException::class);
        DavXml::parseLockInfo($body);
    }

    public function testParseLockInfoMissingScopeThrows(): void
    {
        $body = '<d:lockinfo xmlns:d="DAV:"><d:locktype><d:write/></d:locktype></d:lockinfo>';
        $this->expectException(BadRequestException::class);
        DavXml::parseLockInfo($body);
    }

    public function testParseLockInfoMissingLockTypeThrows(): void
    {
        $body = '<d:lockinfo xmlns:d="DAV:"><d:lockscope><d:shared/></d:lockscope></d:lockinfo>';
        $this->expectException(BadRequestException::class);
        DavXml::parseLockInfo($body);
    }

    public function testParseLockInfoInvalidScopeThrows(): void
    {
        $body = '<d:lockinfo xmlns:d="DAV:"><d:lockscope><d:other/></d:lockscope>'
            . '<d:locktype><d:write/></d:locktype></d:lockinfo>';
        $this->expectException(BadRequestException::class);
        DavXml::parseLockInfo($body);
    }

    public function testParseLockInfoInvalidXmlThrows(): void
    {
        $this->expectException(BadRequestException::class);
        DavXml::parseLockInfo('<d:lockinfo xmlns:d="DAV:">');
    }

    public function testBuildPropfindResponsesLiveDeadAndMissing(): void
    {
        $response = new PropfindResponse(
            '/files/a & b.txt',
            [
                DavProperty::text('DAV:', 'getcontentlength', '42'),
                new DavProperty(
                    new PropertyName('urn:example', 'color'),
                    '<x:value xmlns:x="urn:custom">red</x:value>',
                ),
            ],
            [new PropertyName('DAV:', 'getetag'), new PropertyName('urn:example', 'missing')],
        );

        $xml = DavXml::buildPropfindResponses([$response]);
        $xpath = $this->loadXml($xml);

        $xpath->registerNamespace('d', 'DAV:');
        $xpath->registerNamespace('e', 'urn:example');

        self::assertSame(1, $this->query($xpath, '/d:multistatus/d:response')->length);
        self::assertSame('/files/a & b.txt', $xpath->evaluate('string(/d:multistatus/d:response/d:href)'));
        self::assertSame(2, $this->query($xpath, '/d:multistatus/d:response/d:propstat')->length);
        self::assertSame(
            'HTTP/1.1 200 OK',
            $xpath->evaluate('string(/d:multistatus/d:response/d:propstat[1]/d:status)'),
        );
        self::assertSame(
            'HTTP/1.1 404 Not Found',
            $xpath->evaluate('string(/d:multistatus/d:response/d:propstat[2]/d:status)'),
        );
        self::assertSame(
            '42',
            $xpath->evaluate('string(/d:multistatus/d:response/d:propstat[1]/d:prop/d:getcontentlength)'),
        );
        self::assertSame(
            'red',
            $xpath->evaluate('string(/d:multistatus/d:response/d:propstat[1]/d:prop/e:color/*)'),
        );
        self::assertSame(
            1,
            $this->query($xpath, '/d:multistatus/d:response/d:propstat[2]/d:prop/d:getetag')->length,
        );
        self::assertSame(
            1,
            $this->query($xpath, '/d:multistatus/d:response/d:propstat[2]/d:prop/e:missing')->length,
        );
        self::assertStringContainsString('&amp;', $xml);
    }

    public function testBuildPropfindResponsesPropnameEmitsEmptyProperties(): void
    {
        $response = new PropfindResponse(
            '/dir/',
            [DavProperty::text('DAV:', 'displayname', 'ignored')],
            [],
            true,
        );
        $xml = DavXml::buildPropfindResponses([$response]);
        $xpath = $this->loadXml($xml);
        $xpath->registerNamespace('d', 'DAV:');

        $node = $this->query($xpath, '/d:multistatus/d:response/d:propstat/d:prop/d:displayname')->item(0);
        self::assertInstanceOf(DOMElement::class, $node);
        self::assertSame('', $node->textContent);
        self::assertSame(0, $node->childNodes->length);
    }

    public function testBuildPropfindResponsesEmptyPropertiesAndMissingEmitsEmptyPropstat(): void
    {
        $xml = DavXml::buildPropfindResponses([new PropfindResponse('/empty')]);
        $xpath = $this->loadXml($xml);
        $xpath->registerNamespace('d', 'DAV:');

        self::assertSame(1, $this->query($xpath, '/d:multistatus/d:response/d:propstat')->length);
        self::assertSame(
            'HTTP/1.1 200 OK',
            $xpath->evaluate('string(/d:multistatus/d:response/d:propstat/d:status)'),
        );
        self::assertSame(1, $this->query($xpath, '/d:multistatus/d:response/d:propstat/d:prop')->length);
        self::assertSame(0, $this->query($xpath, '/d:multistatus/d:response/d:propstat/d:prop/*')->length);
    }

    public function testBuildPropfindResponsesInvalidInnerXmlIsEscaped(): void
    {
        $response = new PropfindResponse(
            '/broken',
            [new DavProperty(new PropertyName('urn:example', 'broken'), 'not <valid> xml &')],
        );
        $xml = DavXml::buildPropfindResponses([$response]);
        $xpath = $this->loadXml($xml);
        $xpath->registerNamespace('e', 'urn:example');

        self::assertSame(
            'not <valid> xml &',
            $xpath->evaluate('string(/d:multistatus/d:response/d:propstat/d:prop/e:broken)'),
        );
    }

    public function testBuildPropfindResponsesMultipleResponsesAndNamespacePrefixes(): void
    {
        $responses = [
            new PropfindResponse('/a', [new DavProperty(new PropertyName('urn:one', 'p1'), '<v/>')]),
            new PropfindResponse('/b', [new DavProperty(new PropertyName('urn:two', 'p2'), 'x')]),
        ];
        $xml = DavXml::buildPropfindResponses($responses);
        $xpath = $this->loadXml($xml);
        $xpath->registerNamespace('d', 'DAV:');
        $xpath->registerNamespace('one', 'urn:one');
        $xpath->registerNamespace('two', 'urn:two');

        self::assertSame(2, $this->query($xpath, '/d:multistatus/d:response')->length);
        self::assertSame('', $xpath->evaluate('string(/d:multistatus/d:response[1]/d:propstat/d:prop/one:p1/v)'));
        self::assertSame('x', $xpath->evaluate('string(/d:multistatus/d:response[2]/d:propstat/d:prop/two:p2)'));
    }

    public function testBuildProppatchResponseGroupsByStatus(): void
    {
        $results = [
            new PropertyResult(new PropertyName('DAV:', 'displayname'), 200),
            new PropertyResult(new PropertyName('DAV:', 'getetag'), 403),
            new PropertyResult(new PropertyName('urn:example', 'color'), 403),
            new PropertyResult(new PropertyName('urn:example', 'size'), 424),
        ];
        $xml = DavXml::buildProppatchResponse('/doc.txt', $results);
        $xpath = $this->loadXml($xml);
        $xpath->registerNamespace('d', 'DAV:');
        $xpath->registerNamespace('e', 'urn:example');

        self::assertSame(1, $this->query($xpath, '/d:multistatus/d:response')->length);
        self::assertSame('/doc.txt', $xpath->evaluate('string(/d:multistatus/d:response/d:href)'));
        self::assertSame(3, $this->query($xpath, '/d:multistatus/d:response/d:propstat')->length);
        self::assertSame(
            'HTTP/1.1 200 OK',
            $xpath->evaluate('string(/d:multistatus/d:response/d:propstat[1]/d:status)'),
        );
        self::assertSame(
            'HTTP/1.1 403 Forbidden',
            $xpath->evaluate('string(/d:multistatus/d:response/d:propstat[2]/d:status)'),
        );
        self::assertSame(
            'HTTP/1.1 424 Failed Dependency',
            $xpath->evaluate('string(/d:multistatus/d:response/d:propstat[3]/d:status)'),
        );
        self::assertSame(
            1,
            $this->query($xpath, '/d:multistatus/d:response/d:propstat[2]/d:prop/d:getetag')->length,
        );
        self::assertSame(
            1,
            $this->query($xpath, '/d:multistatus/d:response/d:propstat[2]/d:prop/e:color')->length,
        );
        self::assertSame(
            1,
            $this->query($xpath, '/d:multistatus/d:response/d:propstat[3]/d:prop/e:size')->length,
        );
    }

    public function testResourcetypeXml(): void
    {
        self::assertSame('', DavXml::resourcetypeXml(false));
        self::assertSame('<d:collection/>', DavXml::resourcetypeXml(true));
    }

    public function testSupportedLockXml(): void
    {
        $wrapped = '<d:supportedlock xmlns:d="DAV:">' . DavXml::supportedLockXml() . '</d:supportedlock>';
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($wrapped));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('d', 'DAV:');

        self::assertSame(2, $this->query($xpath, '/d:supportedlock/d:lockentry')->length);
        self::assertSame(1, $this->query($xpath, '/d:supportedlock/d:lockentry[1]/d:lockscope/d:exclusive')->length);
        self::assertSame(1, $this->query($xpath, '/d:supportedlock/d:lockentry[2]/d:lockscope/d:shared')->length);
        self::assertSame(2, $this->query($xpath, '/d:supportedlock/d:lockentry/d:locktype/d:write')->length);
    }

    public function testLockDiscoveryXmlContent(): void
    {
        $lock = new Lock(
            'opaquelocktoken:abc',
            '/files/doc & 1.txt',
            LockScope::Exclusive,
            Lock::DEPTH_ZERO,
            '<d:href xmlns:d="DAV:">mailto:jane@example.com</d:href>',
            3600,
            1000 + 1800,
            1000,
        );

        $inner = DavXml::lockDiscoveryXml([$lock], 1000);
        $wrapped = '<d:lockdiscovery xmlns:d="DAV:">' . $inner . '</d:lockdiscovery>';
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($wrapped));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('d', 'DAV:');

        self::assertSame(1, $this->query($xpath, '/d:lockdiscovery/d:activelock')->length);
        self::assertSame(1, $this->query($xpath, '/d:lockdiscovery/d:activelock/d:locktype/d:write')->length);
        self::assertSame(1, $this->query($xpath, '/d:lockdiscovery/d:activelock/d:lockscope/d:exclusive')->length);
        self::assertSame('0', $xpath->evaluate('string(/d:lockdiscovery/d:activelock/d:depth)'));
        self::assertSame('mailto:jane@example.com', $xpath->evaluate('string(/d:lockdiscovery/d:activelock/d:owner/d:href)'));
        self::assertSame('Second-1800', $xpath->evaluate('string(/d:lockdiscovery/d:activelock/d:timeout)'));
        self::assertSame('opaquelocktoken:abc', $xpath->evaluate('string(/d:lockdiscovery/d:activelock/d:locktoken/d:href)'));
        self::assertSame('/files/doc & 1.txt', $xpath->evaluate('string(/d:lockdiscovery/d:activelock/d:lockroot/d:href)'));
        self::assertStringContainsString('&amp;', $inner);
    }

    public function testLockDiscoveryXmlDeepSharedWithoutExpiryOrOwner(): void
    {
        $lock = new Lock(
            'opaquelocktoken:shared',
            '/',
            LockScope::Shared,
            Lock::DEPTH_INFINITY,
            '',
            600,
        );

        $inner = DavXml::lockDiscoveryXml([$lock], 5000);
        $wrapped = '<d:lockdiscovery xmlns:d="DAV:">' . $inner . '</d:lockdiscovery>';
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($wrapped));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('d', 'DAV:');

        self::assertSame(1, $this->query($xpath, '/d:lockdiscovery/d:activelock/d:lockscope/d:shared')->length);
        self::assertSame('infinity', $xpath->evaluate('string(/d:lockdiscovery/d:activelock/d:depth)'));
        self::assertSame('Second-600', $xpath->evaluate('string(/d:lockdiscovery/d:activelock/d:timeout)'));
        self::assertSame(0, $this->query($xpath, '/d:lockdiscovery/d:activelock/d:owner')->length);
        self::assertSame('/', $xpath->evaluate('string(/d:lockdiscovery/d:activelock/d:lockroot/d:href)'));
    }

    public function testLockDiscoveryExpiredTimeoutIsZero(): void
    {
        $lock = new Lock('tok', '/a', LockScope::Exclusive, Lock::DEPTH_INFINITY, '', 100, 1000);
        $inner = DavXml::lockDiscoveryXml([$lock], 2000);
        self::assertStringContainsString('<d:timeout>Second-0</d:timeout>', $inner);
    }

    public function testBuildLockResponse(): void
    {
        $lock = new Lock(
            'opaquelocktoken:xyz',
            '/a/b',
            LockScope::Exclusive,
            Lock::DEPTH_INFINITY,
            '<d:href xmlns:d="DAV:">jane</d:href>',
            120,
            1000 + 50,
            1000,
        );
        $xml = DavXml::buildLockResponse($lock, 1000);
        $xpath = $this->loadXml($xml);
        $xpath->registerNamespace('d', 'DAV:');

        self::assertSame(1, $this->query($xpath, '/d:prop/d:lockdiscovery/d:activelock')->length);
        self::assertSame('infinity', $xpath->evaluate('string(/d:prop/d:lockdiscovery/d:activelock/d:depth)'));
        self::assertSame('Second-50', $xpath->evaluate('string(/d:prop/d:lockdiscovery/d:activelock/d:timeout)'));
        self::assertSame('opaquelocktoken:xyz', $xpath->evaluate('string(/d:prop/d:lockdiscovery/d:activelock/d:locktoken/d:href)'));
        self::assertSame('/a/b', $xpath->evaluate('string(/d:prop/d:lockdiscovery/d:activelock/d:lockroot/d:href)'));
        self::assertSame('jane', $xpath->evaluate('string(/d:prop/d:lockdiscovery/d:activelock/d:owner/d:href)'));
    }

    public function testBuildError(): void
    {
        $xml = DavXml::buildError('lock-token-submitted');
        $xpath = $this->loadXml($xml);
        $xpath->registerNamespace('d', 'DAV:');

        self::assertSame(1, $this->query($xpath, '/d:error')->length);
        self::assertSame(1, $this->query($xpath, '/d:error/d:lock-token-submitted')->length);
    }

    public function testBuildErrorInvalidConditionThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DavXml::buildError('bad name<');
    }

    public function testBuildErrorEmptyConditionThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DavXml::buildError('');
    }

    public function testParseRejectsDoctype(): void
    {
        $body = '<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'
            . '<d:propfind xmlns:d="DAV:"><d:allprop/></d:propfind>';
        $this->expectException(BadRequestException::class);
        DavXml::parsePropfind($body);
    }

    public function testBuildPropfindResponsesEscapesHrefAndPropertyText(): void
    {
        $response = new PropfindResponse(
            '/files/a "b" <c> & d.txt',
            [DavProperty::text('DAV:', 'displayname', 'A & B <C> "D"')],
        );

        $xml = DavXml::buildPropfindResponses([$response]);
        $xpath = $this->loadXml($xml);
        $xpath->registerNamespace('d', 'DAV:');

        self::assertSame('/files/a "b" <c> & d.txt', $xpath->evaluate('string(/d:multistatus/d:response/d:href)'));
        self::assertSame('A & B <C> "D"', $xpath->evaluate('string(/d:multistatus/d:response/d:propstat/d:prop/d:displayname)'));
        self::assertStringContainsString('&amp;', $xml);
        self::assertStringContainsString('&lt;c&gt;', $xml);
    }

    public function testBuildPropfindResponsesPreservesComplexDeadPropertyXml(): void
    {
        $deadXml = '<x:author xmlns:x="urn:author" x:lang="en" data-id="a &amp; b">'
            . '<x:name>Jane &lt;J&gt; &amp; Co</x:name>'
            . '<ext:tags xmlns:ext="urn:ext"><ext:tag k="1">php</ext:tag><ext:tag k="2">xml</ext:tag></ext:tags>'
            . '<!--note--><?pi value?>'
            . '</x:author>';
        $response = new PropfindResponse(
            '/doc',
            [new DavProperty(new PropertyName('urn:example', 'metadata'), $deadXml)],
        );

        $xml = DavXml::buildPropfindResponses([$response]);
        $xpath = $this->loadXml($xml);
        $xpath->registerNamespace('d', 'DAV:');
        $xpath->registerNamespace('e', 'urn:example');
        $xpath->registerNamespace('x', 'urn:author');
        $xpath->registerNamespace('ext', 'urn:ext');

        self::assertSame('en', $xpath->evaluate('string(/d:multistatus/d:response/d:propstat/d:prop/e:metadata/x:author/@x:lang)'));
        self::assertSame('a & b', $xpath->evaluate('string(/d:multistatus/d:response/d:propstat/d:prop/e:metadata/x:author/@data-id)'));
        self::assertSame('Jane <J> & Co', $xpath->evaluate('string(/d:multistatus/d:response/d:propstat/d:prop/e:metadata/x:author/x:name)'));
        self::assertSame(2, $this->query($xpath, '/d:multistatus/d:response/d:propstat/d:prop/e:metadata/x:author/ext:tags/ext:tag')->length);
        self::assertSame('2', $xpath->evaluate('string(/d:multistatus/d:response/d:propstat/d:prop/e:metadata/x:author/ext:tags/ext:tag[2]/@k)'));
        self::assertStringContainsString('xmlns:ext="urn:ext"', $xml);
    }

    public function testBuildPropfindResponsesPreservesDeeplyNestedDeadProperty(): void
    {
        $deadXml = '<n:level xmlns:n="urn:deep">' . \str_repeat('<n:level>', 64) . 'leaf' . \str_repeat('</n:level>', 64) . '</n:level>';
        $response = new PropfindResponse(
            '/deep',
            [new DavProperty(new PropertyName('urn:example', 'nested'), $deadXml)],
        );

        $xml = DavXml::buildPropfindResponses([$response]);
        $xpath = $this->loadXml($xml);
        $xpath->registerNamespace('d', 'DAV:');
        $xpath->registerNamespace('n', 'urn:deep');

        self::assertSame(65, $this->query($xpath, '//n:level')->length);
        self::assertSame('leaf', $xpath->evaluate('string(//n:level[not(n:level)]/text())'));
    }

    public function testBuildPropfindResponsesEscapesDeadPropertyWithXmlDeclaration(): void
    {
        $response = new PropfindResponse(
            '/decl',
            [new DavProperty(new PropertyName('urn:example', 'raw'), '<?xml version="1.0"?><x:value/>')],
        );

        $xml = DavXml::buildPropfindResponses([$response]);
        $xpath = $this->loadXml($xml);
        $xpath->registerNamespace('d', 'DAV:');
        $xpath->registerNamespace('e', 'urn:example');

        self::assertSame(0, $this->query($xpath, '/d:multistatus/d:response/d:propstat/d:prop/e:raw/*')->length);
        self::assertSame('<?xml version="1.0"?><x:value/>', $xpath->evaluate('string(/d:multistatus/d:response/d:propstat/d:prop/e:raw)'));
    }

    public function testBuildProppatchResponseEscapesHref(): void
    {
        $xml = DavXml::buildProppatchResponse(
            '/doc "a" <b> & c.txt',
            [new PropertyResult(new PropertyName('DAV:', 'displayname'), 200)],
        );
        $xpath = $this->loadXml($xml);
        $xpath->registerNamespace('d', 'DAV:');

        self::assertSame('/doc "a" <b> & c.txt', $xpath->evaluate('string(/d:multistatus/d:response/d:href)'));
        self::assertStringContainsString('&amp;', $xml);
    }

    public function testLockDiscoveryXmlLargeSetAndEscaping(): void
    {
        $locks = [];
        for ($i = 0; $i < 100; $i++) {
            $locks[] = new Lock(
                'opaquelocktoken:token-' . $i . '&<',
                '/files/' . $i . '&<.txt',
                $i % 2 === 0 ? LockScope::Exclusive : LockScope::Shared,
                $i % 2 === 0 ? Lock::DEPTH_ZERO : Lock::DEPTH_INFINITY,
                '',
                600,
                $i % 3 === 0 ? 1000 + $i : null,
            );
        }

        $inner = DavXml::lockDiscoveryXml($locks, 1000);
        $xpath = $this->loadXml('<?xml version="1.0" encoding="utf-8"?><d:lockdiscovery xmlns:d="DAV:">' . $inner . '</d:lockdiscovery>');
        $xpath->registerNamespace('d', 'DAV:');

        self::assertSame(100, $this->query($xpath, '/d:lockdiscovery/d:activelock')->length);
        self::assertSame('opaquelocktoken:token-0&<', $xpath->evaluate('string(/d:lockdiscovery/d:activelock[1]/d:locktoken/d:href)'));
        self::assertSame('/files/99&<.txt', $xpath->evaluate('string(/d:lockdiscovery/d:activelock[100]/d:lockroot/d:href)'));
        self::assertSame('0', $xpath->evaluate('string(/d:lockdiscovery/d:activelock[1]/d:depth)'));
        self::assertSame('infinity', $xpath->evaluate('string(/d:lockdiscovery/d:activelock[2]/d:depth)'));
        self::assertSame('shared', $xpath->evaluate('local-name(/d:lockdiscovery/d:activelock[2]/d:lockscope/*)'));
        self::assertSame('Second-0', $xpath->evaluate('string(/d:lockdiscovery/d:activelock[1]/d:timeout)'));
        self::assertSame('Second-600', $xpath->evaluate('string(/d:lockdiscovery/d:activelock[2]/d:timeout)'));
        self::assertStringContainsString('&amp;', $inner);
        self::assertStringContainsString('&lt;', $inner);
    }

    public function testLockDiscoveryXmlOwnerNamespacesAndInvalidFallback(): void
    {
        $ownerXml = '<x:owner xmlns:x="urn:owner" x:role="primary"><x:name>Jane &amp; Co</x:name></x:owner>';
        $locks = [
            new Lock('tok1', '/a', LockScope::Exclusive, Lock::DEPTH_INFINITY, $ownerXml),
            new Lock('tok2', '/b', LockScope::Shared, Lock::DEPTH_ZERO, 'bad <owner> &'),
        ];

        $inner = DavXml::lockDiscoveryXml($locks, 1000);
        $xpath = $this->loadXml('<?xml version="1.0" encoding="utf-8"?><d:lockdiscovery xmlns:d="DAV:">' . $inner . '</d:lockdiscovery>');
        $xpath->registerNamespace('d', 'DAV:');
        $xpath->registerNamespace('x', 'urn:owner');

        self::assertSame('primary', $xpath->evaluate('string(/d:lockdiscovery/d:activelock[1]/d:owner/x:owner/@x:role)'));
        self::assertSame('Jane & Co', $xpath->evaluate('string(/d:lockdiscovery/d:activelock[1]/d:owner/x:owner/x:name)'));
        self::assertSame('bad <owner> &', $xpath->evaluate('string(/d:lockdiscovery/d:activelock[2]/d:owner)'));
        self::assertSame(0, $this->query($xpath, '/d:lockdiscovery/d:activelock[2]/d:owner/*')->length);
    }

    public function testBuildErrorAcceptsDottedConditionAndRejectsLeadingDigit(): void
    {
        $xml = DavXml::buildError('valid_condition-1.2');
        $xpath = $this->loadXml($xml);
        $xpath->registerNamespace('d', 'DAV:');
        self::assertSame(1, $this->query($xpath, '/d:error/d:valid_condition-1.2')->length);

        $this->expectException(InvalidArgumentException::class);
        DavXml::buildError('1bad');
    }

    public function testParsePropfindFastPathWithDefaultNamespaceAndXmlDeclaration(): void
    {
        $body = '<?xml version="1.0" encoding="utf-8"?>'
            . '<propfind xmlns="DAV:" xmlns:x="urn:fast">'
            . '<prop><getetag/><x:color/></prop>'
            . '</propfind>';
        $request = DavXml::parsePropfind($body);
        self::assertSame(PropfindRequest::MODE_PROP, $request->mode);
        self::assertCount(2, $request->properties);
        self::assertSame('DAV:', $request->properties[0]->namespace);
        self::assertSame('getetag', $request->properties[0]->name);
        self::assertSame('urn:fast', $request->properties[1]->namespace);
        self::assertSame('color', $request->properties[1]->name);
    }

    public function testParsePropfindFastPathSupportsPairedEmptyTagsAndWhitespace(): void
    {
        $body = "<d:propfind xmlns:d=\"DAV:\">\n  <d:propname></d:propname>\n</d:propfind>";
        $request = DavXml::parsePropfind($body);
        self::assertSame(PropfindRequest::MODE_PROPNAME, $request->mode);
        self::assertSame([], $request->properties);
    }

    public function testParsePropfindFallsBackToDomForNestedPropertyMarkup(): void
    {
        $body = '<d:propfind xmlns:d="DAV:" xmlns:x="urn:x">'
            . '<d:prop><x:complex><x:child/></x:complex></d:prop>'
            . '</d:propfind>';
        $request = DavXml::parsePropfind($body);
        self::assertSame(PropfindRequest::MODE_PROP, $request->mode);
        self::assertCount(1, $request->properties);
        self::assertSame('complex', $request->properties[0]->name);
    }

    public function testParsePropfindFastPathRejectsMalformedAndDuplicateNamespace(): void
    {
        try {
            DavXml::parsePropfind('<d:propfind xmlns:d="DAV:"><d:allprop></d:propfind>');
            self::fail('Malformed XML must be rejected');
        } catch (BadRequestException) {
        }

        $this->expectException(BadRequestException::class);
        DavXml::parsePropfind('<d:propfind xmlns:d="DAV:" xmlns:d="urn:x"><d:allprop/></d:propfind>');
    }

    public function testParseProppatchFastPathAndFallbackForComplexValues(): void
    {
        $simple = '<d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:test">'
            . '<d:set><d:prop><x:title>plain</x:title></d:prop></d:set>'
            . '</d:propertyupdate>';
        $update = DavXml::parseProppatch($simple);
        self::assertCount(1, $update->items);
        self::assertSame('plain', $update->items[0]->xmlValue);

        $complex = '<d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:test">'
            . '<d:set><d:prop><x:title><x:inner>v</x:inner></x:title></d:prop></d:set>'
            . '</d:propertyupdate>';
        $complexUpdate = DavXml::parseProppatch($complex);
        self::assertStringContainsString('inner', $complexUpdate->items[0]->xmlValue);

        $entities = '<d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:test">'
            . '<d:set><d:prop><x:note>a &amp; b</x:note></d:prop></d:set>'
            . '</d:propertyupdate>';
        $entityUpdate = DavXml::parseProppatch($entities);
        self::assertSame('a &amp; b', $entityUpdate->items[0]->xmlValue);
    }

    public function testParseLockInfoFastPathAndOwnerFallback(): void
    {
        $simple = '<d:lockinfo xmlns:d="DAV:"><d:lockscope><d:exclusive/></d:lockscope>'
            . '<d:locktype><d:write/></d:locktype><d:owner>Jane</d:owner></d:lockinfo>';
        $info = DavXml::parseLockInfo($simple);
        self::assertSame(LockScope::Exclusive, $info->scope);
        self::assertSame('Jane', $info->ownerXml);

        $nestedOwner = '<d:lockinfo xmlns:d="DAV:"><d:lockscope><d:shared/></d:lockscope>'
            . '<d:locktype><d:write/></d:locktype>'
            . '<d:owner><d:href>mailto:jane@example.com</d:href></d:owner></d:lockinfo>';
        $nested = DavXml::parseLockInfo($nestedOwner);
        self::assertSame(LockScope::Shared, $nested->scope);
        self::assertStringContainsString('mailto:jane@example.com', $nested->ownerXml);
        self::assertStringContainsString('href', $nested->ownerXml);
    }

    public function testParseFastPathsRejectDoctypeAndStripCommentsFallback(): void
    {
        try {
            DavXml::parseProppatch(
                '<!DOCTYPE x [<!ENTITY y SYSTEM "file:///etc/passwd">]>'
                . '<d:propertyupdate xmlns:d="DAV:"><d:set><d:prop><x:a/></d:prop></d:set></d:propertyupdate>',
            );
            self::fail('DOCTYPE must be rejected');
        } catch (BadRequestException) {
        }

        $body = '<!--note--><d:propfind xmlns:d="DAV:"><d:propname/></d:propfind>';
        $request = DavXml::parsePropfind($body);
        self::assertSame(PropfindRequest::MODE_PROPNAME, $request->mode);
    }

    public function testParseResultsAreReusedForRepeatedBodies(): void
    {
        $body = '<d:lockinfo xmlns:d="DAV:"><d:lockscope><d:shared/></d:lockscope>'
            . '<d:locktype><d:write/></d:locktype></d:lockinfo>';
        self::assertSame(DavXml::parseLockInfo($body), DavXml::parseLockInfo($body));

        $propfindBody = '<d:propfind xmlns:d="DAV:" xmlns:x="urn:repeat"><d:prop><x:a/></d:prop></d:propfind>';
        $first = DavXml::parsePropfind($propfindBody);
        $second = DavXml::parsePropfind($propfindBody);
        self::assertSame($first->mode, $second->mode);
        self::assertSame($first->properties[0]->namespace, $second->properties[0]->namespace);
        self::assertSame($first->properties[0]->name, $second->properties[0]->name);
    }

    public function testTrustedPropertyXmlIsEmittedWithoutRevalidation(): void
    {
        $response = new PropfindResponse(
            '/trusted',
            [new DavProperty(new PropertyName('urn:example', 'raw'), '<raw:value xmlns:raw="urn:raw">ok</raw:value>', true)],
        );
        $xml = DavXml::buildPropfindResponses([$response]);
        $xpath = $this->loadXml($xml);
        $xpath->registerNamespace('e', 'urn:example');
        $xpath->registerNamespace('raw', 'urn:raw');

        self::assertSame('ok', $xpath->evaluate('string(/d:multistatus/d:response/d:propstat/d:prop/e:raw/raw:value)'));
    }
}
