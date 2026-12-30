<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal;

use DOMCdataSection;
use DOMComment;
use DOMDocument;
use DOMElement;
use DOMProcessingInstruction;
use DOMText;
use InvalidArgumentException;
use Renesans\WebDav\DavProperty;
use Renesans\WebDav\Exceptions\BadRequestException;
use Renesans\WebDav\Exceptions\UnsupportedMediaTypeException;
use Renesans\WebDav\Lock;
use Renesans\WebDav\LockInfo;
use Renesans\WebDav\LockScope;
use Renesans\WebDav\PropfindRequest;
use Renesans\WebDav\PropfindResponse;
use Renesans\WebDav\PropertyName;
use Renesans\WebDav\PropertyResult;
use Renesans\WebDav\PropertyUpdate;
use Renesans\WebDav\PropertyUpdateItem;

final class DavXml
{
    public const DAV_NS = 'DAV:';
    private const XML_DECLARATION = '<?xml version="1.0" encoding="utf-8"?>';
    private const MULTISTATUS_OPEN = '<d:multistatus xmlns:d="DAV:">';
    private const SUPPORTED_LOCK_XML = '<d:lockentry><d:lockscope><d:exclusive/></d:lockscope><d:locktype><d:write/></d:locktype></d:lockentry>'
        . '<d:lockentry><d:lockscope><d:shared/></d:lockscope><d:locktype><d:write/></d:locktype></d:lockentry>';

    private const STATUS_REASONS = [
        200 => 'OK',
        201 => 'Created',
        204 => 'No Content',
        207 => 'Multi-Status',
        400 => 'Bad Request',
        403 => 'Forbidden',
        404 => 'Not Found',
        409 => 'Conflict',
        412 => 'Precondition Failed',
        423 => 'Locked',
        424 => 'Failed Dependency',
        500 => 'Internal Server Error',
        507 => 'Insufficient Storage',
    ];

    private const SIMPLE_XML_DECL = '<\\?xml\\s+version\\s*=\\s*(?:"1\\.[0-9]+"|\'1\\.[0-9]+\')(?:\\s+encoding\\s*=\\s*(?:"[Uu][Tt][Ff]-8"|\'[Uu][Tt][Ff]-8\'))?(?:\\s+standalone\\s*=\\s*(?:"(?:yes|no)"|\'(?:yes|no)\'))?\\s*\\?>';

    private const SIMPLE_NAME = '[A-Za-z_][A-Za-z0-9._-]*(?::[A-Za-z_][A-Za-z0-9._-]*)?';

    /**
     * @var array<string, PropfindRequest>
     */
    private static array $propfindCache = [];

    /**
     * @var array<string, PropertyUpdate>
     */
    private static array $proppatchCache = [];

    /**
     * @var array<string, LockInfo>
     */
    private static array $lockInfoCache = [];

    public static function parsePropfind(string $body): PropfindRequest
    {
        if ($body === '' || \trim($body) === '') {
            return new PropfindRequest(PropfindRequest::MODE_ALLPROP, []);
        }

        if (isset(self::$propfindCache[$body])) {
            return self::$propfindCache[$body];
        }

        $result = self::parsePropfindFast($body) ?? self::parsePropfindDom($body);

        if (\strlen($body) <= 4096 && \count(self::$propfindCache) < 64) {
            self::$propfindCache[$body] = $result;
        }

        return $result;
    }

    public static function parseProppatch(string $body): PropertyUpdate
    {
        if (isset(self::$proppatchCache[$body])) {
            return self::$proppatchCache[$body];
        }

        $result = self::parseProppatchFast($body) ?? self::parseProppatchDom($body);

        if (\strlen($body) <= 4096 && \count(self::$proppatchCache) < 64) {
            self::$proppatchCache[$body] = $result;
        }

        return $result;
    }

    public static function parseLockInfo(string $body): LockInfo
    {
        if (isset(self::$lockInfoCache[$body])) {
            return self::$lockInfoCache[$body];
        }

        $result = self::parseLockInfoFast($body) ?? self::parseLockInfoDom($body);

        if (\strlen($body) <= 4096 && \count(self::$lockInfoCache) < 64) {
            self::$lockInfoCache[$body] = $result;
        }

        return $result;
    }

