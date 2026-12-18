<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal;

use Renesans\WebDav\DavProperty;
use Renesans\WebDav\DavResource;
use Renesans\WebDav\PropertyName;
use Renesans\WebDav\PropertyStoreInterface;
use Renesans\WebDav\PropfindRequest;

final class PropertyBuilder
{
    private const DAV_NAMESPACE = 'DAV:';

    /**
     * @var array<string, PropertyName>
     */
    private static array $sharedNames = [];

    private readonly PropertyName $resourcetype;

    private readonly PropertyName $displayname;

    private readonly PropertyName $supportedlock;

    private readonly PropertyName $lockdiscovery;

    private readonly PropertyName $getcontentlength;

    private readonly PropertyName $getcontenttype;

    private readonly PropertyName $getetag;

    private readonly PropertyName $getlastmodified;

    /**
     * @var array<string, array<string, DavProperty>>
     */
    private array $deadProperties = [];

    /**
     * @var array<string, array<string, DavProperty|null>>
     */
    private array $liveProperties = [];

    /**
     * @var array<string, list<PropertyName>>
     */
    private array $liveNames = [];

    /**
     * @var array<string, array{list<DavProperty>, list<PropertyName>}>
     */
    private array $allpropCache = [];

    /**
     * @var array<string, array{list<DavProperty>, list<PropertyName>}>
     */
    private array $propnameCache = [];

    private ?bool $hasLocks = null;

    /**
     * @var array<string, string>
     */
    private array $lockDiscoveryCache = [];

    private static ?string $supportedLockFragment = null;

    public function __construct(
        private readonly PropertyStoreInterface $properties,
        private readonly LockIndex $locks,
    ) {
        $this->resourcetype = self::sharedName('resourcetype');
        $this->displayname = self::sharedName('displayname');
        $this->supportedlock = self::sharedName('supportedlock');
        $this->lockdiscovery = self::sharedName('lockdiscovery');
        $this->getcontentlength = self::sharedName('getcontentlength');
        $this->getcontenttype = self::sharedName('getcontenttype');
        $this->getetag = self::sharedName('getetag');
        $this->getlastmodified = self::sharedName('getlastmodified');
    }

    /**
     * @return array{list<DavProperty>, list<PropertyName>}
     */
    public function build(DavResource $resource, PropfindRequest $request): array
    {
        $path = $resource->path;

        if ($request->mode === PropfindRequest::MODE_ALLPROP) {
            if (isset($this->allpropCache[$path])) {
                return $this->allpropCache[$path];
            }

            return $this->allpropCache[$path] = [$this->buildAllprop($resource), []];
        }

        if ($request->mode === PropfindRequest::MODE_PROPNAME) {
            if (isset($this->propnameCache[$path])) {
                return $this->propnameCache[$path];
            }

            $deadProperties = $this->deadPropertiesFor($path);
            $properties = [];

            foreach ($this->livePropertyNames($resource) as $liveName) {
                $properties[] = new DavProperty($liveName);
            }

            foreach ($deadProperties as $stored) {
                $properties[] = new DavProperty($stored->name);
            }

            return $this->propnameCache[$path] = [$properties, []];
        }

        $deadProperties = $this->deadPropertiesFor($path);
        $properties = [];
        $missing = [];

        foreach ($request->properties as $requestedName) {
            $liveProperty = $this->buildLiveProperty($requestedName, $resource);

            if ($liveProperty !== null) {
                $properties[] = $liveProperty;

                continue;
            }

            $key = $requestedName->key();

            if (isset($deadProperties[$key])) {
                $properties[] = $deadProperties[$key];

                continue;
            }

            $missing[] = $requestedName;
        }

        return [$properties, $missing];
    }

