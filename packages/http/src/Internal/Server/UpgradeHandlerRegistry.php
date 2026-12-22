<?php

declare(strict_types=1);

namespace Renesans\Http\Internal\Server;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\UpgradeContext;
use Renesans\Http\UpgradeHandlerInterface;

/**
 * Stores upgrade handlers by normalized protocol name and resolves the first
 * matching protocol from an Upgrade request.
 *
 * @internal
 */
final class UpgradeHandlerRegistry
{
    /** @var array<string, callable(UpgradeContext): void|UpgradeHandlerInterface> */
    private array $upgradeHandlers = [];

    public function register(string $protocol, callable|UpgradeHandlerInterface $handler): void
    {
        $normalized = \strtolower(\trim($protocol));

        if ($normalized === '') {
            throw new InvalidArgumentException('Upgrade protocol must not be empty');
        }

        $this->upgradeHandlers[$normalized] = $handler;
    }

    public function isEmpty(): bool
    {
        return $this->upgradeHandlers === [];
    }

    /**
     * @param list<string> $connectionTokens
     * @return callable(UpgradeContext): void|UpgradeHandlerInterface|null
     */
    public function resolve(ServerRequestInterface $request, array $connectionTokens): callable|UpgradeHandlerInterface|null
    {
        $upgradeHeaders = $request->getHeader('Upgrade');

        if ($upgradeHeaders === []) {
            return null;
        }

        if (!\in_array('upgrade', $connectionTokens, true)) {
            return null;
        }

        foreach ($upgradeHeaders as $line) {
            foreach (\explode(',', $line) as $part) {
                $protocol = \strtolower(\trim($part));

                if ($protocol !== '' && isset($this->upgradeHandlers[$protocol])) {
                    return $this->upgradeHandlers[$protocol];
                }
            }
        }

        return null;
    }
}
