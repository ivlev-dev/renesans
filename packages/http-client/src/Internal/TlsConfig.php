<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Renesans\Http\Client\HttpClientOptions;

final class TlsConfig
{
    /**
     * @param list<string> $alpnProtocols
     * @return array<string, bool|int|string>
     */
    public static function sslContextOptions(
        HttpClientOptions $options,
        Origin $origin,
        array $alpnProtocols,
    ): array {
        $ssl = [
            'verify_peer' => $options->verifyPeer,
            'verify_peer_name' => $options->verifyPeerName,
            'allow_self_signed' => $options->allowSelfSigned,
            'peer_name' => $origin->getPeerName(),
            'SNI_enabled' => true,
            'SNI_server_name' => $origin->getPeerName(),
            'crypto_method' => self::cryptoMethod(),
        ];

        if ($options->caFile !== null) {
            $ssl['cafile'] = $options->caFile;
        }

        if ($options->caPath !== null) {
            $ssl['capath'] = $options->caPath;
        }

        if ($alpnProtocols !== []) {
            $ssl['alpn_protocols'] = implode(',', $alpnProtocols);
        }

        return $ssl;
    }

    public static function cryptoMethod(): int
    {
        return STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
    }
}
