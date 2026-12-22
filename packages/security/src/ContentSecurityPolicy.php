<?php

declare(strict_types=1);

namespace Renesans\Security;

final class ContentSecurityPolicy
{
    private const int CACHE_LIMIT = 1024;

    private const array KEYWORDS = [
        'self' => true,
        'none' => true,
        'unsafe-inline' => true,
        'unsafe-eval' => true,
        'strict-dynamic' => true,
        'unsafe-hashes' => true,
        'report-sample' => true,
        'unsafe-allow-redirects' => true,
        'wasm-unsafe-eval' => true,
        'inline-speculation-rules' => true,
        'trusted-types-eval' => true,
        'allowall' => true,
    ];

    private const string VALUE_PATTERN = '/^[A-Za-z0-9*_.:\[\]@$&()+\-=%\/?#~!]+$/';

    private const string QUOTED_KEYWORD_PATTERN = '/^[a-z0-9-]+$/';

    private const string NONCE_PATTERN = '/^nonce-[A-Za-z0-9+\/_-]+={0,2}$/';

    private const string HASH_PATTERN = '/^(?:sha256|sha384|sha512)-[A-Za-z0-9+\/_-]+={0,2}$/';

    /**
     * @var array<string, string>
     */
    private static array $directiveNameCache = [];

    /**
     * @var array<string, string>
     */
    private static array $valueCache = [];

    /**
     * @var array<string, list<string>>
     */
    private static array $splitCache = [];

    /**
     * @var array<string, list<string>>
     */
    private static array $valuesCache = [];

    /**
     * @var array<string, ContentSecurityPolicy>
     */
    private static array $parsedCache = [];

    private static int $parsedCacheBytes = 0;

    private const int PARSED_CACHE_LIMIT = 4096;

    private const int PARSED_CACHE_MAX_ENTRY_BYTES = 8192;

    private const int PARSED_CACHE_MAX_BYTES = 524288;

    /**
     * @var array<string, list<string>>
     */
    private array $directives = [];

    private bool $reportOnly = false;

    private ?string $nonce = null;

    private ?string $toStringCache = null;

    /**
     * @param array<string, string|list<string>|bool> $directives
     */
    public function __construct(array $directives = [], bool $reportOnly = false, ?string $nonce = null)
    {
        $normalized = [];

        foreach ($directives as $name => $values) {
            $directive = self::normalizeDirectiveName($name);

            if ($values === false) {
                continue;
            }

            if ($values === true) {
                $normalized[$directive] = [];
                continue;
            }

            $normalized[$directive] = self::normalizeValues($values);
        }

        if ($nonce !== null) {
            $nonce = (new CspNonce($nonce))->value;
        }

        $this->directives = $normalized;
        $this->reportOnly = $reportOnly;
        $this->nonce = $nonce;
    }