    /**
     * @param array<string, string> $prefixes
     */
    public function renderResponse(
        DavResource $resource,
        PropfindRequest $request,
        string $href,
        array &$prefixes,
        int &$counter,
    ): string {
        if ($request->mode === PropfindRequest::MODE_ALLPROP) {
            $propertiesXml = $this->renderAllprop($resource, $prefixes, $counter);

            return DavXml::wrapPropfindResponse($href, $propertiesXml, '', true);
        }

        if ($request->mode === PropfindRequest::MODE_PROPNAME) {
            $propertiesXml = $this->renderPropname($resource, $prefixes, $counter);

            return DavXml::wrapPropfindResponse($href, $propertiesXml, '', true);
        }

        $missingNames = [];
        $propertiesXml = $this->renderProp($resource, $request, $prefixes, $counter, $missingNames);
        $missingXml = '';

        foreach ($missingNames as $missingName) {
            $missingXml .= DavXml::propertyXml($missingName, null, false, $prefixes, $counter);
        }

        return DavXml::wrapPropfindResponse(
            $href,
            $propertiesXml,
            $missingXml,
            $propertiesXml !== '' || $missingNames === [],
        );
    }

    /**
     * @param array<string, string> $prefixes
     */
    private function renderAllprop(DavResource $resource, array &$prefixes, int &$counter): string
    {
        $path = $resource->path;
        $deadProperties = $this->deadPropertiesFor($path);
        $isCollection = $resource->isCollection();
        $xml = $isCollection ? '<d:resourcetype><d:collection/></d:resourcetype>' : '<d:resourcetype/>';

        $displayName = $resource->getName();

        if (\strpbrk($displayName, '&<>"\'') !== false) {
            $displayName = \htmlspecialchars($displayName, \ENT_XML1 | \ENT_QUOTES, 'UTF-8');
        }

        if ($displayName === '') {
            $xml .= '<d:displayname/>';
        } else {
            $xml .= '<d:displayname>' . $displayName . '</d:displayname>';
        }

        $xml .= self::$supportedLockFragment ??= '<d:supportedlock>'
            . DavXml::supportedLockXml()
            . '</d:supportedlock>';

        $hasLocks = $this->hasLocks ??= $this->locks->hasAnyLocks();
        $applicableLocks = $hasLocks ? $this->locks->getApplicableLocks($path) : [];
        $xml .= $applicableLocks === []
            ? '<d:lockdiscovery/>'
            : '<d:lockdiscovery>' . $this->lockDiscoveryXml($applicableLocks) . '</d:lockdiscovery>';

        if (!$isCollection) {
            if ($resource->contentLength !== null) {
                $xml .= '<d:getcontentlength>' . $resource->contentLength . '</d:getcontentlength>';
            }

            if ($resource->contentType !== null) {
                $contentType = $resource->contentType;

                if (\strpbrk($contentType, '&<>"\'') !== false) {
                    $contentType = \htmlspecialchars($contentType, \ENT_XML1 | \ENT_QUOTES, 'UTF-8');
                }

                if ($contentType === '') {
                    $xml .= '<d:getcontenttype/>';
                } else {
                    $xml .= '<d:getcontenttype>' . $contentType . '</d:getcontenttype>';
                }
            }
        }

        $etag = $resource->getQuotedEtag();

        if ($etag !== null) {
            if (\strpbrk($etag, '&<>"\'') !== false) {
                $etag = \htmlspecialchars($etag, \ENT_XML1 | \ENT_QUOTES, 'UTF-8');
            }

            if ($etag === '') {
                $xml .= '<d:getetag/>';
            } else {
                $xml .= '<d:getetag>' . $etag . '</d:getetag>';
            }
        }

        if ($resource->lastModified !== null) {
            $xml .= '<d:getlastmodified>'
                . HttpSupport::formatHttpDate($resource->lastModified)
                . '</d:getlastmodified>';
        }

        foreach ($deadProperties as $stored) {
            $xml .= DavXml::propertyXml($stored->name, $stored->xmlValue, $stored->trustedXml, $prefixes, $counter);
        }

        return $xml;
    }

    /**
     * @param array<string, string> $prefixes
     */
    private function renderPropname(DavResource $resource, array &$prefixes, int &$counter): string
    {
        $deadProperties = $this->deadPropertiesFor($resource->path);
        $xml = '';

        foreach ($this->livePropertyNames($resource) as $liveName) {
            $xml .= DavXml::propertyXml($liveName, null, false, $prefixes, $counter);
        }

        foreach ($deadProperties as $stored) {
            $xml .= DavXml::propertyXml($stored->name, null, false, $prefixes, $counter);
        }

        return $xml;
    }

