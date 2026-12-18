<?php

declare(strict_types=1);

namespace Renesans\Security;

final class PermissionsPolicy
{
    private const int CACHE_LIMIT = 1024;

    private const string FEATURE_PATTERN = '/^[a-z][a-z0-9-]*$/';

    private const string ORIGIN_PATTERN = '/^[a-z][a-z0-9+.-]*:\/\/[^\s"\'`;,\\\\()]+$/i';

    /**
     * @var array<string, string>
     */
    private static array $featureCache = [];

    /**
     * @var array<string, string>
     */
    private static array $allowlistCache = [];

    /**
     * @var array<string, string>
     */
    private static array $originCache = [];

    /**
     * @var array<string, string>
     */
    private array $features = [];

    private ?string $toStringCache = null;

    /**
     * @param array<string, string|list<string>> $features
     */
    public function __construct(array $features = [])
    {
        foreach ($features as $feature => $allowlist) {
            $this->features[self::normalizeFeature($feature)] = self::normalizeAllowlist($allowlist);
        }
    }

    public static function fromString(string $header): self
    {
        if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $header) === 1) {
            throw new InvalidSecurityHeaderException('Permissions-Policy header contains control characters.');
        }

        $trimmed = trim($header);

        if ($trimmed === '') {
            return new self();
        }

        $policy = new self();

        foreach (self::splitTopLevel($trimmed) as $item) {
            if ($item === '') {
                throw new InvalidSecurityHeaderException('Malformed Permissions-Policy item.');
            }

            $equal = strpos($item, '=');

            if ($equal === false) {
                throw new InvalidSecurityHeaderException('Permissions-Policy item must contain "=".');
            }

            $feature = trim(substr($item, 0, $equal));
            $allowlist = trim(substr($item, $equal + 1));

            if ($allowlist === '') {
                throw new InvalidSecurityHeaderException('Permissions-Policy allowlist must not be empty.');
            }

            $policy->features[self::normalizeFeature($feature)] = self::normalizeAllowlist($allowlist);
        }

        $policy->toStringCache = null;

        return $policy;
    }

    /**
     * @param string|list<string> $allowlist
     */
    public function feature(string $feature, string|array $allowlist = []): self
    {
        $name = self::normalizeFeature($feature);
        $normalized = self::normalizeAllowlist($allowlist);
        $clone = clone $this;
        $clone->features[$name] = $normalized;
        $clone->toStringCache = null;

        return $clone;
    }

    public function disable(string $feature): self
    {
        return $this->feature($feature, '()');
    }

    public function allowSelf(string $feature): self
    {
        return $this->feature($feature, 'self');
    }

    public function allowAll(string $feature): self
    {
        return $this->feature($feature, '*');
    }

    public function hasFeature(string $feature): bool
    {
        return isset($this->features[strtolower(trim($feature))]);
    }

    /**
     * @return array<string, string>
     */
    public function getFeatures(): array
    {
        return $this->features;
    }

    public function isEmpty(): bool
    {
        return $this->features === [];
    }

    public function toString(): string
    {
        if ($this->toStringCache !== null) {
            return $this->toStringCache;
        }

        if ($this->features === []) {
            return $this->toStringCache = '';
        }

        $segments = [];

        foreach ($this->features as $feature => $allowlist) {
            $segments[] = $feature . '=' . $allowlist;
        }

        return $this->toStringCache = implode(', ', $segments);
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    private static function normalizeFeature(string $feature): string
    {
        if (array_key_exists($feature, self::$featureCache)) {
            return self::$featureCache[$feature];
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $feature) === 1) {
            throw new InvalidSecurityHeaderException('Permissions-Policy feature name contains control characters.');
        }

        $normalized = strtolower(trim($feature));

        if (preg_match(self::FEATURE_PATTERN, $normalized) !== 1) {
            throw new InvalidSecurityHeaderException('Invalid Permissions-Policy feature name.');
        }

        if (strlen($feature) <= 256 && count(self::$featureCache) < self::CACHE_LIMIT) {
            self::$featureCache[$feature] = $normalized;
        }

        return $normalized;
    }

    /**
     * @param string|list<string> $allowlist
     */
    private static function normalizeAllowlist(string|array $allowlist): string
    {
        if (is_array($allowlist)) {
            return self::normalizeTokens($allowlist);
        }

        if (array_key_exists($allowlist, self::$allowlistCache)) {
            return self::$allowlistCache[$allowlist];
        }

        $result = self::normalizeAllowlistString($allowlist);

        if (strlen($allowlist) <= 1024 && count(self::$allowlistCache) < self::CACHE_LIMIT) {
            self::$allowlistCache[$allowlist] = $result;
        }

        return $result;
    }

    private static function normalizeAllowlistString(string $allowlist): string
    {
        if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $allowlist) === 1) {
            throw new InvalidSecurityHeaderException('Permissions-Policy allowlist contains control characters.');
        }

        $value = trim($allowlist);

        if ($value === '' || $value === '()' || strtolower($value) === 'none') {
            return '()';
        }

        if ($value === '*') {
            return '*';
        }

        if ($value[0] === '(') {
            if (strlen($value) < 2 || $value[strlen($value) - 1] !== ')') {
                throw new InvalidSecurityHeaderException('Malformed Permissions-Policy allowlist.');
            }

            $value = substr($value, 1, -1);
        } else {
            if (str_contains($value, '(') || str_contains($value, ')')) {
                throw new InvalidSecurityHeaderException('Malformed Permissions-Policy allowlist.');
            }
        }

        $tokens = self::tokenizeAllowlist($value);

        if ($tokens === []) {
            return '()';
        }

        return self::normalizeTokens($tokens);
    }

    /**
     * @param list<string> $tokens
     */
    private static function normalizeTokens(array $tokens): string
    {
        if ($tokens === []) {
            return '()';
        }

        $normalized = [];

        foreach ($tokens as $token) {
            $normalized[] = self::normalizeOrigin($token);
        }

        if (count($normalized) === 1 && $normalized[0] === '*') {
            return '*';
        }

        return '(' . implode(' ', $normalized) . ')';
    }

    /**
     * @return list<string>
     */
    private static function tokenizeAllowlist(string $value): array
    {
        $length = strlen($value);
        $tokens = [];
        $index = 0;

        while ($index < $length) {
            while ($index < $length && ($value[$index] === ' ' || $value[$index] === "\t")) {
                $index++;
            }

            if ($index >= $length) {
                break;
            }

            $token = '';

            if ($value[$index] === '"') {
                $index++;
                $closed = false;

                while ($index < $length) {
                    $char = $value[$index];

                    if ($char === '\\') {
                        $index++;

                        if ($index >= $length) {
                            throw new InvalidSecurityHeaderException('Malformed escape in Permissions-Policy allowlist.');
                        }

                        $token .= $value[$index];
                        $index++;
                        continue;
                    }

                    if ($char === '"') {
                        $index++;
                        $closed = true;
                        break;
                    }

                    $token .= $char;
                    $index++;
                }

                if (!$closed || $token === '') {
                    throw new InvalidSecurityHeaderException('Malformed Permissions-Policy allowlist.');
                }

                $tokens[] = $token;

                if ($index < $length && $value[$index] !== ' ' && $value[$index] !== "\t") {
                    throw new InvalidSecurityHeaderException('Malformed Permissions-Policy allowlist.');
                }

                continue;
            }

            $start = $index;

            while ($index < $length && $value[$index] !== ' ' && $value[$index] !== "\t") {
                if ($value[$index] === '"' || $value[$index] === '(' || $value[$index] === ')') {
                    throw new InvalidSecurityHeaderException('Malformed Permissions-Policy allowlist token.');
                }

                $index++;
            }

            $tokens[] = substr($value, $start, $index - $start);
        }

        return $tokens;
    }

    private static function normalizeOrigin(string $origin): string
    {
        if (array_key_exists($origin, self::$originCache)) {
            return self::$originCache[$origin];
        }

        $result = self::normalizeOriginUncached($origin);

        if (strlen($origin) <= 512 && count(self::$originCache) < self::CACHE_LIMIT) {
            self::$originCache[$origin] = $result;
        }

        return $result;
    }

    private static function normalizeOriginUncached(string $origin): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $origin) === 1) {
            throw new InvalidSecurityHeaderException('Permissions-Policy origin contains control characters.');
        }

        $origin = trim($origin);
        $length = strlen($origin);

        if ($length >= 2) {
            $first = $origin[0];
            $last = $origin[$length - 1];

            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $origin = substr($origin, 1, -1);
            }
        }

        if ($origin === 'self' || $origin === "'self'") {
            return 'self';
        }

        if ($origin === '*') {
            return '*';
        }

        if (strpbrk($origin, " ;,`\\'\"") !== false) {
            throw new InvalidSecurityHeaderException('Permissions-Policy origin contains forbidden characters.');
        }

        if (preg_match(self::ORIGIN_PATTERN, $origin) !== 1) {
            throw new InvalidSecurityHeaderException('Invalid Permissions-Policy origin.');
        }

        return '"' . $origin . '"';
    }

    /**
     * @return list<string>
     */
    private static function splitTopLevel(string $value): array
    {
        $items = [];
        $length = strlen($value);
        $start = 0;
        $depth = 0;
        $quoted = false;
        $escaped = false;

        for ($index = 0; $index < $length; $index++) {
            $char = $value[$index];

            if ($quoted) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $quoted = false;
                }

                continue;
            }

            if ($char === '"') {
                $quoted = true;
                continue;
            }

            if ($char === '(') {
                $depth++;
                continue;
            }

            if ($char === ')') {
                $depth--;

                if ($depth < 0) {
                    throw new InvalidSecurityHeaderException('Unbalanced parentheses in Permissions-Policy.');
                }

                continue;
            }

            if ($char === ',' && $depth === 0) {
                $items[] = trim(substr($value, $start, $index - $start));
                $start = $index + 1;
                continue;
            }

            if ($depth === 0 && ($char === ';' || $char === '`')) {
                throw new InvalidSecurityHeaderException('Permissions-Policy header contains forbidden characters.');
            }
        }

        if ($quoted || $depth !== 0) {
            throw new InvalidSecurityHeaderException('Malformed Permissions-Policy header.');
        }

        $items[] = trim(substr($value, $start));

        return $items;
    }
}
