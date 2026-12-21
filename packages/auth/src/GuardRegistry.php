<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;

final class GuardRegistry
{
    /**
     * @var array<string, GuardInterface>
     */
    private array $guards = [];

    /**
     * @param array<string, GuardInterface> $guards
     */
    public function __construct(array $guards = [])
    {
        foreach ($guards as $name => $guard) {
            $this->register($name, $guard);
        }
    }

    public function register(string $name, GuardInterface $guard): self
    {
        self::assertName($name);
        $this->guards[$name] = $guard;

        return $this;
    }

    public function remove(string $name): self
    {
        unset($this->guards[$name]);

        return $this;
    }

    public function has(string $name): bool
    {
        return isset($this->guards[$name]);
    }

    public function get(string $name): ?GuardInterface
    {
        return $this->guards[$name] ?? null;
    }

    public function getOrFail(string $name): GuardInterface
    {
        $guard = $this->get($name);

        if ($guard === null) {
            throw new InvalidArgumentException(sprintf('Guard "%s" is not registered.', $name));
        }

        return $guard;
    }

    /**
     * @return array<string, GuardInterface>
     */
    public function all(): array
    {
        return $this->guards;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->guards);
    }

    public function count(): int
    {
        return count($this->guards);
    }

    private static function assertName(string $name): void
    {
        if ($name === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/D', $name) !== 1) {
            throw new InvalidArgumentException(
                'Guard name must be a non-empty alphanumeric string (dots, dashes, underscores and colons are allowed).',
            );
        }
    }
}
