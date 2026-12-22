<?php

declare(strict_types=1);

namespace Renesans\Http\Internal\Server;

/**
 * Response headers used internally to coordinate error boundaries and the
 * legacy upgrade middleware handshake before a response reaches the client.
 *
 * @internal
 */
final class InternalResponseHeaders
{
    public const string ERROR_RESPONSE = 'X-Renesans-Error-Response';

    public const string UPGRADE_CONTINUE = 'X-Renesans-Upgrade-Continue';

    private function __construct()
    {
    }
}