    /**
     * @param array<string, string> $prefixes
     * @param list<PropertyName> $missingNames
     */
    private function renderProp(
        DavResource $resource,
        PropfindRequest $request,
        array &$prefixes,
        int &$counter,
        array &$missingNames,
    ): string {
        $path = $resource->path;
        $deadProperties = $this->deadPropertiesFor($path);
        $xml = '';

        foreach ($request->properties as $requestedName) {
            $value = $this->liveValue($requestedName, $resource);

            if ($value !== null) {
                $xml .= DavXml::propertyXml($requestedName, $value, true, $prefixes, $counter);

                continue;
            }

            $key = $requestedName->key();

            if (isset($deadProperties[$key])) {
                $stored = $deadProperties[$key];
                $xml .= DavXml::propertyXml(
                    $stored->name,
                    $stored->xmlValue,
                    $stored->trustedXml,
                    $prefixes,
                    $counter,
                );

                continue;
            }

            $missingNames[] = $requestedName;
        }

        return $xml;
    }

    private function liveValue(PropertyName $name, DavResource $resource): ?string
    {
        if ($name->namespace !== self::DAV_NAMESPACE) {
            return null;
        }

        return match ($name->name) {
            'resourcetype' => DavXml::resourcetypeXml($resource->isCollection()),
            'displayname' => self::escapeText($resource->getName()),
            'supportedlock' => DavXml::supportedLockXml(),
            'lockdiscovery' => $this->lockDiscoveryValue($resource->path),
            'getcontentlength' => $resource->isCollection() || $resource->contentLength === null
                ? null
                : (string) $resource->contentLength,
            'getcontenttype' => $resource->isCollection() || $resource->contentType === null
                ? null
                : self::escapeText($resource->contentType),
            'getetag' => ($etag = $resource->getQuotedEtag()) === null
                ? null
                : self::escapeText($etag),
            'getlastmodified' => $resource->lastModified === null
                ? null
                : HttpSupport::formatHttpDate($resource->lastModified),
            default => null,
        };
    }

    private function lockDiscoveryValue(string $path): string
    {
        $applicableLocks = $this->applicableLocks($path);

        return $applicableLocks === [] ? '' : $this->lockDiscoveryXml($applicableLocks);
    }

    /**
     * @param list<\Renesans\WebDav\Lock> $locks
     */
    private function lockDiscoveryXml(array $locks): string
    {
        $key = '';

        foreach ($locks as $lock) {
            $key .= $lock->token . "\0";
        }

        return $this->lockDiscoveryCache[$key] ??= DavXml::lockDiscoveryXml($locks);
    }

    /**
     * @return list<DavProperty>
     */
    private function buildAllprop(DavResource $resource): array
    {
        $path = $resource->path;
        $deadProperties = $this->deadPropertiesFor($path);
        $properties = [];
        $isCollection = $resource->isCollection();

        $properties[] = new DavProperty(
            $this->resourcetype,
            $isCollection ? '<d:collection/>' : '',
            true,
        );
        $properties[] = new DavProperty(
            $this->displayname,
            self::escapeText($resource->getName()),
            true,
        );
        $properties[] = new DavProperty($this->supportedlock, DavXml::supportedLockXml(), true);

        $applicableLocks = $this->applicableLocks($path);
        $properties[] = new DavProperty(
            $this->lockdiscovery,
            $applicableLocks === [] ? '' : DavXml::lockDiscoveryXml($applicableLocks),
            true,
        );

        if (!$isCollection) {
            if ($resource->contentLength !== null) {
                $properties[] = new DavProperty($this->getcontentlength, (string) $resource->contentLength, true);
            }

            if ($resource->contentType !== null) {
                $properties[] = new DavProperty(
                    $this->getcontenttype,
                    self::escapeText($resource->contentType),
                    true,
                );
            }
        }

        $etag = $resource->getQuotedEtag();

        if ($etag !== null) {
            $properties[] = new DavProperty($this->getetag, self::escapeText($etag), true);
        }

        if ($resource->lastModified !== null) {
            $properties[] = new DavProperty(
                $this->getlastmodified,
                HttpSupport::formatHttpDate($resource->lastModified),
                true,
            );
        }

        foreach ($deadProperties as $stored) {
            $properties[] = $stored;
        }

        return $properties;
    }