    public static function fromString(string $header, bool $reportOnly = false): self
    {
        if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $header) === 1) {
            throw new InvalidSecurityHeaderException('Content-Security-Policy header contains control characters.');
        }

        $trimmed = trim($header);

        if ($trimmed === '') {
            return new self([], $reportOnly);
        }

        $cacheKey = ($reportOnly ? 'R:' : 'P:') . $trimmed;

        if (isset(self::$parsedCache[$cacheKey])) {
            return clone self::$parsedCache[$cacheKey];
        }

        $policy = new self([], $reportOnly);

        foreach (explode(';', $trimmed) as $segment) {
            $segment = trim($segment);

            if ($segment === '') {
                continue;
            }

            $parts = self::splitWhitespace($segment);

            if ($parts === []) {
                continue;
            }

            $name = array_shift($parts);
            $directive = self::normalizeDirectiveName($name);
            $policy->directives[$directive] = self::normalizeValues($parts);
        }

        $policy->toStringCache = null;
        self::cacheParsedPolicy($cacheKey, $trimmed, $policy);

        return clone $policy;
    }

    private static function cacheParsedPolicy(string $cacheKey, string $trimmed, ContentSecurityPolicy $policy): void
    {
        if (strlen($trimmed) > self::PARSED_CACHE_MAX_ENTRY_BYTES) {
            return;
        }

        $entryBytes = strlen($cacheKey);

        while (
            self::$parsedCache !== []
            && (
                count(self::$parsedCache) >= self::PARSED_CACHE_LIMIT
                || self::$parsedCacheBytes + $entryBytes > self::PARSED_CACHE_MAX_BYTES
            )
        ) {
            foreach (self::$parsedCache as $oldKey => $_) {
                self::$parsedCacheBytes -= strlen($oldKey);
                unset(self::$parsedCache[$oldKey]);

                break;
            }
        }

        if (self::$parsedCacheBytes < 0) {
            self::$parsedCacheBytes = 0;
        }

        self::$parsedCache[$cacheKey] = $policy;
        self::$parsedCacheBytes += $entryBytes;
    }

    public static function nonceValue(string $nonce): string
    {
        $value = (new CspNonce($nonce))->value;

        return "'nonce-" . $value . "'";
    }

    public static function hashValue(string $algorithm, string $hash): string
    {
        $algorithm = strtolower(trim($algorithm));

        if ($algorithm !== 'sha256' && $algorithm !== 'sha384' && $algorithm !== 'sha512') {
            throw new InvalidSecurityHeaderException('Unsupported CSP hash algorithm.');
        }

        if ($hash === '' || preg_match('/^[A-Za-z0-9+\/_-]+={0,2}$/', $hash) !== 1) {
            throw new InvalidSecurityHeaderException('CSP hash must be a base64 value.');
        }

        return "'" . $algorithm . '-' . $hash . "'";
    }

    /**
     * @param string|list<string> $values
     */
    public function directive(string $name, string|array $values = []): self
    {
        $directive = self::normalizeDirectiveName($name);
        $normalized = self::normalizeValues($values);

        $clone = clone $this;
        $clone->directives[$directive] = $normalized;
        $clone->toStringCache = null;

        return $clone;
    }

    /**
     * @param string|list<string> $values
     */
    public function withDirective(string $name, string|array $values = []): self
    {
        return $this->directive($name, $values);
    }

    public function removeDirective(string $name): self
    {
        $directive = strtolower(trim($name));
        $clone = clone $this;
        unset($clone->directives[$directive]);
        $clone->toStringCache = null;

        return $clone;
    }

    public function withoutDirective(string $name): self
    {
        return $this->removeDirective($name);
    }

    public function addDirectiveValue(string $name, string $value): self
    {
        $directive = self::normalizeDirectiveName($name);

        if (str_contains($value, ' ') || str_contains($value, "\t")) {
            throw new InvalidSecurityHeaderException('CSP directive value must not contain whitespace.');
        }

        $normalized = self::normalizeValue($value);
        $existing = $this->directives[$directive] ?? [];

        if (!in_array($normalized, $existing, true)) {
            $existing[] = $normalized;
        }

        $clone = clone $this;
        $clone->directives[$directive] = $existing;
        $clone->toStringCache = null;

        return $clone;
    }

    public function addHash(string $name, string $algorithm, string $hash): self
    {
        return $this->addDirectiveValue($name, self::hashValue($algorithm, $hash));
    }

    public function addNonce(string $directive): string
    {
        $name = self::normalizeDirectiveName($directive);
        $nonce = $this->nonce ?? CspNonce::generate()->value;
        $value = "'nonce-" . $nonce . "'";
        $existing = $this->directives[$name] ?? [];

        if (!in_array($value, $existing, true)) {
            $existing[] = $value;
        }

        $this->nonce = $nonce;
        $this->directives[$name] = $existing;
        $this->toStringCache = null;

        return $nonce;
    }

    /**
     * @param string|list<string> $directives
     */
    public function withNonce(string $nonce, string|array $directives = []): self
    {
        $normalizedNonce = (new CspNonce($nonce))->value;
        $names = is_string($directives)
            ? self::splitWhitespace($directives)
            : $directives;
        $clone = clone $this;
        $clone->nonce = $normalizedNonce;
        $clone->toStringCache = null;

        if ($names === []) {
            return $clone;
        }

        $value = "'nonce-" . $normalizedNonce . "'";

        foreach ($names as $name) {
            $directive = self::normalizeDirectiveName($name);
            $existing = $clone->directives[$directive] ?? [];

            if (!in_array($value, $existing, true)) {
                $existing[] = $value;
            }

            $clone->directives[$directive] = $existing;
        }

        return $clone;
    }

    public function getNonce(): ?string
    {
        return $this->nonce;
    }

    public function hasDirective(string $name): bool
    {
        return isset($this->directives[strtolower(trim($name))]);
    }

    /**
     * @return list<string>|null
     */
    public function getDirective(string $name): ?array
    {
        $directive = strtolower(trim($name));

        return $this->directives[$directive] ?? null;
    }

    /**
     * @return array<string, list<string>>
     */
    public function getDirectives(): array
    {
        return $this->directives;
    }

    public function reportOnly(bool $enabled = true): self
    {
        $clone = clone $this;
        $clone->reportOnly = $enabled;

        return $clone;
    }

    public function isReportOnly(): bool
    {
        return $this->reportOnly;
    }

    public function headerName(): string
    {
        return $this->reportOnly ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy';
    }

    public function toString(): string
    {
        if ($this->toStringCache !== null) {
            return $this->toStringCache;
        }

        if ($this->directives === []) {
            return $this->toStringCache = '';
        }

        $segments = [];

        foreach ($this->directives as $name => $values) {
            $segments[] = $values === [] ? $name : $name . ' ' . implode(' ', $values);
        }

        return $this->toStringCache = implode('; ', $segments);
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    private static function normalizeDirectiveName(string $name): string
    {
        if (array_key_exists($name, self::$directiveNameCache)) {
            return self::$directiveNameCache[$name];
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw new InvalidSecurityHeaderException('CSP directive name contains control characters.');
        }

        $normalized = strtolower(trim($name));

        if ($normalized === '' || preg_match('/^[a-z][a-z0-9-]*$/', $normalized) !== 1) {
            throw new InvalidSecurityHeaderException('Invalid Content-Security-Policy directive name.');
        }

        if (strlen($name) <= 256) {
            if (count(self::$directiveNameCache) >= self::CACHE_LIMIT) {
                unset(self::$directiveNameCache[array_key_first(self::$directiveNameCache)]);
            }
            self::$directiveNameCache[$name] = $normalized;
        }

        return $normalized;
    }

    /**
     * @param string|list<string> $values
     * @return list<string>
     */
    private static function normalizeValues(string|array $values): array
    {
        if (is_string($values)) {
            if (array_key_exists($values, self::$valuesCache)) {
                return self::$valuesCache[$values];
            }

            $result = self::normalizeTokenList(self::splitWhitespace($values));

            if (strlen($values) <= 1024) {
                if (count(self::$valuesCache) >= self::CACHE_LIMIT) {
                    unset(self::$valuesCache[array_key_first(self::$valuesCache)]);
                }
                self::$valuesCache[$values] = $result;
            }

            return $result;
        }

        return self::normalizeTokenList($values);
    }

    /**
     * @param list<string> $tokens
     * @return list<string>
     */
    private static function normalizeTokenList(array $tokens): array
    {
        $normalized = [];

        foreach ($tokens as $token) {
            $normalized[] = self::normalizeValue($token);
        }

        return $normalized;
    }

    /**
     * @return list<string>
     */
    private static function splitWhitespace(string $value): array
    {
        if (array_key_exists($value, self::$splitCache)) {
            return self::$splitCache[$value];
        }

        if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
            throw new InvalidSecurityHeaderException('CSP value contains control characters.');
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            $result = [];
        } else {
            $parts = preg_split('/[ \t]+/', $trimmed, -1, PREG_SPLIT_NO_EMPTY);

            if ($parts === false) {
                throw new InvalidSecurityHeaderException('Unable to parse CSP directive values.');
            }

            $result = $parts;
        }

        if (strlen($value) <= 1024) {
            if (count(self::$splitCache) >= self::CACHE_LIMIT) {
                unset(self::$splitCache[array_key_first(self::$splitCache)]);
            }
            self::$splitCache[$value] = $result;
        }

        return $result;
    }

    private static function normalizeValue(string $value): string
    {
        if (array_key_exists($value, self::$valueCache)) {
            return self::$valueCache[$value];
        }

        $result = self::normalizeValueUncached($value);

        if (strlen($value) <= 256) {
            if (count(self::$valueCache) >= self::CACHE_LIMIT) {
                unset(self::$valueCache[array_key_first(self::$valueCache)]);
            }
            self::$valueCache[$value] = $result;
        }

        return $result;
    }

    private static function normalizeValueUncached(string $value): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidSecurityHeaderException('CSP directive value contains control characters.');
        }

        $value = trim($value);

        if ($value === '') {
            throw new InvalidSecurityHeaderException('CSP directive value must not be empty.');
        }

        if (strpbrk($value, " ;,`\\") !== false) {
            throw new InvalidSecurityHeaderException('CSP directive value contains forbidden characters.');
        }

        $lower = strtolower($value);

        if (isset(self::KEYWORDS[$lower])) {
            return "'" . $lower . "'";
        }

        $length = strlen($value);

        if ($value[0] === "'" || $value[$length - 1] === "'") {
            if ($length < 3 || $value[0] !== "'" || $value[$length - 1] !== "'") {
                throw new InvalidSecurityHeaderException('Malformed quoted CSP directive value.');
            }

            $inner = substr($value, 1, -1);

            if (
                preg_match(self::QUOTED_KEYWORD_PATTERN, $inner) !== 1
                && preg_match(self::NONCE_PATTERN, $inner) !== 1
                && preg_match(self::HASH_PATTERN, $inner) !== 1
            ) {
                throw new InvalidSecurityHeaderException('Invalid quoted CSP directive value.');
            }

            return "'" . $inner . "'";
        }

        if (str_contains($value, '"') || str_contains($value, "'")) {
            throw new InvalidSecurityHeaderException('CSP directive value contains forbidden quotes.');
        }

        if (preg_match(self::VALUE_PATTERN, $value) !== 1) {
            throw new InvalidSecurityHeaderException('Invalid CSP directive value.');
        }

        return $value;
    }
}
