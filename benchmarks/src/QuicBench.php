<?php

declare(strict_types=1);

namespace Renesans\Benchmarks;

use Renesans\Quic\QuicConnection;
use Renesans\Quic\Tls\ClientResumptionTicket;
use Renesans\Quic\Tls\Tls13Client;

final class QuicBench
{
    public const SERVER_NAME = 'localhost';

    public static function client(
        bool $insecure = true,
        ?string $serverName = null,
        ?ClientResumptionTicket $resumptionTicket = null,
    ): QuicConnection {
        return QuicConnection::client(
            serverName: $serverName,
            resumptionTicket: $resumptionTicket,
            insecure: $insecure,
        );
    }

    public static function tlsClient(
        string $params,
        bool $insecure = true,
        ?string $serverName = null,
        ?ClientResumptionTicket $resumptionTicket = null,
    ): Tls13Client {
        return new Tls13Client(
            'h3',
            $params,
            serverName: $serverName,
            resumptionTicket: $resumptionTicket,
            insecure: $insecure,
        );
    }
}
