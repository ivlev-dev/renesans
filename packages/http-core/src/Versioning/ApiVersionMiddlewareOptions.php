<?php

declare(strict_types=1);

namespace Renesans\Http\Versioning;

use InvalidArgumentException;

final readonly class ApiVersionMiddlewareOptions
{
    /** @var list<ApiVersion> */
    public array $supported;

    /** @var array<string, ApiDeprecation> */
    public array $deprecated;

    public ?ApiVersion $defaultVersion;

    public string $attributeName;

    public string $responseHeaderName;

    public bool $enabled;

    public bool $addHeaderToResponses;

    public int $unsupportedStatus;

    public int $invalidFormatStatus;

    /**
     * @param list<string|ApiVersion> $supported
     * @param array<array-key, ApiDeprecation|array<string, mixed>|string> $deprecated
     */
    public function __construct(
        array $supported = [],
        array $deprecated = [],
        string|ApiVersion|null $defaultVersion = null,
        string $attributeName = 'api_version',
        string $responseHeaderName = 'X-API-Version',
        int $unsupportedStatus = 406,
        int $invalidFormatStatus = 400,
        bool $enabled = true,
        bool $addHeaderToResponses = true,
    ) {
        $normalizedSupported = [];

        foreach ($supported as $entry) {
            $version = self::parseVersion($entry, 'supported');

            if (!self::containsVersion($normalizedSupported, $version)) {
                $normalizedSupported[] = $version;
            }
        }

        $normalizedDeprecated = [];

        foreach ($deprecated as $key => $config) {
            if (!is_string($key) || trim($key) === '') {
                throw new InvalidArgumentException('Deprecated API version key must be a non-empty string');
            }

            $version = self::parseVersion($key, 'deprecated');

            if ($config instanceof ApiDeprecation) {
                $deprecation = $config;
            } elseif (is_array($config)) {
                $deprecation = ApiDeprecation::fromArray($config);
            } elseif (is_string($config)) {
                $deprecation = new ApiDeprecation($config);
            } else {
                throw new InvalidArgumentException(
                    'Deprecated API version "' . $key . '" must be an ApiDeprecation, array or sunset string',
                );
            }

            $normalizedDeprecated[(string) $version] = $deprecation;
        }

        $normalizedDefault = null;

        if ($defaultVersion !== null) {
            $normalizedDefault = self::parseVersion($defaultVersion, 'default');

            if (
                $normalizedSupported !== []
                && !self::containsVersion($normalizedSupported, $normalizedDefault)
                && !isset($normalizedDeprecated[(string) $normalizedDefault])
            ) {
                throw new InvalidArgumentException(
                    'Default API version "' . $normalizedDefault . '" is not listed in supported versions',
                );
            }
        }

        self::assertHeaderName($responseHeaderName, 'responseHeaderName');
        self::assertHeaderName($attributeName, 'attributeName', false);

        if ($unsupportedStatus < 400 || $unsupportedStatus > 599) {
            throw new InvalidArgumentException('Unsupported API version status must be between 400 and 599');
        }

        if ($invalidFormatStatus < 400 || $invalidFormatStatus > 599) {
            throw new InvalidArgumentException('Invalid API version status must be between 400 and 599');
        }

        $this->supported = $normalizedSupported;
        $this->deprecated = $normalizedDeprecated;
        $this->defaultVersion = $normalizedDefault;
        $this->attributeName = $attributeName;
        $this->responseHeaderName = $responseHeaderName;
        $this->unsupportedStatus = $unsupportedStatus;
        $this->invalidFormatStatus = $invalidFormatStatus;
        $this->enabled = $enabled;
        $this->addHeaderToResponses = $addHeaderToResponses;
    }

    /**
     * @param array<array-key, mixed> $options
     */
    public static function fromArray(array $options): self
    {
        $mapping = [
            'supported' => 'supported',
            'deprecated' => 'deprecated',
            'defaultVersion' => 'defaultVersion',
            'default_version' => 'defaultVersion',
            'default' => 'defaultVersion',
            'attributeName' => 'attributeName',
            'attribute_name' => 'attributeName',
            'responseHeaderName' => 'responseHeaderName',
            'response_header_name' => 'responseHeaderName',
            'unsupportedStatus' => 'unsupportedStatus',
            'unsupported_status' => 'unsupportedStatus',
            'invalidFormatStatus' => 'invalidFormatStatus',
            'invalid_format_status' => 'invalidFormatStatus',
            'enabled' => 'enabled',
            'addHeaderToResponses' => 'addHeaderToResponses',
            'add_header_to_responses' => 'addHeaderToResponses',
        ];

        $values = [];

        foreach ($options as $key => $value) {
            if (!is_string($key) || !isset($mapping[$key])) {
                throw new InvalidArgumentException('Unknown API version middleware option: ' . (string) $key);
            }

            $values[$mapping[$key]] = $value;
        }

        $supported = $values['supported'] ?? [];
        $deprecated = $values['deprecated'] ?? [];
        $defaultVersion = $values['defaultVersion'] ?? null;
        $attributeName = $values['attributeName'] ?? 'api_version';
        $responseHeaderName = $values['responseHeaderName'] ?? 'X-API-Version';
        $unsupportedStatus = $values['unsupportedStatus'] ?? 406;
        $invalidFormatStatus = $values['invalidFormatStatus'] ?? 400;
        $enabled = $values['enabled'] ?? true;
        $addHeaderToResponses = $values['addHeaderToResponses'] ?? true;

        if (!is_array($supported) || !is_array($deprecated)) {
            throw new InvalidArgumentException('API version supported/deprecated options must be arrays');
        }

        if ($defaultVersion !== null && !is_string($defaultVersion) && !$defaultVersion instanceof ApiVersion) {
            throw new InvalidArgumentException('API version defaultVersion must be a string, ApiVersion or null');
        }

        if (
            !is_string($attributeName)
            || !is_string($responseHeaderName)
            || !is_int($unsupportedStatus)
            || !is_int($invalidFormatStatus)
            || !is_bool($enabled)
            || !is_bool($addHeaderToResponses)
        ) {
            throw new InvalidArgumentException('Invalid API version middleware option type');
        }

        /** @var list<string|ApiVersion> $supportedList */
        $supportedList = array_values($supported);
        /** @var array<array-key, ApiDeprecation|array<string, mixed>|string> $deprecatedMap */
        $deprecatedMap = $deprecated;

        return new self(
            supported: $supportedList,
            deprecated: $deprecatedMap,
            defaultVersion: $defaultVersion,
            attributeName: $attributeName,
            responseHeaderName: $responseHeaderName,
            unsupportedStatus: $unsupportedStatus,
            invalidFormatStatus: $invalidFormatStatus,
            enabled: $enabled,
            addHeaderToResponses: $addHeaderToResponses,
        );
    }

    public function isSupported(ApiVersion $version): bool
    {
        if ($this->supported === []) {
            return true;
        }

        if (isset($this->deprecated[(string) $version])) {
            return true;
        }

        return self::containsVersion($this->supported, $version);
    }

    public function deprecationFor(ApiVersion $version): ?ApiDeprecation
    {
        return $this->deprecated[(string) $version] ?? null;
    }

    /**
     * @return list<string>
     */
    public function supportedVersionStrings(): array
    {
        $result = [];

        foreach ($this->supported as $version) {
            $result[(string) $version] = true;
        }

        foreach (array_keys($this->deprecated) as $version) {
            $result[$version] = true;
        }

        return array_keys($result);
    }

    /**
     * @param list<ApiVersion> $versions
     */
    private static function containsVersion(array $versions, ApiVersion $version): bool
    {
        foreach ($versions as $candidate) {
            if ($candidate->equals($version)) {
                return true;
            }
        }

        return false;
    }

    private static function parseVersion(mixed $value, string $context): ApiVersion
    {
        if ($value instanceof ApiVersion) {
            return $value;
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException('API version ' . $context . ' entries must be strings or ApiVersion');
        }

        try {
            return ApiVersion::parse($value);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException(
                'Invalid API version in ' . $context . ': ' . $exception->getMessage(),
                0,
                $exception,
            );
        }
    }

    private static function assertHeaderName(string $name, string $option, bool $header = true): void
    {
        if (trim($name) === '' || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw new InvalidArgumentException('Invalid ' . $option . ' value');
        }

        if ($header && preg_match("/^[!#$%&'*+\\-.^_`|~0-9A-Za-z]+$/D", $name) !== 1) {
            throw new InvalidArgumentException('Invalid header name in ' . $option . ': ' . $name);
        }
    }
}