    /**
     * @param list<PropfindResponse> $responses
     */
    public static function buildPropfindResponses(array $responses): string
    {
        $prefixes = [];
        $counter = 0;
        $body = '';

        foreach ($responses as $entry) {
            $body .= self::renderResponse($entry, $prefixes, $counter);
        }

        return self::assembleMultistatus($prefixes, $body);
    }

    /**
     * @param array<string, string> $prefixes
     */
    public static function assembleMultistatus(array $prefixes, string $body): string
    {
        return self::XML_DECLARATION . self::openMultistatus($prefixes) . $body . '</d:multistatus>';
    }

    public static function wrapPropfindResponse(
        string $href,
        string $propertiesXml,
        string $missingXml,
        bool $includeOk,
    ): string {
        $xml = '<d:response><d:href>' . self::escapeText($href) . '</d:href>';

        if ($includeOk) {
            $xml .= '<d:propstat><d:prop>' . $propertiesXml
                . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>';
        }

        if ($missingXml !== '') {
            $xml .= '<d:propstat><d:prop>' . $missingXml
                . '</d:prop><d:status>HTTP/1.1 404 Not Found</d:status></d:propstat>';
        }

        return $xml . '</d:response>';
    }

    /**
     * @param array<string, string> $prefixes
     */
    public static function propertyXml(
        PropertyName $name,
        ?string $content,
        bool $trustedXml,
        array &$prefixes,
        int &$counter,
    ): string {
        if (!PropertyName::isValidLocalName($name->name) || !PropertyName::isValidNamespace($name->namespace)) {
            throw new \InvalidArgumentException('Property name is not valid XML');
        }

        if ($name->namespace === '') {
            $qualifiedName = $name->name;
        } elseif ($name->namespace === self::DAV_NS) {
            $qualifiedName = 'd:' . $name->name;
        } else {
            $qualifiedName = self::qualifiedName($name, $prefixes, $counter);
        }

        if ($content === null) {
            return '<' . $qualifiedName . '/>';
        }

        $rendered = $trustedXml ? $content : self::renderInnerXml($content);

        if ($rendered === '') {
            return '<' . $qualifiedName . '/>';
        }

        return '<' . $qualifiedName . '>' . $rendered . '</' . $qualifiedName . '>';
    }

    /**
     * @param list<PropertyResult> $results
     */
    public static function buildProppatchResponse(string $href, array $results): string
    {
        $groups = [];

        foreach ($results as $result) {
            $groups[$result->status][] = $result->name;
        }

        $prefixes = [];
        $counter = 0;
        $body = '<d:response><d:href>' . self::escapeText($href) . '</d:href>';

        foreach ($groups as $status => $names) {
            $body .= '<d:propstat><d:prop>';

            foreach ($names as $name) {
                $body .= self::propertyXml($name, null, false, $prefixes, $counter);
            }

            $body .= '</d:prop><d:status>' . self::statusLine((int) $status) . '</d:status></d:propstat>';
        }

        $body .= '</d:response>';

        return self::assembleMultistatus($prefixes, $body);
    }

    public static function resourcetypeXml(bool $collection): string
    {
        return $collection ? '<d:collection/>' : '';
    }

    public static function supportedLockXml(): string
    {
        return self::SUPPORTED_LOCK_XML;
    }

    /**
     * @param list<Lock> $locks
     */
    public static function lockDiscoveryXml(array $locks, ?int $now = null): string
    {
        return self::renderLockDiscovery($locks, $now);
    }

    public static function buildLockResponse(Lock $lock, ?int $now = null): string
    {
        $inner = self::renderLockDiscovery([$lock], $now);
        $discovery = $inner === '' ? '<d:lockdiscovery/>' : '<d:lockdiscovery>' . $inner . '</d:lockdiscovery>';

        return self::XML_DECLARATION . '<d:prop xmlns:d="DAV:">' . $discovery . '</d:prop>';
    }

    public static function buildError(string $condition): string
    {
        if (\preg_match('/^[A-Za-z_][A-Za-z0-9._-]*$/', $condition) !== 1) {
            throw new InvalidArgumentException('Invalid XML condition name');
        }

        return self::XML_DECLARATION . '<d:error xmlns:d="DAV:"><d:' . $condition . '/></d:error>';
    }

