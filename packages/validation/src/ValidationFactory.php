<?php

declare(strict_types=1);

namespace Renesans\Validation;

use Closure;
use InvalidArgumentException;
use Renesans\Database\ConnectionInterface;
use Renesans\Reflection\ReflectionCache;
use Renesans\Validation\Internal\CallablePresenceChecker;
use Throwable;

/**
 * Builds a Validator (and its presence checker) from a `validation` configuration section.
 *
 * Supported keys:
 * - `presence_checker`: PresenceCheckerInterface, callable, service id or null
 * - `connection`: ConnectionInterface, service id or null (used to build DatabasePresenceChecker)
 * - `driver`: optional driver override for DatabasePresenceChecker (pgsql/mysql/sqlite aliases)
 * - `translator`: MessageTranslatorInterface, callable, service id or null
 * - `reflection`: ReflectionCache, service id or null
 *
 * A service resolver (for example `$app->getContainer()->get(...)`) is required only when
 * string service ids are used. Explicit arguments passed to createValidator() override config.
 */
final class ValidationFactory
{
    /**
     * @var (Closure(string): mixed)|null
     */
    private readonly ?Closure $serviceResolver;

    /**
     * @param array<string, mixed> $config Configuration section `validation`
     * @param (callable(string): mixed)|null $serviceResolver
     */
    public function __construct(
        private readonly array $config = [],
        ?callable $serviceResolver = null,
    ) {
        $this->serviceResolver = $serviceResolver === null
            ? null
            : ($serviceResolver instanceof Closure ? $serviceResolver : Closure::fromCallable($serviceResolver));
    }

    /**
     * @param array<string, mixed> $config
     * @param (callable(string): mixed)|null $serviceResolver
     */
    public static function fromConfig(array $config, ?callable $serviceResolver = null): self
    {
        return new self($config, $serviceResolver);
    }

    /**
     * Explicit non-null arguments take precedence over configuration values.
     */
    public function createValidator(
        ?ReflectionCache $reflection = null,
        MessageTranslatorInterface|callable|null $translator = null,
        PresenceCheckerInterface|callable|null $presenceChecker = null,
    ): Validator {
        if ($reflection === null) {
            $reflection = $this->resolveReflection();
        }

        if ($translator === null) {
            $translator = $this->resolveTranslator();
        }

        if ($presenceChecker === null) {
            $presenceChecker = $this->createPresenceChecker();
        }

        return new Validator($reflection, $translator, $presenceChecker);
    }

    public function createPresenceChecker(): ?PresenceCheckerInterface
    {
        $configured = $this->resolveConfiguredPresenceChecker();

        if ($configured !== null) {
            return $configured;
        }

        return $this->createDatabasePresenceChecker();
    }

    /**
     * Builds DatabasePresenceChecker from the `connection` and `driver` config keys.
     * Returns null when no connection is configured.
     */
    public function createDatabasePresenceChecker(): ?DatabasePresenceChecker
    {
        $driver = $this->resolveDriver();
        $connection = $this->resolveConnection();

        if ($connection === null) {
            return null;
        }

        return new DatabasePresenceChecker($connection, $driver);
    }

    private function resolveConfiguredPresenceChecker(): ?PresenceCheckerInterface
    {
        if (!array_key_exists('presence_checker', $this->config) || $this->config['presence_checker'] === null) {
            return null;
        }

        $configured = $this->config['presence_checker'];

        if ($configured instanceof PresenceCheckerInterface) {
            return $configured;
        }

        if (is_string($configured)) {
            $id = $this->serviceId($configured, 'validation.presence_checker');
            $resolved = $this->resolveService($id, 'validation.presence_checker');

            if ($resolved instanceof PresenceCheckerInterface) {
                return $resolved;
            }

            if (is_callable($resolved)) {
                return new CallablePresenceChecker($resolved);
            }

            throw new InvalidArgumentException(sprintf(
                "Service '%s' configured in validation.presence_checker must implement %s or be callable",
                $id,
                PresenceCheckerInterface::class,
            ));
        }

        if (is_callable($configured)) {
            return new CallablePresenceChecker($configured);
        }

        throw new InvalidArgumentException(
            "Configuration 'validation.presence_checker' must be a "
            . PresenceCheckerInterface::class . ', callable, service id or null',
        );
    }

