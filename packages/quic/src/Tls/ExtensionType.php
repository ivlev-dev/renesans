<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

final class ExtensionType
{
    public const int SERVER_NAME = 0;
    public const int SUPPORTED_GROUPS = 10;
    public const int SIGNATURE_ALGORITHMS = 13;
    public const int ALPN = 16;
    public const int PRE_SHARED_KEY = 41;
    public const int EARLY_DATA = 42;
    public const int SUPPORTED_VERSIONS = 43;
    public const int COOKIE = 44;
    public const int PSK_KEY_EXCHANGE_MODES = 45;
    public const int KEY_SHARE = 51;
    public const int QUIC_TRANSPORT_PARAMETERS = 57;

    public const int GROUP_X25519 = 0x001D;
    public const int TLS_AES_128_GCM_SHA256 = 0x1301;
    public const int VERSION_TLS_1_3 = 0x0304;
}
