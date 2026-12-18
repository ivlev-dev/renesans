<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Renesans\Http\Client\HttpClientOptions;

final class AcceptEncoding
{
    private static ?string $default = null;

    public static function resolve(HttpClientOptions $options): ?string
    {
        if ($options->acceptEncoding !== null) {
            return $options->acceptEncoding === '' ? null : $options->acceptEncoding;
        }

        if (!$options->decompress) {
            return null;
        }

        return self::$default ??= self::buildDefault();
    }

    public static function defaultValue(): string
    {
        return self::$default ??= self::buildDefault();
    }

    private static function buildDefault(): string
    {
        $value = 'gzip, deflate';

        if (extension_loaded('brotli')) {
            $value .= ', br';
        }

        if (extension_loaded('zstd')) {
            $value .= ', zstd';
        }

        return $value;
    }
}
