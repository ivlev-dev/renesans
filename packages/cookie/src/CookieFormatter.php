<?php

declare(strict_types=1);

namespace Renesans\Cookie;

use DateTimeZone;

final class CookieFormatter
{
    private static ?DateTimeZone $utc = null;

    public function build(Cookie $cookie): string
    {
        $header = $cookie->name . '=' . rawurlencode($cookie->value);

        if ($cookie->expiresAt !== null) {
            $expires = $cookie->expiresAt;

            if ($expires->getOffset() !== 0) {
                $expires = $expires->setTimezone(self::$utc ??= new DateTimeZone('UTC'));
            }

            $header .= '; Expires=' . $expires->format('D, d M Y H:i:s') . ' GMT';
        }

        if ($cookie->maxAge !== null) {
            $header .= '; Max-Age=' . $cookie->maxAge;
        }

        $header .= '; Path=' . $cookie->path;

        if ($cookie->domain !== null) {
            $header .= '; Domain=' . strtolower($cookie->domain);
        }

        if ($cookie->secure) {
            $header .= '; Secure';
        }

        if ($cookie->httpOnly) {
            $header .= '; HttpOnly';
        }

        $header .= '; SameSite=' . $cookie->sameSite->value;

        if ($cookie->partitioned) {
            $header .= '; Partitioned';
        }

        return $header;
    }
}