    private static function parsePropfindFast(string $body): ?PropfindRequest
    {
        $root = self::matchSimpleRoot($body, 'propfind');

        if ($root === null) {
            return null;
        }

        $prefix = $root['prefix'];
        $namespaces = $root['namespaces'];
        $q = $prefix === '' ? '' : \preg_quote($prefix . ':', '~');
        $inner = $root['inner'];
        $position = 0;
        $length = \strlen($inner);
        $mode = null;
        $hasProp = false;
        $properties = [];
        $childPattern = '~\G<' . $q . '(allprop|propname|prop)\s*(?:/>|>(.*?)</' . $q . '\1\s*>)~s';

        while ($position < $length) {
            $position += \strspn($inner, " \t\n", $position);

            if ($position >= $length) {
                break;
            }

            if (\preg_match($childPattern, $inner, $match, 0, $position) !== 1) {
                return null;
            }

            $position += \strlen($match[0]);
            $localName = $match[1];

            if ($localName === 'allprop') {
                $mode = PropfindRequest::MODE_ALLPROP;

                continue;
            }

            if ($localName === 'propname') {
                $mode = PropfindRequest::MODE_PROPNAME;

                continue;
            }

            $hasProp = true;
            $propertiesContent = $match[2] ?? '';
            $propertyPosition = 0;
            $propertyLength = \strlen($propertiesContent);
            $propertyPattern = '~\G<(' . self::SIMPLE_NAME . ')\s*(?:/>|>\s*</\1\s*>)~';

            while ($propertyPosition < $propertyLength) {
                $propertyPosition += \strspn($propertiesContent, " \t\n", $propertyPosition);

                if ($propertyPosition >= $propertyLength) {
                    break;
                }

                if (\preg_match($propertyPattern, $propertiesContent, $propertyMatch, 0, $propertyPosition) !== 1) {
                    return null;
                }

                $propertyPosition += \strlen($propertyMatch[0]);
                $propertyName = self::resolveSimpleName($propertyMatch[1], $namespaces);

                if ($propertyName === null) {
                    return null;
                }

                $properties[] = $propertyName;
            }
        }

        if ($mode === null) {
            $mode = $hasProp ? PropfindRequest::MODE_PROP : PropfindRequest::MODE_ALLPROP;
        }

        if ($mode !== PropfindRequest::MODE_PROP) {
            $properties = [];
        }

        return new PropfindRequest($mode, $properties);
    }

    private static function parsePropfindDom(string $body): PropfindRequest
    {
        $document = self::loadDocument($body);
        $root = self::requireRoot($document, 'propfind');

        $mode = null;
        $properties = [];
        $hasProp = false;

        foreach (self::childElements($root) as $child) {
            if (!self::isDav($child)) {
                continue;
            }

            if ($child->localName === 'allprop') {
                $mode = PropfindRequest::MODE_ALLPROP;
            } elseif ($child->localName === 'propname') {
                $mode = PropfindRequest::MODE_PROPNAME;
            } elseif ($child->localName === 'prop') {
                $hasProp = true;
                foreach (self::childElements($child) as $propertyElement) {
                    $properties[] = new PropertyName(
                        $propertyElement->namespaceURI ?? '',
                        (string) $propertyElement->localName,
                    );
                }
            }
        }

        if ($mode === null) {
            $mode = $hasProp ? PropfindRequest::MODE_PROP : PropfindRequest::MODE_ALLPROP;
        }

        if ($mode !== PropfindRequest::MODE_PROP) {
            $properties = [];
        }

        return new PropfindRequest($mode, $properties);
    }

