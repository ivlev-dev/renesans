<?php

declare(strict_types=1);

namespace Renesans\Http\Routing;

/**
 * Minimal service locator contract used by controller and argument resolution.
 * It intentionally does not depend on PSR-11 so the HTTP package stays standalone.
 */
interface ServiceResolverInterface
{
    public function has(string $id): bool;

    public function get(string $id): mixed;
}
