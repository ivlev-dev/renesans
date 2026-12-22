<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

/**
 * Connection role policy shared by HTTP/2 servers, clients and WebTransport stacks.
 */
enum Role: string
{
    case Server = 'server';
    case Client = 'client';
    case WebTransportServer = 'webtransport-server';
    case WebTransportClient = 'webtransport-client';

    public function isServer(): bool
    {
        return $this === self::Server || $this === self::WebTransportServer;
    }

    public function isClient(): bool
    {
        return !$this->isServer();
    }

    public function isWebTransport(): bool
    {
        return $this === self::WebTransportServer || $this === self::WebTransportClient;
    }

    public function localStreamParity(): int
    {
        return $this->isServer() ? 0 : 1;
    }

    public function isLocallyInitiated(int $streamId): bool
    {
        return $streamId > 0 && ($streamId & 1) === $this->localStreamParity();
    }

    public function isPeerInitiated(int $streamId): bool
    {
        return $streamId > 0 && !$this->isLocallyInitiated($streamId);
    }

    public function expectsPeerPreface(): bool
    {
        return $this->isServer();
    }

    public function allowsPush(): bool
    {
        return !$this->isWebTransport();
    }

    public function allowsExtendedConnect(): bool
    {
        return $this->isWebTransport();
    }
}