    private static function parseProppatchFast(string $body): ?PropertyUpdate
    {
        $root = self::matchSimpleRoot($body, 'propertyupdate');

        if ($root === null) {
            return null;
        }

        $prefix = $root['prefix'];
        $namespaces = $root['namespaces'];
        $q = $prefix === '' ? '' : \preg_quote($prefix . ':', '~');
        $inner = $root['inner'];
        $length = \strlen($inner);
        $position = 0;
        $items = [];
        $hasAction = false;
        $actionPattern = '~\G<' . $q . '(set|remove)\s*>\s*<' . $q . 'prop\s*>(.*?)</' . $q . 'prop\s*>\s*</' . $q . '\1\s*>~s';
        $propertyPattern = '~\G<(' . self::SIMPLE_NAME . ')\s*(?:/>|>([^<]*)</\1\s*>)~';

        while ($position < $length) {
            $position += \strspn($inner, " \t\n", $position);

            if ($position >= $length) {
                break;
            }

            if (\preg_match($actionPattern, $inner, $actionMatch, 0, $position) !== 1) {
                return null;
            }

            $position += \strlen($actionMatch[0]);
            $hasAction = true;
            $isSet = $actionMatch[1] === 'set';
            $propertiesContent = $actionMatch[2];
            $propertyPosition = 0;
            $propertyLength = \strlen($propertiesContent);

            while ($propertyPosition < $propertyLength) {
                $propertyPosition += \strspn($propertiesContent, " \t\n", $propertyPosition);

                if ($propertyPosition >= $propertyLength) {
                    break;
                }

                if (\preg_match($propertyPattern, $propertiesContent, $propertyMatch, 0, $propertyPosition) !== 1) {
                    return null;
                }

                $propertyPosition += \strlen($propertyMatch[0]);
                $name = self::resolveSimpleName($propertyMatch[1], $namespaces);

                if ($name === null) {
                    return null;
                }

                $xmlValue = $isSet ? self::escapeText($propertyMatch[2] ?? '') : '';
                $items[] = new PropertyUpdateItem($isSet, $name, $xmlValue);
            }
        }

        if (!$hasAction) {
            return null;
        }

        return new PropertyUpdate($items);
    }

    private static function parseProppatchDom(string $body): PropertyUpdate
    {
        $document = self::loadDocument($body);
        $root = self::requireRoot($document, 'propertyupdate');

        $items = [];
        $hasAction = false;

        foreach (self::childElements($root) as $action) {
            if (!self::isDav($action) || ($action->localName !== 'set' && $action->localName !== 'remove')) {
                throw new BadRequestException('Unexpected element in propertyupdate');
            }

            $hasAction = true;
            $isSet = $action->localName === 'set';
            $propElements = 0;

            foreach (self::childElements($action) as $actionChild) {
                if (!self::isDav($actionChild) || $actionChild->localName !== 'prop') {
                    throw new BadRequestException('Expected prop element');
                }

                $propElements++;

                foreach (self::childElements($actionChild) as $propertyElement) {
                    $name = new PropertyName(
                        $propertyElement->namespaceURI ?? '',
                        (string) $propertyElement->localName,
                    );
                    $xmlValue = $isSet ? self::innerXml($propertyElement) : '';
                    $items[] = new PropertyUpdateItem($isSet, $name, $xmlValue);
                }
            }

            if ($propElements !== 1) {
                throw new BadRequestException('Each action must contain exactly one prop element');
            }
        }

        if (!$hasAction) {
            throw new BadRequestException('propertyupdate must contain set or remove');
        }

        return new PropertyUpdate($items);
    }

    private static function parseLockInfoFast(string $body): ?LockInfo
    {
        $root = self::matchSimpleRoot($body, 'lockinfo');

        if ($root === null) {
            return null;
        }

        $prefix = $root['prefix'];
        $q = $prefix === '' ? '' : \preg_quote($prefix . ':', '~');
        $inner = $root['inner'];
        $length = \strlen($inner);
        $position = 0;
        $scope = null;
        $hasLockType = false;
        $ownerXml = '';
        $childPattern = '~\G<' . $q . '(lockscope|locktype|owner)\s*(?:/>|>(.*?)</' . $q . '\1\s*>)~s';

        while ($position < $length) {
            $position += \strspn($inner, " \t\n", $position);

            if ($position >= $length) {
                break;
            }

            if (\preg_match($childPattern, $inner, $match, 0, $position) !== 1) {
                return null;
            }

            $position += \strlen($match[0]);
            $localName = $match[1];
            $content = $match[2] ?? '';

            if ($localName === 'lockscope') {
                if (\preg_match('~\A\s*<' . $q . '(exclusive|shared)\s*/>\s*\z~', $content, $scopeMatch) !== 1) {
                    return null;
                }

                $scope = $scopeMatch[1] === 'exclusive' ? LockScope::Exclusive : LockScope::Shared;

                continue;
            }

            if ($localName === 'locktype') {
                if (\preg_match('~\A\s*<' . $q . 'write\s*/>\s*\z~', $content) !== 1) {
                    return null;
                }

                $hasLockType = true;

                continue;
            }

            if (\str_contains($content, '<')) {
                return null;
            }

            $ownerXml = self::escapeText($content);
        }

        if ($scope === null || !$hasLockType) {
            return null;
        }

        return new LockInfo($scope, $ownerXml);
    }

