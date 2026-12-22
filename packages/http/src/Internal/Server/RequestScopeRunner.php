<?php

declare(strict_types=1);

namespace Renesans\Http\Internal\Server;

use Renesans\Http\RequestScopeInterface;

/**
 * Runs callbacks inside the configured request scope when one is registered.
 *
 * @internal
 */
final class RequestScopeRunner
{
    public function __construct(
        private ?RequestScopeInterface $scope = null,
    ) {
    }

    public function setScope(?RequestScopeInterface $scope): void
    {
        $this->scope = $scope;
    }

    public function getScope(): ?RequestScopeInterface
    {
        return $this->scope;
    }

    public function run(callable $callback): mixed
    {
        if ($this->scope === null) {
            return $callback();
        }

        return $this->scope->run($callback);
    }
}