    private function resolveTranslator(): MessageTranslatorInterface|callable|null
    {
        if (!array_key_exists('translator', $this->config) || $this->config['translator'] === null) {
            return null;
        }

        $configured = $this->config['translator'];

        if ($configured instanceof MessageTranslatorInterface) {
            return $configured;
        }

        if (is_string($configured)) {
            $id = $this->serviceId($configured, 'validation.translator');
            $resolved = $this->resolveService($id, 'validation.translator');

            if ($resolved instanceof MessageTranslatorInterface) {
                return $resolved;
            }

            if (is_callable($resolved)) {
                return $resolved;
            }

            throw new InvalidArgumentException(sprintf(
                "Service '%s' configured in validation.translator must implement %s or be callable",
                $id,
                MessageTranslatorInterface::class,
            ));
        }

        if (is_callable($configured)) {
            return $configured;
        }

        throw new InvalidArgumentException(
            "Configuration 'validation.translator' must be a "
            . MessageTranslatorInterface::class . ', callable, service id or null',
        );
    }

    private function resolveReflection(): ?ReflectionCache
    {
        if (!array_key_exists('reflection', $this->config) || $this->config['reflection'] === null) {
            return null;
        }

        $configured = $this->config['reflection'];

        if ($configured instanceof ReflectionCache) {
            return $configured;
        }

        if (is_string($configured)) {
            $id = $this->serviceId($configured, 'validation.reflection');
            $resolved = $this->resolveService($id, 'validation.reflection');

            if ($resolved instanceof ReflectionCache) {
                return $resolved;
            }

            throw new InvalidArgumentException(sprintf(
                "Service '%s' configured in validation.reflection must implement %s",
                $id,
                ReflectionCache::class,
            ));
        }

        throw new InvalidArgumentException(
            "Configuration 'validation.reflection' must be a " . ReflectionCache::class . ', service id or null',
        );
    }

    private function resolveConnection(): ?ConnectionInterface
    {
        if (!array_key_exists('connection', $this->config) || $this->config['connection'] === null) {
            return null;
        }

        $configured = $this->config['connection'];

        if ($configured instanceof ConnectionInterface) {
            return $configured;
        }

        if (is_string($configured)) {
            $id = $this->serviceId($configured, 'validation.connection');
            $resolved = $this->resolveService($id, 'validation.connection');

            if ($resolved instanceof ConnectionInterface) {
                return $resolved;
            }

            throw new InvalidArgumentException(sprintf(
                "Service '%s' configured in validation.connection must implement %s",
                $id,
                ConnectionInterface::class,
            ));
        }

        throw new InvalidArgumentException(
            "Configuration 'validation.connection' must be a "
            . ConnectionInterface::class . ', service id or null',
        );
    }

    private function resolveDriver(): ?string
    {
        if (!array_key_exists('driver', $this->config) || $this->config['driver'] === null) {
            return null;
        }

        $driver = $this->config['driver'];

        if (!is_string($driver) || trim($driver) === '') {
            throw new InvalidArgumentException(
                "Configuration 'validation.driver' must be a non-empty string or null",
            );
        }

        return trim($driver);
    }

    private function serviceId(string $value, string $path): string
    {
        $id = trim($value);

        if ($id === '') {
            throw new InvalidArgumentException(sprintf("Configuration '%s' must not be an empty string", $path));
        }

        return $id;
    }

    private function resolveService(string $id, string $path): mixed
    {
        if ($this->serviceResolver === null) {
            throw new InvalidArgumentException(sprintf(
                "Configuration '%s' references service '%s' but no service resolver was provided",
                $path,
                $id,
            ));
        }

        try {
            return ($this->serviceResolver)($id);
        } catch (Throwable $error) {
            throw new InvalidArgumentException(sprintf(
                "Unable to resolve service '%s' for configuration '%s': %s",
                $id,
                $path,
                $error->getMessage(),
            ), 0, $error);
        }
    }
}
