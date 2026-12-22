<?php

declare(strict_types=1);

namespace Renesans\Http\Internal\Server;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Result of a successful h2c upgrade negotiation.
 *
 * @internal
 */
final class H2cUpgrade
{
    private const string SWITCHING_PROTOCOLS = "HTTP/1.1 101 Switching Protocols\r\n"
        . "Connection: Upgrade\r\n"
        . "Upgrade: h2c\r\n\r\n";

    public function __construct(
        public readonly ServerRequestInterface $request,
        public readonly string $settingsPayload,
    ) {
    }

    public function switchingProtocolsResponse(): string
    {
        return self::SWITCHING_PROTOCOLS;
    }
}
