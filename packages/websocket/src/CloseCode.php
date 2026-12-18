<?php

declare(strict_types=1);

namespace Renesans\WebSocket;

enum CloseCode: int
{
    case Normal = 1000;
    case GoingAway = 1001;
    case ProtocolError = 1002;
    case UnsupportedData = 1003;
    case NoStatus = 1005;
    case AbnormalClosure = 1006;
    case InvalidPayload = 1007;
    case PolicyViolation = 1008;
    case MessageTooBig = 1009;
    case MandatoryExtension = 1010;
    case InternalError = 1011;
    case ServiceRestart = 1012;
    case TryAgainLater = 1013;
    case BadGateway = 1014;
    case TlsHandshake = 1015;

    public static function isValid(int $code): bool
    {
        if ($code >= 1000 && $code <= 1003) {
            return true;
        }

        if ($code >= 1007 && $code <= 1014) {
            return true;
        }

        return $code >= 3000 && $code <= 4999;
    }

    public static function assertValid(int $code): void
    {
        if (!self::isValid($code)) {
            throw new \InvalidArgumentException(\sprintf('Invalid WebSocket close code: %d', $code));
        }
    }
}
