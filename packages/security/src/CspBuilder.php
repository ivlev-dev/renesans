<?php

declare(strict_types=1);

namespace Renesans\Security;

final class CspBuilder
{
    public static function strict(): ContentSecurityPolicy
    {
        return (new ContentSecurityPolicy())
            ->directive('default-src', "'self'")
            ->directive('base-uri', "'self'")
            ->directive('object-src', "'none'")
            ->directive('frame-ancestors', "'none'")
            ->directive('form-action', "'self'")
            ->directive('script-src', "'self'")
            ->directive('style-src', "'self'")
            ->directive('img-src', "'self' data:")
            ->directive('font-src', "'self'")
            ->directive('connect-src', "'self'")
            ->directive('upgrade-insecure-requests');
    }

    public static function default(): ContentSecurityPolicy
    {
        return (new ContentSecurityPolicy())
            ->directive('default-src', "'self'")
            ->directive('base-uri', "'self'")
            ->directive('object-src', "'none'")
            ->directive('frame-ancestors', "'self'")
            ->directive('form-action', "'self'")
            ->directive('script-src', "'self'")
            ->directive('style-src', "'self' 'unsafe-inline'")
            ->directive('img-src', "'self' data: https:")
            ->directive('font-src', "'self' data:")
            ->directive('connect-src', "'self'")
            ->directive('upgrade-insecure-requests');
    }
}
