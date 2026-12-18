<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Model;

use InvalidArgumentException;
use Stringable;

final readonly class ScopeSet implements Stringable
{
    /**
     * @var list<string>
     */
    private array $scopes;

    /**
     * @var array<string, true>
     */
    private array $map;

    /**
     * @param iterable<string|Scope> $scopes
     */
    public function __construct(iterable $scopes = [])
    {
        $normalized = [];
        $map = [];

        foreach ($scopes as $scope) {
            if ($scope instanceof Scope) {
                $value = $scope->name;
            } else {
                if ($scope === '' || preg_match('/^[\x21\x23-\x2B\x2D-\x5B\x5D-\x7E]+$/', $scope) !== 1) {
                    throw new InvalidArgumentException(sprintf('Invalid scope token: "%s"', $scope));
                }

                $value = $scope;
            }

            if (!isset($map[$value])) {
                $map[$value] = true;
                $normalized[] = $value;
            }
        }

        $this->scopes = $normalized;
        $this->map = $map;
    }

    public static function fromString(string $scope): self
    {
        $trimmed = trim($scope);

        if ($trimmed === '') {
            return new self();
        }

        $parts = preg_split('/ +/', $trimmed);

        if ($parts === false) {
            throw new InvalidArgumentException('Unable to parse scope string');
        }

        return new self($parts);
    }

    /**
     * @param list<string> $scopes
     */
    public static function fromArray(array $scopes): self
    {
        return new self($scopes);
    }

    /**
     * @return list<string>
     */
    public function toArray(): array
    {
        return $this->scopes;
    }

    public function toString(): string
    {
        return implode(' ', $this->scopes);
    }

    public function isEmpty(): bool
    {
        return $this->scopes === [];
    }

    public function contains(string $scope): bool
    {
        return isset($this->map[$scope]);
    }

    public function isSubsetOf(self $other): bool
    {
        foreach ($this->scopes as $scope) {
            if (!isset($other->map[$scope])) {
                return false;
            }
        }

        return true;
    }

    public function diff(self $other): self
    {
        $result = [];

        foreach ($this->scopes as $scope) {
            if (!isset($other->map[$scope])) {
                $result[] = $scope;
            }
        }

        if ($result === []) {
            return new self();
        }

        return new self($result);
    }

    public function intersect(self $other): self
    {
        $result = [];

        foreach ($this->scopes as $scope) {
            if (isset($other->map[$scope])) {
                $result[] = $scope;
            }
        }

        if ($result === []) {
            return new self();
        }

        return new self($result);
    }

    public function __toString(): string
    {
        return $this->toString();
    }
}
