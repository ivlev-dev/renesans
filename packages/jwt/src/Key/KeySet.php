<?php

declare(strict_types=1);

namespace Renesans\Jwt\Key;

use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Exception\KeyNotFoundException;
use Renesans\Jwt\Exception\UnsupportedAlgorithmException;

final class KeySet implements KeyResolverInterface
{
    /**
     * @var list<KeyInterface>
     */
    private array $keys = [];

    /**
     * @var array<string, KeyInterface>
     */
    private array $resolved = [];

    private bool $cacheable = true;

    /**
     * @param iterable<KeyInterface> $keys
     */
    public function __construct(iterable $keys = [])
    {
        foreach ($keys as $key) {
            $this->keys[] = $key;
            $this->cacheable = $this->cacheable && self::isBuiltInKey($key);
        }
    }

    /**
     * @param iterable<KeyInterface> $keys
     */
    public static function fromKeys(iterable $keys): self
    {
        return new self($keys);
    }

    /**
     * @param string|array<array-key, mixed> $jwks
     */
    public static function fromJwks(string|array $jwks): self
    {
        if (is_string($jwks)) {
            return JwkSet::fromJson($jwks)->toKeySet();
        }

        /** @var array<array-key, mixed> $jwks */
        return JwkSet::fromArray($jwks)->toKeySet();
    }

    public function add(KeyInterface $key): self
    {
        $this->keys[] = $key;
        $this->resolved = [];
        $this->cacheable = $this->cacheable && self::isBuiltInKey($key);

        return $this;
    }

    /**
     * @return list<KeyInterface>
     */
    public function keys(): array
    {
        return $this->keys;
    }

    public function count(): int
    {
        return count($this->keys);
    }

    public function resolve(?string $kid, string $alg): KeyInterface
    {
        $algorithm = Algorithm::tryFrom($alg);

        if ($algorithm === null) {
            throw new UnsupportedAlgorithmException(sprintf('Unsupported algorithm: %s', $alg));
        }

        $cacheKey = ($kid ?? '') . "\0" . $alg;

        if ($this->cacheable && isset($this->resolved[$cacheKey])) {
            return $this->resolved[$cacheKey];
        }

        if ($kid !== null && $kid !== '') {
            $kidMatched = false;
            $candidate = null;
            $compatibleCount = 0;

            foreach ($this->keys as $key) {
                if ($key->kid() !== $kid) {
                    continue;
                }

                $kidMatched = true;

                if (!$key->supportsAlgorithm($algorithm)) {
                    continue;
                }

                $candidate = $key;
                $compatibleCount++;

                if ($compatibleCount > 1) {
                    break;
                }
            }

            if (!$kidMatched) {
                throw new KeyNotFoundException(sprintf('No key found for kid "%s"', $kid));
            }

            if ($compatibleCount === 0 || $candidate === null) {
                throw new KeyNotFoundException(sprintf('No compatible key found for kid "%s" and algorithm %s', $kid, $algorithm->value));
            }

            if ($compatibleCount > 1) {
                throw new KeyNotFoundException(sprintf('Multiple compatible keys found for kid "%s"', $kid));
            }

            if ($this->cacheable) {
                $this->resolved[$cacheKey] = $candidate;
            }

            return $candidate;
        }

        $candidate = null;
        $compatibleCount = 0;

        foreach ($this->keys as $key) {
            if (!$key->supportsAlgorithm($algorithm)) {
                continue;
            }

            $candidate = $key;
            $compatibleCount++;

            if ($compatibleCount > 1) {
                break;
            }
        }

        if ($compatibleCount === 0 || $candidate === null) {
            throw new KeyNotFoundException(sprintf('No compatible key found for algorithm %s', $algorithm->value));
        }

        if ($compatibleCount > 1) {
            throw new KeyNotFoundException(sprintf('Ambiguous key selection for algorithm %s without kid', $algorithm->value));
        }

        if ($this->cacheable) {
            $this->resolved[$cacheKey] = $candidate;
        }

        return $candidate;
    }

    private static function isBuiltInKey(KeyInterface $key): bool
    {
        return $key instanceof HmacKey
            || $key instanceof RsaKey
            || $key instanceof EcKey
            || $key instanceof EdDsaKey;
    }
}
