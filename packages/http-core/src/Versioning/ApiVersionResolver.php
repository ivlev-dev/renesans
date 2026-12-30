<?php

declare(strict_types=1);

namespace Renesans\Http\Versioning;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Internal\PathNormalizer;

/**
 * Resolves the requested API version from the configured sources in priority
 * order: X-API-Version header, Accept media type parameter (version=...),
 * and path prefix (/v1, /api/v1, configurable).
 */
final class ApiVersionResolver implements ApiVersionResolverInterface
{
    /** @var list<ApiVersionSource> */
    public const array DEFAULT_PRIORITY = [
        ApiVersionSource::Header,
        ApiVersionSource::Accept,
        ApiVersionSource::Path,
    ];

    /** @var list<string> */
    public const array DEFAULT_PATH_PATTERNS = [
        '/api/v{version}',
        '/v{version}',
    ];

    /** @var list<ApiVersionSource> */
    private readonly array $priority;

    /** @var list<array{pattern: string, regex: string}> */
    private readonly array $pathPatterns;

    /**
     * @param array<array-key, mixed> $priority
     * @param array<array-key, mixed> $pathPatterns
     */
    public function __construct(
        array $priority = self::DEFAULT_PRIORITY,
        private readonly string $headerName = 'X-API-Version',
        private readonly string $acceptParameter = 'version',
        array $pathPatterns = self::DEFAULT_PATH_PATTERNS,
    ) {
        if ($priority === []) {
            throw new InvalidArgumentException('API version resolver priority must not be empty');
        }

        $normalizedPriority = [];

        foreach ($priority as $source) {
            if (!$source instanceof ApiVersionSource) {
                throw new InvalidArgumentException('API version resolver priority must contain ApiVersionSource values');
            }

            if (!in_array($source, $normalizedPriority, true)) {
                $normalizedPriority[] = $source;
            }
        }

        if (trim($this->headerName) === '' || preg_match('/[\r\n]/', $this->headerName) === 1) {
            throw new InvalidArgumentException('Invalid API version header name');
        }

        if (trim($this->acceptParameter) === '') {
            throw new InvalidArgumentException('API version Accept parameter name must not be empty');
        }

        $compiledPatterns = [];

        foreach ($pathPatterns as $pattern) {
            if (!is_string($pattern) || $pattern === '' || $pattern[0] !== '/') {
                throw new InvalidArgumentException('API version path pattern must start with "/"');
            }

            if (!str_contains($pattern, '{version}') && !str_contains($pattern, '{major}')) {
                throw new InvalidArgumentException(
                    'API version path pattern must contain "{version}" or "{major}": ' . $pattern,
                );
            }

            $compiledPatterns[] = [
                'pattern' => $pattern,
                'regex' => self::compilePathPattern($pattern),
            ];
        }

        $this->priority = $normalizedPriority;
        $this->pathPatterns = $compiledPatterns;
    }

    public function resolve(ServerRequestInterface $request): ApiVersionResolution
    {
        foreach ($this->priority as $source) {
            $resolution = match ($source) {
                ApiVersionSource::Header => $this->resolveFromHeader($request),
                ApiVersionSource::Accept => $this->resolveFromAccept($request),
                ApiVersionSource::Path => $this->resolveFromPath($request),
                default => ApiVersionResolution::none(),
            };

            if ($resolution->error !== null) {
                return $resolution;
            }

            if ($resolution->version !== null) {
                return $resolution;
            }
        }

        return ApiVersionResolution::none();
    }

    private function resolveFromHeader(ServerRequestInterface $request): ApiVersionResolution
    {
        $raw = null;

        foreach ($request->getHeader($this->headerName) as $value) {
            $trimmed = trim($value);

            if ($trimmed !== '') {
                $raw = $trimmed;
                break;
            }
        }

        if ($raw === null) {
            return ApiVersionResolution::none();
        }

        try {
            return ApiVersionResolution::found(
                ApiVersion::parse($raw),
                ApiVersionSource::Header,
                $raw,
            );
        } catch (InvalidArgumentException $exception) {
            return ApiVersionResolution::invalid(ApiVersionSource::Header, $raw, $exception->getMessage());
        }
    }

    private function resolveFromAccept(ServerRequestInterface $request): ApiVersionResolution
    {
        $header = $request->getHeaderLine('Accept');

        if (trim($header) === '') {
            return ApiVersionResolution::none();
        }

        $parameter = strtolower($this->acceptParameter);

        foreach (explode(',', $header) as $mediaRange) {
            $parts = explode(';', $mediaRange);

            foreach (array_slice($parts, 1) as $segment) {
                $equals = strpos($segment, '=');

                if ($equals === false) {
                    continue;
                }

                $name = strtolower(trim(substr($segment, 0, $equals)));

                if ($name !== $parameter) {
                    continue;
                }

                $raw = trim(substr($segment, $equals + 1));

                if (strlen($raw) >= 2) {
                    $first = $raw[0];
                    $last = $raw[strlen($raw) - 1];

                    if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                        $raw = trim(substr($raw, 1, -1));
                    }
                }

                if ($raw === '') {
                    continue;
                }

                try {
                    return ApiVersionResolution::found(
                        ApiVersion::parse($raw),
                        ApiVersionSource::Accept,
                        $raw,
                    );
                } catch (InvalidArgumentException $exception) {
                    return ApiVersionResolution::invalid(ApiVersionSource::Accept, $raw, $exception->getMessage());
                }
            }
        }

        return ApiVersionResolution::none();
    }

    private function resolveFromPath(ServerRequestInterface $request): ApiVersionResolution
    {
        $path = PathNormalizer::normalize($request->getUri()->getPath());

        foreach ($this->pathPatterns as $entry) {
            $matches = [];

            if (preg_match($entry['regex'], $path, $matches) !== 1) {
                continue;
            }

            $raw = null;

            foreach (['version', 'major'] as $group) {
                if (isset($matches[$group])) {
                    $raw = (string) $matches[$group];
                    break;
                }
            }

            if ($raw === null) {
                continue;
            }

            try {
                return ApiVersionResolution::found(
                    ApiVersion::parse($raw),
                    ApiVersionSource::Path,
                    $raw,
                );
            } catch (InvalidArgumentException $exception) {
                return ApiVersionResolution::invalid(ApiVersionSource::Path, $raw, $exception->getMessage());
            }
        }

        return ApiVersionResolution::none();
    }

    private static function compilePathPattern(string $pattern): string
    {
        $parts = preg_split('/(\{version\}|\{major\})/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($parts === false) {
            throw new InvalidArgumentException('Unable to compile API version path pattern: ' . $pattern);
        }

        $regex = '';

        foreach ($parts as $part) {
            if ($part === '{version}') {
                $regex .= '(?P<version>\d+(?:\.\d+){0,2})';
                continue;
            }

            if ($part === '{major}') {
                $regex .= '(?P<major>\d+)';
                continue;
            }

            $regex .= preg_quote($part, '~');
        }

        return '~^' . $regex . '(?=/|$)~';
    }
}