    /**
     * @return array<string, DavProperty>
     */
    private function deadPropertiesFor(string $path): array
    {
        if (!\array_key_exists($path, $this->deadProperties)) {
            $map = [];

            foreach ($this->properties->get($path) as $property) {
                $map[$property->name->key()] = $property;
            }

            $this->deadProperties[$path] = $map;
        }

        return $this->deadProperties[$path];
    }

    /**
     * @return list<PropertyName>
     */
    private function livePropertyNames(DavResource $resource): array
    {
        $path = $resource->path;

        if (isset($this->liveNames[$path])) {
            return $this->liveNames[$path];
        }

        $names = [
            $this->resourcetype,
            $this->displayname,
            $this->supportedlock,
            $this->lockdiscovery,
        ];

        if (!$resource->isCollection()) {
            if ($resource->contentLength !== null) {
                $names[] = $this->getcontentlength;
            }

            if ($resource->contentType !== null) {
                $names[] = $this->getcontenttype;
            }
        }

        if ($resource->getQuotedEtag() !== null) {
            $names[] = $this->getetag;
        }

        if ($resource->lastModified !== null) {
            $names[] = $this->getlastmodified;
        }

        $this->liveNames[$path] = $names;

        return $names;
    }

    private function buildLiveProperty(PropertyName $name, DavResource $resource): ?DavProperty
    {
        $path = $resource->path;
        $key = $name->key();

        if (isset($this->liveProperties[$path]) && \array_key_exists($key, $this->liveProperties[$path])) {
            return $this->liveProperties[$path][$key];
        }

        if ($name->namespace !== self::DAV_NAMESPACE) {
            $this->liveProperties[$path][$key] = null;

            return null;
        }

        $etag = $resource->getQuotedEtag();

        $value = match ($name->name) {
            'resourcetype' => DavXml::resourcetypeXml($resource->isCollection()),
            'displayname' => self::escapeText($resource->getName()),
            'supportedlock' => DavXml::supportedLockXml(),
            'lockdiscovery' => $this->lockDiscoveryValue($path),
            'getcontentlength' => $resource->isCollection() || $resource->contentLength === null
                ? null
                : (string) $resource->contentLength,
            'getcontenttype' => $resource->isCollection() || $resource->contentType === null
                ? null
                : self::escapeText($resource->contentType),
            'getetag' => $etag === null
                ? null
                : self::escapeText($etag),
            'getlastmodified' => $resource->lastModified === null
                ? null
                : HttpSupport::formatHttpDate($resource->lastModified),
            default => null,
        };

        if ($value === null) {
            $this->liveProperties[$path][$key] = null;

            return null;
        }

        $property = new DavProperty($name, $value, true);
        $this->liveProperties[$path][$key] = $property;

        return $property;
    }

    /**
     * @return list<\Renesans\WebDav\Lock>
     */
    private function applicableLocks(string $path): array
    {
        if ($this->hasLocks === null) {
            $this->hasLocks = $this->locks->hasAnyLocks();
        }

        if (!$this->hasLocks) {
            return [];
        }

        return $this->locks->getApplicableLocks($path);
    }

    private static function sharedName(string $localName): PropertyName
    {
        return self::$sharedNames[$localName] ??= new PropertyName(self::DAV_NAMESPACE, $localName);
    }

    private static function escapeText(string $value): string
    {
        if (\strpbrk($value, '&<>"\'') === false) {
            return $value;
        }

        return \htmlspecialchars($value, \ENT_XML1 | \ENT_QUOTES, 'UTF-8');
    }
}