    /**
     * @return array{prefix: string, namespaces: array<string, string>, inner: string}|null
     */
    private static function matchSimpleRoot(string $body, string $expectedLocal): ?array
    {
        if (
            $body === ''
            || \str_contains($body, '<!')
            || \str_contains($body, '&')
            || \str_contains($body, "\r")
            || \preg_match('/[^\x09\x0A\x20-\x7E]/', $body) === 1
        ) {
            return null;
        }

        $pattern = '~\A(?:' . self::SIMPLE_XML_DECL . '\s*)?\s*<(' . self::SIMPLE_NAME . ')'
            . '((?:\s+xmlns(?::[A-Za-z_][A-Za-z0-9._-]*)?\s*=\s*(?:"[^"<\t\n]*"|\'[^\'<\t\n]*\'))*)'
            . '\s*(?:/>|>(.*)</\1\s*>)\s*\z~s';

        if (\preg_match($pattern, $body, $match) !== 1) {
            return null;
        }

        $namespaces = self::parseSimpleNamespaces($match[2]);

        if ($namespaces === null) {
            return null;
        }

        $name = $match[1];
        $colon = \strpos($name, ':');

        if ($colon === false) {
            $prefix = '';
            $localName = $name;
            $namespace = $namespaces[''] ?? '';
        } else {
            $prefix = \substr($name, 0, $colon);
            $localName = \substr($name, $colon + 1);

            if (
                $prefix === ''
                || $prefix === 'xmlns'
                || !\array_key_exists($prefix, $namespaces)
                || $namespaces[$prefix] === ''
            ) {
                return null;
            }

            $namespace = $namespaces[$prefix];
        }

        if ($localName !== $expectedLocal || $namespace !== self::DAV_NS) {
            return null;
        }

        return [
            'prefix' => $prefix,
            'namespaces' => $namespaces,
            'inner' => $match[3] ?? '',
        ];
    }

    /**
     * @return array<string, string>|null
     */
    private static function parseSimpleNamespaces(string $attributes): ?array
    {
        $namespaces = [];
        $length = \strlen($attributes);
        $position = 0;

        while ($position < $length) {
            if (
                \preg_match(
                    '~\G\s+xmlns(?::([A-Za-z_][A-Za-z0-9._-]*))?\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~',
                    $attributes,
                    $match,
                    0,
                    $position,
                ) !== 1
            ) {
                return null;
            }

            $position += \strlen($match[0]);
            $prefix = $match[1] ?? '';
            $value = ($match[2] ?? '') . ($match[3] ?? '');

            if (\str_contains($value, "\t") || \str_contains($value, "\n")) {
                return null;
            }

            if ($prefix === '') {
                if (\array_key_exists('', $namespaces)) {
                    return null;
                }

                $namespaces[''] = $value;

                continue;
            }

            if (
                $prefix === 'xmlns'
                || $value === ''
                || \array_key_exists($prefix, $namespaces)
            ) {
                return null;
            }

            if ($prefix === 'xml' && $value !== 'http://www.w3.org/XML/1998/namespace') {
                return null;
            }

            $namespaces[$prefix] = $value;
        }

        return $namespaces;
    }

    /**
     * @param array<string, string> $namespaces
     */
    private static function resolveSimpleName(string $name, array $namespaces): ?PropertyName
    {
        $colon = \strpos($name, ':');

        if ($colon === false) {
            return new PropertyName($namespaces[''] ?? '', $name);
        }

        $prefix = \substr($name, 0, $colon);
        $localName = \substr($name, $colon + 1);

        if (
            $prefix === ''
            || $prefix === 'xmlns'
            || !\array_key_exists($prefix, $namespaces)
            || $namespaces[$prefix] === ''
        ) {
            return null;
        }

        return new PropertyName($namespaces[$prefix], $localName);
    }

    private static function parseLockInfoDom(string $body): LockInfo
    {
        $document = self::loadDocument($body);
        $root = self::requireRoot($document, 'lockinfo');

        $scope = null;
        $hasLockType = false;
        $ownerXml = '';

        foreach (self::childElements($root) as $child) {
            if (!self::isDav($child)) {
                continue;
            }

            if ($child->localName === 'lockscope') {
                $scope = self::parseLockScope($child);
            } elseif ($child->localName === 'locktype') {
                $hasLockType = true;
                $typeElements = self::childElements($child);
                if (\count($typeElements) !== 1) {
                    throw new BadRequestException('Invalid locktype');
                }
                $type = $typeElements[0];
                if (!self::isDav($type) || $type->localName !== 'write') {
                    throw new UnsupportedMediaTypeException('Only write locks are supported');
                }
            } elseif ($child->localName === 'owner') {
                $ownerXml = self::innerXml($child);
            }
        }

        if ($scope === null) {
            throw new BadRequestException('Missing lockscope');
        }

        if (!$hasLockType) {
            throw new BadRequestException('Missing locktype');
        }

        return new LockInfo($scope, $ownerXml);
    }

