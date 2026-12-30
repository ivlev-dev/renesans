<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Internal;

final class Protocol
{
    public const CLIENT_LONG_PASSWORD = 0x00000001;

    public const CLIENT_FOUND_ROWS = 0x00000002;

    public const CLIENT_LONG_FLAG = 0x00000004;

    public const CLIENT_CONNECT_WITH_DB = 0x00000008;

    public const CLIENT_PROTOCOL_41 = 0x00000200;

    public const CLIENT_SSL = 0x00000800;

    public const CLIENT_TRANSACTIONS = 0x00002000;

    public const CLIENT_SECURE_CONNECTION = 0x00008000;

    public const CLIENT_MULTI_RESULTS = 0x00020000;

    public const CLIENT_PLUGIN_AUTH = 0x00080000;

    public const CLIENT_DEPRECATE_EOF = 0x01000000;

    public const CHARSET_UTF8MB4 = 45;

    public const MAX_PACKET_LENGTH = 0xFFFFFF;

    public const COM_QUIT = 0x01;

    public const COM_QUERY = 0x03;

    public const COM_STMT_PREPARE = 0x16;

    public const COM_STMT_EXECUTE = 0x17;

    public const COM_STMT_CLOSE = 0x19;

    public const TYPE_DECIMAL = 0;

    public const TYPE_TINY = 1;

    public const TYPE_SHORT = 2;

    public const TYPE_LONG = 3;

    public const TYPE_FLOAT = 4;

    public const TYPE_DOUBLE = 5;

    public const TYPE_NULL = 6;

    public const TYPE_TIMESTAMP = 7;

    public const TYPE_LONGLONG = 8;

    public const TYPE_INT24 = 9;

    public const TYPE_DATE = 10;

    public const TYPE_TIME = 11;

    public const TYPE_DATETIME = 12;

    public const TYPE_YEAR = 13;

    public const TYPE_NEWDATE = 14;

    public const TYPE_VARCHAR = 15;

    public const TYPE_BIT = 16;

    public const TYPE_JSON = 245;

    public const TYPE_NEWDECIMAL = 246;

    public const TYPE_ENUM = 247;

    public const TYPE_SET = 248;

    public const TYPE_TINY_BLOB = 249;

    public const TYPE_MEDIUM_BLOB = 250;

    public const TYPE_LONG_BLOB = 251;

    public const TYPE_BLOB = 252;

    public const TYPE_VAR_STRING = 253;

    public const TYPE_STRING = 254;

    public const TYPE_GEOMETRY = 255;

    public const UNSIGNED_FLAG = 0x0020;

    public const AUTH_MORE_DATA = 0x01;

    public const AUTH_OK = 0x00;

    public const AUTH_ERR = 0xFF;

    public const AUTH_SWITCH = 0xFE;

    public const AUTH_FAST_AUTH_SUCCESS = "\x03";

    public const AUTH_FULL_AUTH_REQUIRED = "\x04";

    public const AUTH_REQUEST_PUBLIC_KEY = "\x02";

    private function __construct()
    {
    }
}
