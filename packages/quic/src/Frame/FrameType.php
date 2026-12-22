<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

enum FrameType: int
{
    case PADDING = 0x00;
    case PING = 0x01;
    case ACK = 0x02;
    case ACK_ECN = 0x03;
    case RESET_STREAM = 0x04;
    case STOP_SENDING = 0x05;
    case CRYPTO = 0x06;
    case NEW_TOKEN = 0x07;
    case STREAM = 0x08;
    case RESET_STREAM_AT = 0x24;
    case MAX_DATA = 0x10;
    case MAX_STREAM_DATA = 0x11;
    case MAX_STREAMS_BIDI = 0x12;
    case MAX_STREAMS_UNI = 0x13;
    case DATA_BLOCKED = 0x14;
    case STREAM_DATA_BLOCKED = 0x15;
    case STREAMS_BLOCKED_BIDI = 0x16;
    case STREAMS_BLOCKED_UNI = 0x17;
    case NEW_CONNECTION_ID = 0x18;
    case RETIRE_CONNECTION_ID = 0x19;
    case PATH_CHALLENGE = 0x1A;
    case PATH_RESPONSE = 0x1B;
    case CONNECTION_CLOSE = 0x1C;
    case CONNECTION_CLOSE_APP = 0x1D;
    case HANDSHAKE_DONE = 0x1E;
    case DATAGRAM = 0x30;
    case DATAGRAM_LENGTH = 0x31;

    public static function isStreamType(int $type): bool
    {
        return $type >= 0x08 && $type <= 0x0F;
    }


}