    private static function loadDocument(string $body): DOMDocument
    {
        if ($body === '' || \trim($body) === '') {
            throw new BadRequestException('Empty XML body');
        }

        $previous = \libxml_use_internal_errors(true);
        \libxml_clear_errors();

        try {
            $document = new DOMDocument();
            $loaded = $document->loadXML($body, \LIBXML_NONET);
        } finally {
            \libxml_clear_errors();
            \libxml_use_internal_errors($previous);
        }

        if (!$loaded || $document->documentElement === null) {
            throw new BadRequestException('Invalid XML');
        }

        if ($document->doctype !== null) {
            throw new BadRequestException('DOCTYPE is not allowed');
        }

        return $document;
    }

    private static function requireRoot(DOMDocument $document, string $localName): DOMElement
    {
        $root = $document->documentElement;
        if ($root === null || $root->namespaceURI !== self::DAV_NS || $root->localName !== $localName) {
            throw new BadRequestException('Unexpected root element');
        }

        return $root;
    }

    private static function isDav(DOMElement $element): bool
    {
        return $element->namespaceURI === self::DAV_NS;
    }

    /**
     * @return list<DOMElement>
     */
    private static function childElements(DOMElement $parent): array
    {
        $elements = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $elements[] = $child;
            }
        }

        return $elements;
    }

    private static function parseLockScope(DOMElement $element): LockScope
    {
        $children = self::childElements($element);
        if (\count($children) !== 1) {
            throw new BadRequestException('Invalid lockscope');
        }

        $child = $children[0];
        if (!self::isDav($child)) {
            throw new BadRequestException('Invalid lockscope');
        }

        return match ($child->localName) {
            'exclusive' => LockScope::Exclusive,
            'shared' => LockScope::Shared,
            default => throw new BadRequestException('Invalid lockscope'),
        };
    }

    private static function innerXml(DOMElement $element): string
    {
        $document = $element->ownerDocument;
        if ($document === null) {
            return '';
        }

        $xml = '';
        $isolated = null;

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                if ($isolated === null) {
                    $isolated = self::newDocument();
                }

                $imported = $isolated->importNode($child, true);
                $isolated->appendChild($imported);
                $serialized = $isolated->saveXML($imported);
                if ($serialized !== false) {
                    $xml .= $serialized;
                }
                $isolated->removeChild($imported);
            } elseif ($child instanceof DOMComment || $child instanceof DOMProcessingInstruction) {
                $serialized = $document->saveXML($child);
                if ($serialized !== false) {
                    $xml .= $serialized;
                }
            } elseif ($child instanceof DOMCdataSection || $child instanceof DOMText) {
                $xml .= \htmlspecialchars($child->data, \ENT_XML1 | \ENT_QUOTES, 'UTF-8');
            }
        }

        return $xml;
    }

    private static function newDocument(): DOMDocument
    {
        return new DOMDocument('1.0', 'utf-8');
    }

    /**
     * @param array<string, string> $prefixes
     */
    private static function renderResponse(PropfindResponse $entry, array &$prefixes, int &$counter): string
    {
        $propertiesXml = '';

        if ($entry->properties !== [] || $entry->missing === []) {
            if ($entry->propname) {
                foreach ($entry->properties as $property) {
                    $propertiesXml .= self::propertyXml($property->name, null, false, $prefixes, $counter);
                }
            } else {
                foreach ($entry->properties as $property) {
                    $propertiesXml .= self::propertyXml(
                        $property->name,
                        $property->xmlValue,
                        $property->trustedXml,
                        $prefixes,
                        $counter,
                    );
                }
            }
        }

        $missingXml = '';

        foreach ($entry->missing as $missingName) {
            $missingXml .= self::propertyXml($missingName, null, false, $prefixes, $counter);
        }

        return self::wrapPropfindResponse(
            $entry->href,
            $propertiesXml,
            $missingXml,
            $entry->properties !== [] || $entry->missing === [],
        );
    }

    /**
     * @param array<string, string> $prefixes
     */
    private static function qualifiedName(PropertyName $name, array &$prefixes, int &$counter): string
    {
        $namespace = $name->namespace;

        if ($namespace === '') {
            return $name->name;
        }

        if ($namespace === self::DAV_NS) {
            return 'd:' . $name->name;
        }

        $prefix = $prefixes[$namespace] ?? null;

        if ($prefix === null) {
            $counter++;
            $prefix = 'ns' . $counter;
            $prefixes[$namespace] = $prefix;
        }

        return $prefix . ':' . $name->name;
    }

    /**
     * @param array<string, string> $prefixes
     */
    private static function openMultistatus(array $prefixes): string
    {
        if ($prefixes === []) {
            return self::MULTISTATUS_OPEN;
        }

        $attributes = ' xmlns:d="' . self::DAV_NS . '"';

        foreach ($prefixes as $namespace => $prefix) {
            $attributes .= ' xmlns:' . $prefix . '="' . self::escapeAttribute($namespace) . '"';
        }

        return '<d:multistatus' . $attributes . '>';
    }

    /**
     * @param list<Lock> $locks
     */
    private static function renderLockDiscovery(array $locks, ?int $now): string
    {
        if ($locks === []) {
            return '';
        }

        $currentTime = $now ?? \time();
        $xml = '';

        foreach ($locks as $lock) {
            $scope = $lock->scope === LockScope::Exclusive ? 'exclusive' : 'shared';
            $owner = '';

            if ($lock->ownerXml !== '') {
                $owner = '<d:owner>' . self::renderInnerXml($lock->ownerXml) . '</d:owner>';
            }

            $remaining = $lock->expiresAt === null
                ? $lock->timeout
                : \max(0, $lock->expiresAt - $currentTime);

            $xml .= '<d:activelock>'
                . '<d:locktype><d:write/></d:locktype>'
                . '<d:lockscope><d:' . $scope . '/></d:lockscope>'
                . '<d:depth>' . ($lock->isDeep() ? 'infinity' : '0') . '</d:depth>'
                . $owner
                . '<d:timeout>Second-' . $remaining . '</d:timeout>'
                . '<d:locktoken><d:href>' . self::escapeText($lock->token) . '</d:href></d:locktoken>'
                . '<d:lockroot><d:href>' . self::escapeText($lock->path) . '</d:href></d:lockroot>'
                . '</d:activelock>';
        }

        return $xml;
    }

    private static function statusLine(int $status): string
    {
        $reason = self::STATUS_REASONS[$status] ?? '';

        return \trim('HTTP/1.1 ' . $status . ' ' . $reason);
    }

    private static function renderInnerXml(string $xmlValue): string
    {
        if ($xmlValue === '') {
            return '';
        }

        if (\strpbrk($xmlValue, '<&') === false) {
            return self::escapeText($xmlValue);
        }

        if (self::isWellFormedFragment($xmlValue)) {
            return $xmlValue;
        }

        return self::escapeText($xmlValue);
    }

    /**
     * @var array<string, bool>
     */
    private static array $fragmentValidity = [];

    private static function isWellFormedFragment(string $xmlValue): bool
    {
        if (isset(self::$fragmentValidity[$xmlValue])) {
            return self::$fragmentValidity[$xmlValue];
        }

        $parser = \xml_parser_create('UTF-8');
        $wrapped = '<dav-fragment>' . $xmlValue . '</dav-fragment>';
        $valid = \xml_parse($parser, $wrapped, true) === 1;

        if (\strlen($xmlValue) <= 4096 && \count(self::$fragmentValidity) < 256) {
            self::$fragmentValidity[$xmlValue] = $valid;
        }

        return $valid;
    }

    private static function escapeText(string $value): string
    {
        if (\strpbrk($value, '&<>"\'') === false) {
            return $value;
        }

        return \htmlspecialchars($value, \ENT_XML1 | \ENT_QUOTES, 'UTF-8');
    }

    private static function escapeAttribute(string $value): string
    {
        if (\strpbrk($value, '&<>"\'') === false) {
            return $value;
        }

        return \htmlspecialchars($value, \ENT_XML1 | \ENT_QUOTES, 'UTF-8');
    }
}
